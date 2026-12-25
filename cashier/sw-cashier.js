/**
 * FoodFlow — Cashier Service Worker (sw-cashier.js)
 * Scope: /cashier/
 * Strategy:
 *   - POS page + core assets  → Cache First (works fully offline)
 *   - place_order.php         → Network only (handled by offline.js queue)
 *   - cash.php                → Network only (shift, cash in, paid out, close)
 *   - Everything else         → Network with cache fallback
 */

const CACHE_NAME    = 'ff-cashier-v10';
const OFFLINE_PAGE  = '/cashier/pos.php';

// Assets to pre-cache on install
const PRECACHE = [
  '/cashier/pos.php',
  '/cashier/auth.php',
  '/cashier/offline.js',
  '/css/style.css',
  '/js/app.js',
  '/js/ff-dialog.js',
  '/cashier/clock.js',
  '/cashier/clock-screen.php',
  '/js/ff-floor.js',
  '/css/floor.css',
];

// Never cache these — always need live server
const NETWORK_ONLY = [
  '/cashier/place_order.php',
  '/cashier/cash.php',
  '/cashier/tables.php',
  '/cashier/clock.php',
  '/cashier/logout.php',
  '/admin/',
];

// ── Install: pre-cache core assets ────────────────────────
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(cache => {
      // Cache each asset individually — one failure won't break install
      return Promise.allSettled(
        PRECACHE.map(url =>
          cache.add(url).catch(e => console.warn('[SW] Pre-cache miss:', url, e))
        )
      );
    }).then(() => self.skipWaiting())
  );
});

// ── Activate: clean up old caches ─────────────────────────
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(
        keys.filter(k => k !== CACHE_NAME).map(k => caches.delete(k))
      )
    ).then(() => self.clients.claim())
  );
});

// ── Fetch: routing strategy ────────────────────────────────
self.addEventListener('fetch', event => {
  const url = new URL(event.request.url);

  // Skip non-GET and cross-origin requests
  if (event.request.method !== 'GET') return;
  if (url.origin !== self.location.origin) return;

  // Network-only routes — never serve from cache
  const isNetworkOnly = NETWORK_ONLY.some(p => url.pathname.startsWith(p));
  if (isNetworkOnly) {
    event.respondWith(fetch(event.request));
    return;
  }

  // Cache First for static assets (CSS, JS, fonts, images)
  const isStatic = /\.(css|js|woff2?|ttf|eot|png|jpg|jpeg|gif|svg|ico|webp)$/i.test(url.pathname);
  if (isStatic) {
    event.respondWith(
      caches.match(event.request).then(cached => {
        if (cached) return cached;
        return fetch(event.request).then(response => {
          if (response.ok) {
            const clone = response.clone();
            caches.open(CACHE_NAME).then(c => c.put(event.request, clone));
          }
          return response;
        }).catch(() => cached); // return stale if network fails
      })
    );
    return;
  }

  // Network First with cache fallback for PHP pages. A server error (overloaded or down) also falls back to the
  // saved copy, so reloading the till during a rush still opens the till instead of an error page.
  event.respondWith(
    fetch(event.request).then(response => {
      // Cache successful page responses
      if (response.ok && event.request.method === 'GET') {
        const clone = response.clone();
        caches.open(CACHE_NAME).then(c => c.put(event.request, clone));
      }
      if (response.status >= 500 || response.status === 429 || response.status === 403) {
        return caches.match(event.request).then(cached => cached || response);
      }
      return response;
    }).catch(() => {
      // Network failed — serve from cache
      return caches.match(event.request).then(cached => {
        if (cached) return cached;
        // Last resort: serve POS page for any cashier route
        if (url.pathname.startsWith('/cashier/')) {
          return caches.match(OFFLINE_PAGE);
        }
      });
    })
  );
});

// ── Message: force update from admin ──────────────────────
self.addEventListener('message', event => {
  if (event.data === 'SKIP_WAITING') self.skipWaiting();
  if (event.data === 'CLEAR_CACHE') {
    caches.delete(CACHE_NAME).then(() => {
      event.ports[0].postMessage({ cleared: true });
    });
  }
});
