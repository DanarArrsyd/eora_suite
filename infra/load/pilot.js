// EORA pilot load test (M7 A6, D-151, M7-D4): 15 people working at the same time on the office server set-up.
// Pass when list screens answer within 2 s and postings within 3 s for 95 % of requests, with almost no errors.
// Run by infra/load/run.sh against the eora_load stack (docs/48-M7-LOAD-TEST.md), never against the operational server.
//
// Each virtual user signs in as one demo role (accounts `<role>@<tenant>.test` from `eora:demo:seed`) and repeats what
// that role does on a normal day, with 3–8 s of reading between requests. The roles chosen approve nothing, so no
// authenticator is needed. Cookies are kept by hand: the stack is reached over plain http and the browser-style cookie
// jar would hold back the session cookie, which is marked Secure.
import http from 'k6/http';
import { check, fail, sleep } from 'k6';
import { Trend } from 'k6/metrics';

const BASE = __ENV.EORA_BASE ?? 'http://127.0.0.1:58090';
const TENANT = __ENV.EORA_TENANT ?? 'load-test';
const PASSWORD = __ENV.EORA_PASSWORD;
const MINUTES = Number(__ENV.EORA_MINUTES ?? 10);
// W-11: 2 runs twice as many people of every role, to see what gives way first; 1 is the pilot target (M7-D4)
const SCALE = Number(__ENV.EORA_SCALE ?? 1);

const ROLES = [
  { role: 'mat', vus: 4, work: materials },
  { role: 'ppc', vus: 3, work: planning },
  { role: 'qci', vus: 3, work: quality },
  { role: 'fgw', vus: 2, work: warehouse },
  { role: 'dlv', vus: 1, work: warehouse },
  { role: 'opr', vus: 2, work: production },
];

const compute = new Trend('eora_compute_duration', true);

export const options = {
  scenarios: Object.fromEntries(
    ROLES.map((r) => [
      r.role,
      {
        executor: 'constant-vus',
        vus: r.vus * SCALE,
        duration: `${MINUTES}m`,
        exec: 'day',
        env: { EORA_ROLE: r.role },
        gracefulStop: '30s',
      },
    ]),
  ),
  thresholds: {
    'http_req_duration{kind:list}': ['p(95)<2000'],
    'http_req_duration{kind:posting}': ['p(95)<3000'],
    'http_req_failed{kind:list}': ['rate<0.01'],
    'http_req_failed{kind:posting}': ['rate<0.01'],
    // reported, not judged: each sign-in checks a deliberately slow password hash
    'http_req_duration{kind:auth}': ['p(95)<10000'],
  },
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
};

/** One person's browser: the session and XSRF cookies, sent back by hand. */
function session() {
  const cookies = {};
  const keep = (res) => {
    for (const [name, list] of Object.entries(res.cookies)) {
      if (list.length > 0) cookies[name] = list[list.length - 1].value;
    }
    return res;
  };
  const headers = (json) => {
    const h = { Accept: 'application/json', Origin: BASE, Referer: `${BASE}/` };
    if (json) h['Content-Type'] = 'application/json';
    const jar = Object.entries(cookies).map(([k, v]) => `${k}=${v}`);
    if (jar.length > 0) h.Cookie = jar.join('; ');
    if (cookies['XSRF-TOKEN']) h['X-XSRF-TOKEN'] = decodeURIComponent(cookies['XSRF-TOKEN']);
    return h;
  };
  const send = (method, path, body, kind, extra = {}) =>
    keep(
      http.request(method, `${BASE}${path}`, body === null ? null : JSON.stringify(body), {
        headers: { ...headers(body !== null), ...extra },
        tags: { kind, name: `${method} ${path.split('?')[0].replace(/[0-9a-f-]{36}/g, '{id}')}` },
        responseType: 'text',
      }),
    );
  return { send, cookies };
}

/** Signs in as the role's demo account; null when the server said no (e.g. 429: 5 sign-ins a minute per account, D-B1-06). */
function signIn(role) {
  const s = session();
  s.send('GET', '/sanctum/csrf-cookie', null, 'auth');
  const login = s.send('POST', '/api/v1/auth/login', { email: `${role}@${TENANT}.test`, password: PASSWORD }, 'auth');
  check(login, { 'sign-in 200': (r) => r.status === 200 });
  if (login.status !== 200) return null;
  const me = JSON.parse(login.body);
  const tenant = me.tenants.find((t) => t.code === TENANT) ?? me.tenants[0];
  const chosen = JSON.parse(s.send('POST', '/api/v1/auth/tenant', { tenantId: tenant.id }, 'auth').body);
  s.plant = chosen.activePlantId ?? chosen.plants[0]?.id;
  return s;
}

const think = () => sleep(3 + Math.random() * 5);
const pick = (list) => list[Math.floor(Math.random() * list.length)];

/** A list screen: the rows of one page, as the screen asks for them. */
function list(s, resource, query = '') {
  const res = s.send('GET', `/api/v1/query/${resource}?page[size]=20${query}`, null, 'list');
  check(res, { [`${resource} 200`]: (r) => r.status === 200 });
  return res.status === 200 ? JSON.parse(res.body).data : [];
}

