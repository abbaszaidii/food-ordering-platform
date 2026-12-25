// sw.js — FoodFlow Service Worker
// Only images are cached. Pages, CSS and JS always come from the server,
// so customers get updates straight away and private pages are never stored.
const STATIC_CACHE = 'foodflow-images-v2';

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k !== STATIC_CACHE).map(k => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', e => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.origin !== location.origin) return;
  if (!url.pathname.match(/\.(png|jpg|jpeg|gif|webp|svg|ico)$/)) return;

  e.respondWith(
    caches.match(e.request).then(cached => cached || fetch(e.request).then(res => {
      if (res.ok) {
        const clone = res.clone();
        caches.open(STATIC_CACHE).then(c => c.put(e.request, clone));
      }
      return res;
    }).catch(() => new Response('', { status: 404 })))
  );
});
