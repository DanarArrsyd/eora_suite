/*
 * EORA service worker (M7 A11, D-153, doc 07): makes EORA installable and shows a page when there is no connection.
 *
 * It keeps nothing of the business on the device. API calls and pages always come from the network; only the offline page,
 * the app icons and the build's own versioned files (`/_next/static`, whose names change with their content) are cached.
 * Each build registers `/sw.js?v=<build>`: a new build gets its own cache and deletes the older ones. Signing out empties
 * the cache and keeps the offline page only.
 */
const PREFIX = 'eora-';
const CACHE = PREFIX + (new URL(self.location.href).searchParams.get('v') || 'dev');
const OFFLINE = '/offline.html';

/** Opens the cache anew with the offline page as its only entry, read from the server and not from the browser's cache. */
async function keepOfflinePageOnly() {
  await caches.delete(CACHE);
  const cache = await caches.open(CACHE);
  await cache.add(new Request(OFFLINE, { cache: 'reload' }));
}

self.addEventListener('install', (event) => {
  event.waitUntil(keepOfflinePageOnly().then(() => self.skipWaiting()));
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

async function staticFile(request) {
  const cache = await caches.open(CACHE);
  const kept = await cache.match(request);
  if (kept) return kept;
  const response = await fetch(request);
  if (response.status === 200 && response.type === 'basic') await cache.put(request, response.clone());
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
  if (url.pathname.startsWith('/_next/static/') || url.pathname.startsWith('/icons/')) event.respondWith(staticFile(request));
});
