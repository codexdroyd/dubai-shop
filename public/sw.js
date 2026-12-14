const CACHE_PREFIX = 'clasico-dubai-pos-static-';
const CACHE_NAME = `${CACHE_PREFIX}v1`;
const PRECACHE_URLS = [
    '/manifest.webmanifest',
    '/images/brand/pwa-icon-192.svg',
    '/images/brand/pwa-icon-512.svg',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(PRECACHE_URLS))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys.filter((key) => key.startsWith(CACHE_PREFIX) && key !== CACHE_NAME)
                    .map((key) => caches.delete(key)),
            ))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    // Never cache navigations, authenticated Filament pages, Livewire requests,
    // API calls, POSTs, or any other dynamic application response.
    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    const isVersionedAsset = url.pathname.startsWith('/build/assets/');
    const isPublicPwaAsset = PRECACHE_URLS.includes(url.pathname);

    if (!isVersionedAsset && !isPublicPwaAsset) {
        return;
    }

    event.respondWith(
        caches.open(CACHE_NAME).then(async (cache) => {
            const cached = await cache.match(request);

            if (cached) {
                return cached;
            }

            const response = await fetch(request);

            if (response.ok && response.type === 'basic') {
                await cache.put(request, response.clone());
            }

            return response;
        }),
    );
});
