// Takar service worker (OFF-1, OFF-13, PLAT-3): the till opens with no network, from the copy kept by its last online load.
// It never queues, retries or caches POSTs or /api: the till's outbox owns sending sales (D11).
// Bump VERSION on every deploy: the new worker keeps the new build and drops the old caches.
const VERSION = 'takar-v3';
const SHELL = '/pos';
const OFFLINE = '/offline';

self.addEventListener('install', (event) => event.waitUntil((async () => {
    const manifest = await (await fetch('/build/manifest.json', { cache: 'no-store' })).json();
    const built = Object.values(manifest).flatMap((entry) => [entry.file, ...(entry.css ?? [])]).map((file) => `/build/${file}`);
    const cache = await caches.open(VERSION);
    await cache.addAll([OFFLINE, '/manifest.webmanifest', '/icon.svg', '/fonts/plus-jakarta-sans-latin-wght-normal.woff2', ...new Set(built)]);
    await self.skipWaiting();
})()));

self.addEventListener('activate', (event) => event.waitUntil((async () => {
    for (const name of await caches.keys()) if (name !== VERSION) await caches.delete(name);
    await self.clients.claim();
})()));

// The till page is the signed-in Kasir's (name, CSRF token), so it is network first: the kept copy is used when the
// network fails, or when it hangs for SHELL_WAIT with a copy to show (lie-fi, OFF-1). Every other page offline gets
// /offline (OFF-7 needs a connection; OFF-1 connect once first). Other pages get no timeout: a slow export or report
// must not turn into "no connection".
const SHELL_WAIT = 3000;

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);
    // A sign-in or sign-out the server answered changes whose till this is: the kept copy (that Kasir's name and offline
    // cashier, old CSRF token) is dropped before the browser follows the redirect, so the /pos after it is never the old one.
    if (request.mode === 'navigate' && request.method === 'POST' && ['/login', '/logout'].includes(url.pathname)) {
        return event.respondWith(fetch(request).then(async (response) => {
            await (await caches.open(VERSION)).delete(SHELL);
            return response;
        }));
    }
    if (request.method !== 'GET' || url.origin !== location.origin || url.pathname.startsWith('/api/')) return;
    if (request.mode === 'navigate') return event.respondWith(page(event, url.pathname));
    if (request.destination) event.respondWith(file(event)); // scripts, styles, fonts, icons; not the app's own fetch() calls
});

async function page(event, path) {
    const network = fetch(event.request);
    const kept = path === SHELL ? await caches.match(SHELL) : null;
    // Registered before the race below, so the copy is taken before the browser reads the body. A late answer still
    // refreshes the kept shell.
    if (path === SHELL) event.waitUntil(network.then((response) => keep(event, SHELL, response), () => {}));
    try {
        return await (kept ? Promise.race([network, new Promise((resolve) => setTimeout(resolve, SHELL_WAIT, kept))]) : network);
    } catch {
        return kept || (await caches.match(OFFLINE)) || Response.error();
    }
}

// Cache first: what is kept here is static or versioned (hashed /build files, livewire.js?id=…, the font, the icon), so a
// kept copy is never stale, and a hanging network cannot hold the till's styles and scripts (lie-fi, OFF-1).
async function file(event) {
    const hit = await caches.match(event.request);
    if (hit) return hit;
    const response = await fetch(event.request);
    keep(event, event.request, response);
    return response;
}

// Only the app's own answer: a redirect (signed out, sent to /login) or an error page is never kept.
function keep(event, key, response) {
    if (!response.ok || response.redirected) return;
    const copy = response.clone();
    event.waitUntil(caches.open(VERSION).then((cache) => cache.put(key, copy)));
}

// A page this worker did not load itself (the first visit, or the page open while a new worker took over) sends its
// address and files, so the till is kept from its very first online load.
self.addEventListener('message', (event) => {
    const { page: path, files = [] } = event.data ?? {};
    const urls = [...(path === SHELL ? [SHELL] : []), ...files].filter((u) => new URL(u, location.origin).origin === location.origin);
    event.waitUntil(caches.open(VERSION).then((cache) => Promise.all(urls.map(async (u) => {
        const response = await fetch(u).catch(() => null);
        if (response?.ok && !response.redirected) await cache.put(u, response);
    }))));
});
