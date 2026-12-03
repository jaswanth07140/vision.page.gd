/* Vision service worker — exists so Chrome treats vision.page.gd as an
   installable app (a fetch handler is required for the real Install
   dialog on ChromeOS; without it Chrome only offers a shortcut, whose
   icon gets shrunk onto a white badge). Network-first for everything:
   the site is never served stale from this cache. Only icons and the
   manifest are cached, as an offline nicety. */
const CACHE = 'vision-shell-v1';
const PRECACHE = [
  '/manifest.webmanifest',
  '/icon-maskable-512-v8.png',
  '/icon-512-v9.png',
  '/icon-192-v9.png',
  '/apple-touch-icon-v9.png',
  '/orb-icon.png'
];
self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});
self.addEventListener('fetch', (e) => {
  if (e.request.method !== 'GET') return;
  e.respondWith(
    fetch(e.request).catch(() => caches.match(e.request, { ignoreSearch: true }))
  );
});