let me = null;
let cache = null;

export function setup() {
  if (!PASSWORD) fail('Set EORA_PASSWORD to the demo password of the seeded tenant.');
  // what a receipt needs, read once as materials
  const s = signIn('mat') ?? fail('The materials account could not sign in: check EORA_PASSWORD and the tenant.');
  const items = list(s, 'core.items', '&filter[itemType]=RAW&filter[status]=ACTIVE');
  const locations = list(s, 'core.locations', '&filter[locationType]=RM_WAREHOUSE&filter[status]=ACTIVE');
  const suppliers = list(s, 'core.suppliers', '&filter[status]=ACTIVE');
  if (!items.length || !locations.length || !suppliers.length) fail('The tenant has no raw item, RM location or supplier: run the demo master data first.');
  return { plant: s.plant, items: items.map((i) => i.id), location: locations[0].id, supplier: suppliers[0].id };
}

export function day(data) {
  if (me === null) {
    // people of one role share its demo account, and an account may sign in 5 times a minute: start a little apart, and
    // wait before trying again when the limit said no (D-B1-06)
    if (__ITER === 0) sleep(Math.random() * 20);
    me = signIn(__ENV.EORA_ROLE);
    cache = data;
    if (me === null) {
      sleep(20 + Math.random() * 20);
      return;
    }
  }
  if (__ITER % 10 === 0) me.send('GET', '/api/v1/inbox', null, 'list'); // the bell, about once a minute
  ROLES.find((r) => r.role === __ENV.EORA_ROLE).work(me, cache);
  think();
}

function materials(s, d) {
  list(s, 'inventory.stock', `&filter[plantId]=${d.plant}&sort=-updatedAt`);
  think();
  list(s, 'inventory.receipts', '&sort=-effectiveDate');
  if (__ITER % 3 === 0) {
    think();
    const res = s.send(
      'POST',
      '/api/v1/inventory/receipts',
      {
        plantId: d.plant,
        itemId: pick(d.items),
        locationId: d.location,
        supplierId: d.supplier,
        qty: String(1 + Math.floor(Math.random() * 50)),
        supplierLotNo: `LOAD-${__VU}-${__ITER}`,
      },
      'posting',
      { 'Idempotency-Key': `load-${__VU}-${__ITER}-${Date.now()}` },
    );
    check(res, { 'receipt 201': (r) => r.status === 201 });
  }
}

function planning(s, d) {
  const overview = s.send('GET', `/api/v1/planning/control-tower/overview?filter[plantId]=${d.plant}`, null, 'list');
  check(overview, { 'overview 200': (r) => r.status === 200 });
  think();
  list(s, 'planning.work_orders', '&sort=-dueDate');
  if (__ITER % 8 === 4) {
    think();
    mps(s, d);
  }
  if (__ITER % 8 === 0) {
    think();
    const tomorrow = new Date(Date.now() + 86400000).toISOString().slice(0, 10);
    const res = s.send('GET', `/api/v1/planning/daily-recovery?plantId=${d.plant}&targetDate=${tomorrow}&perPage=50`, null, 'compute');
    check(res, { 'daily recovery 200': (r) => r.status === 200 });
    compute.add(res.timings.duration, { what: 'daily-recovery' });
  }
}

/** Calculate the MPS: a new draft when the plant has none, otherwise the draft recalculated from today's data. */
function mps(s, d) {
  const drafts = list(s, 'planning.mps_versions', `&filter[status]=DRAFT&filter[plantId]=${d.plant}`);
  let res;
  if (drafts.length === 0) {
    res = s.send('POST', '/api/v1/planning/mps-versions', { plantId: d.plant }, 'compute');
    // another planner may have opened the draft a moment earlier (409): then there is one to recalculate next time
    check(res, { 'mps draft 201 or 409': (r) => r.status === 201 || r.status === 409 });
  } else {
    const shown = s.send('GET', `/api/v1/planning/mps-versions/${drafts[0].id}`, null, 'list');
    const version = shown.status === 200 ? JSON.parse(shown.body).data.version : 0;
    res = s.send('POST', `/api/v1/planning/mps-versions/${drafts[0].id}/actions/recalculate`, null, 'compute', { 'If-Match': `"${version}"` });
    // two planners recalculating the same draft: the second one is told it changed (412)
    check(res, { 'mps recalculate 200 or 412': (r) => r.status === 200 || r.status === 412 });
  }
  compute.add(res.timings.duration, { what: 'mps' });
}

function quality(s) {
  list(s, 'quality.dispositions');
  think();
  list(s, 'inventory.lots', '&sort=code');
}

function warehouse(s) {
  list(s, 'warehouse.fg_receipts');
  think();
  list(s, 'delivery.shipments');
  think();
  list(s, 'delivery.schedule_lines');
}

function production(s) {
  list(s, 'production.runs');
  think();
  list(s, 'production.postings');
}
