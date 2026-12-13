/*
 * EORA service worker (M7 A11, D-153, doc 07): makes EORA installable and shows a page when there is no connection.
 *
 * It keeps nothing of the business on the device. API calls and pages always come from the network; only the offline page
 * and the build's own versioned files (`/_next/static`, whose names change with their content) are cached.
 * Each build registers `/sw.js?v=<build>`: a new build gets its own cache and deletes the older ones. Signing out empties
 * the cache and keeps the offline page only.
 */
const PREFIX = 'eora-';
const CACHE = PREFIX + (new URL(self.location.href).searchParams.get('v') || 'dev');
const OFFLINE = '/offline.html';

self.addEventListener('install', (event) => {
  // take over from an older build as soon as this one is installed, without waiting for every EORA window to close
  void self.skipWaiting();
  // read from the server, never from the browser's cache; an entry that is there already is replaced, not deleted first
  event.waitUntil(caches.open(CACHE).then((cache) => cache.add(new Request(OFFLINE, { cache: 'reload' }))));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((names) => Promise.all(names.filter((n) => n.startsWith(PREFIX) && n !== CACHE).map((n) => caches.delete(n))))
      .then(() => self.clients.claim()),
  );
});

self.addEventListener('message', (event) => {
  if (event.data?.type === 'signed-out') event.waitUntil(emptyCache());
});

/** On sign-out: everything goes but the offline page, also when the server cannot be reached at that moment. */
async function emptyCache() {
  const cache = await caches.open(CACHE);
  const keys = await cache.keys();
  await Promise.all(keys.filter((k) => new URL(k.url).pathname !== OFFLINE).map((k) => cache.delete(k)));
}

/** A build file from the cache, else from the network. The cache only ever helps: when it fails (a full phone), the network answers. */
async function staticFile(event) {
  const cache = await caches.open(CACHE).catch(() => undefined);
  const kept = await cache?.match(event.request).catch(() => undefined);
  if (kept) return kept;
  const response = await fetch(event.request);
  if (cache && response.status === 200 && response.type === 'basic') {
    event.waitUntil(cache.put(event.request, response.clone()).catch(() => undefined));
  }
  return response;
}

self.addEventListener('fetch', (event) => {
  const { request } = event;
  const url = new URL(request.url);
  // anything not answered here goes to the network as if there were no service worker
  if (request.method !== 'GET' || url.origin !== self.location.origin) return;
  if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/sanctum/')) return;
  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).catch(async () => (await caches.match(OFFLINE)) ?? Response.error()));
    return;
  }
  if (url.pathname.startsWith('/_next/static/')) event.respondWith(staticFile(event));
});
