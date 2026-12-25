/**
 * FoodFlow — Rider Portal Service Worker (sw-rider.js)
 * Scope: /rider/
 * Enables PWA install on rider's phone + offline fallback
 */

const CACHE_NAME   = 'ff-rider-v2';
const OFFLINE_PAGE = '/rider/portal.php';

// Pre-cache on install
const PRECACHE = [
  '/rider/portal.php',
  '/rider/auth.php',
  '/css/style.css',
  '/js/app.js',
];

// Always hit the network for these
const NETWORK_ONLY = [
  '/rider/poll.php',
  '/rider/logout.php',
];

// ── Install ───────────────────────────────────────────────────
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(cache =>
      Promise.allSettled(
        PRECACHE.map(url =>
          cache.add(url).catch(e => console.warn('[SW Rider] Pre-cache miss:', url, e))
        )
      )
    ).then(() => self.skipWaiting())
  );
});

// ── Activate ─────────────────────────────────────────────────
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k !== CACHE_NAME).map(k => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

// ── Fetch ─────────────────────────────────────────────────────
self.addEventListener('fetch', event => {
  const url = new URL(event.request.url);

  // Skip non-GET and cross-origin
  if (event.request.method !== 'GET') return;
  if (url.origin !== self.location.origin) return;

  // Network-only
  if (NETWORK_ONLY.some(p => url.pathname.startsWith(p))) {
    event.respondWith(fetch(event.request));
    return;
  }

  // Cache-first for static assets
  const isStatic = /\.(css|js|woff2?|ttf|eot|png|jpg|jpeg|gif|svg|ico|webp|mp3|ogg)$/i.test(url.pathname);
  if (isStatic) {
    event.respondWith(
      caches.match(event.request).then(cached => {
        if (cached) return cached;
        return fetch(event.request).then(resp => {
          if (resp.ok) caches.open(CACHE_NAME).then(c => c.put(event.request, resp.clone()));
          return resp;
        }).catch(() => cached);
      })
    );
    return;
  }

  // Network-first with cache fallback for PHP pages
  event.respondWith(
    fetch(event.request).then(resp => {
      if (resp.ok) caches.open(CACHE_NAME).then(c => c.put(event.request, resp.clone()));
      return resp;
    }).catch(() =>
      caches.match(event.request).then(cached =>
        cached || (url.pathname.startsWith('/rider/') ? caches.match(OFFLINE_PAGE) : undefined)
      )
    )
  );
});

// ── Push Notifications (future-ready) ────────────────────────
self.addEventListener('push', event => {
  const data = event.data?.json() ?? {};
  event.waitUntil(
    self.registration.showNotification(data.title || '🛵 New Delivery', {
      body:    data.body  || 'You have a new order to deliver.',
      icon:    '/icons/icon-192.png',
      badge:   '/icons/badge-72.png',
      vibrate: [200, 100, 200],
      tag:     'new-order',
      data:    { url: '/rider/portal.php' },
    })
  );
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
      for (const c of list) {
        if (c.url.includes('/rider/') && 'focus' in c) return c.focus();
      }
      return clients.openWindow('/rider/portal.php');
    })
  );
});

// ── Message handler ───────────────────────────────────────────
self.addEventListener('message', event => {
  if (event.data === 'SKIP_WAITING') self.skipWaiting();
  if (event.data === 'CLEAR_CACHE') {
    caches.delete(CACHE_NAME).then(() => event.ports[0]?.postMessage({ cleared: true }));
  }
});
