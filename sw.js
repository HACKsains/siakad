// Ilmuna SIAKAD Service Worker v2 (Hanya cache aset statis, tidak mengintersep PHP/AJAX dinamis)
const CACHE_NAME = 'ilmuna-siakad-v2';
const STATIC_ASSETS = [
  './assets/css/lumina-lms.css',
  './assets/css/ilmuna-unified-responsive.css',
  './assets/js/alert.js',
  './assets/img/gunungan.png',
  './assets/images/icon.png'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS).catch(() => {}))
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k))))
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;

  let url;
  try {
    url = new URL(req.url);
  } catch (e) {
    return;
  }

  // Hanya tangani aset statis (/assets/), biarkan halaman PHP & endpoint AJAX langsung ke jaringan
  if (!url.pathname.includes('/assets/')) return;

  event.respondWith(
    fetch(req).catch(async () => {
      const cached = await caches.match(req);
      return cached || new Response('', { status: 504, statusText: 'Gateway Timeout' });
    })
  );
});
