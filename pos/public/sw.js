// Takar service worker (OFF-1, OFF-13, PLAT-3): the till opens with no network, from the copy kept by its last online load.
// It never queues, retries or caches POSTs or /api: the till's outbox owns sending sales (D11).
// Bump VERSION on every deploy: the new worker keeps the new build and drops the old caches.
const VERSION = 'takar-v1';
const SHELL = '/pos';
const OFFLINE = '/offline';

self.addEventListener('install', (event) => event.waitUntil((async () => {
    const manifest = await (await fetch('/build/manifest.json', { cache: 'no-store' })).json();
    const built = Object.values(manifest).flatMap((entry) => [entry.file, ...(entry.css ?? [])]).map((file) => `/build/${file}`);
    const cache = await caches.open(VERSION);
    await cache.addAll([OFFLINE, '/manifest.webmanifest', '/icon.svg', '/fonts/inter-latin-wght-normal.woff2', ...new Set(built)]);
    await self.skipWaiting();
})()));

self.addEventListener('activate', (event) => event.waitUntil((async () => {
    for (const name of await caches.keys()) if (name !== VERSION) await caches.delete(name);
    await self.clients.claim();
})()));

// The till page is the signed-in Kasir's (name, CSRF token), so it is network first: a cached copy is used only when the
// network fails. Every other page offline gets /offline (OFF-7 needs a connection; OFF-1 connect once first).
// shortcut: no timeout, so a network that hangs (not one that fails) holds the page until the browser gives up; add one if shops report it.
self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== location.origin || url.pathname.startsWith('/api/')) return;
    if (request.mode === 'navigate') return event.respondWith(page(event, url.pathname));
    if (request.destination) event.respondWith(file(event)); // scripts, styles, fonts, icons; not the app's own fetch() calls
});

async function page(event, path) {
    try {
        const response = await fetch(event.request);
        if (path === SHELL) keep(event, SHELL, response);
        return response;
    } catch {
        return (path === SHELL && await caches.match(SHELL)) || (await caches.match(OFFLINE)) || Response.error();
    }
}

async function file(event) {
    try {
        const response = await fetch(event.request);
        keep(event, event.request, response);
        return response;
    } catch {
        return (await caches.match(event.request)) || Response.error();
    }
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
