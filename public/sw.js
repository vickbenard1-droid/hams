// HAMS V3.2 Offline-Safe Service Worker
// Caches static app shell only. NEVER caches /api/* financial responses.
const CACHE_NAME = 'hams-shell-v32';

self.addEventListener('install', (event) => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (url.pathname.startsWith('/api/')) {
    // Strictly network-only for financial API endpoints
    return;
  }
  event.respondWith(fetch(event.request).catch(() => caches.match(event.request)));
});
