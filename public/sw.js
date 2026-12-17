/*
 * CPMS service worker.
 *
 * What it does:  keeps the app's own files (scripts, styles, fonts, icons) so the app opens fast, and shows
 *                a friendly page when there is no internet.
 * What it never does: keep a page, a data answer or anything typed by a person. Rent, bills and phone numbers are
 *                always fetched live, so nothing stale and nothing private stays on a shared phone.
 *
 * Change CACHE_VERSION when this file changes, so old copies are removed.
 */
const CACHE_VERSION = 'v1';
const ASSET_CACHE = `cpms-assets-${CACHE_VERSION}`;
const OFFLINE_URL = '/offline.html';
const PRECACHE = [OFFLINE_URL, '/icons/icon-192.png', '/icons/icon-512.png'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(ASSET_CACHE).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((k) => k.startsWith('cpms-') && k !== ASSET_CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim()),
    );
});

const isStaticAsset = (url) => url.pathname.startsWith('/build/assets/') || url.pathname.startsWith('/icons/');

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;   // fonts and other sites: the browser handles them

    // Built files have a hash in their name, so a cached copy is always the right one.
    if (isStaticAsset(url)) {
        event.respondWith(
            caches.open(ASSET_CACHE).then((cache) =>
                cache.match(request).then(
                    (hit) =>
                        hit ||
                        fetch(request).then((response) => {
                            if (response.ok) cache.put(request, response.clone());
                            return response;
                        }),
                ),
            ),
        );
        return;
    }

    // Opening a page: always the live one; only when the network fails, the offline page.
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL)));
    }
});
