const CACHE_NAME = 'bontoc-rescue-pwa-v11';
const OFFLINE_URL = '/offline.html';
const APP_SHELL_URLS = [
    OFFLINE_URL,
    '/manifest.webmanifest',
    '/icons/icon-64.png',
    '/icons/icon-180.png',
    '/icons/icon-192.png',
    '/icons/icon-512.png',
    '/icons/aksyres-logo.png',
    '/icons/icon-maskable-192.png',
    '/icons/icon-maskable-512.png',
];
const NEVER_CACHE_PATHS = new Set([
    '/system/version',
    '/reports/connection',
    '/reports/civilian-collection',
    '/account/system-updates',
    '/sw.js',
    '/auth-password.js',
    '/pwa-helper.js',
    '/pwa-install.js',
    '/manifest.webmanifest',
]);

const isBuildAsset = (url) =>
    url.pathname.startsWith('/build/')
    || url.pathname.startsWith('/icons/');

const networkFresh = (request) => fetch(request, { cache: 'no-store' });

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(APP_SHELL_URLS))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key)))
        ).then(async () => {
            await self.clients.claim();
            const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

            clients.forEach((client) => {
                client.postMessage({ type: 'APP_UPDATED_ACTIVE' });
            });
        })
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;

    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);

    if (request.mode === 'navigate') {
        event.respondWith(
            networkFresh(request)
                .catch(async () => {
                    return caches.match(OFFLINE_URL);
                })
        );
        return;
    }

    if (url.origin !== self.location.origin) {
        return;
    }

    if (NEVER_CACHE_PATHS.has(url.pathname) || /^\/reports\/\d+\/civilian-details$/.test(url.pathname)) {
        event.respondWith(networkFresh(request));
        return;
    }

    if (!isBuildAsset(url)) {
        event.respondWith(
            networkFresh(request)
                .catch(async () => caches.match(request))
        );
        return;
    }

    event.respondWith(
        caches.match(request).then((cachedResponse) => {
            const networkFetch = fetch(request)
                .then((response) => {
                    if (response.ok) {
                        const responseClone = response.clone();
                        caches.open(CACHE_NAME).then((cache) => cache.put(request, responseClone));
                    }
                    return response;
                })
                .catch(() => cachedResponse);

            return cachedResponse || networkFetch;
        })
    );
});

self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

const notificationReportTarget = (data) => {
    const fallback = new URL('/monitoring', self.location.origin).href;
    try {
        if (typeof data?.url !== 'string') return fallback;
        const url = new URL(data.url);
        if (url.origin !== self.location.origin || url.username || url.password
            || !['/reports', '/lora-reports'].includes(url.pathname)
            || url.searchParams.getAll('review').length !== 1) return fallback;
        const value = url.searchParams.get('review');
        const id = Number(value);
        if (!/^[1-9]\d*$/.test(value) || !Number.isSafeInteger(id)) return fallback;
        if (data.reportId !== undefined && String(data.reportId) !== String(id)) return fallback;
        // A notification opens only the requested review, without inheriting
        // stale filters, pagination or a mismatched fragment from its payload.
        return new URL(`${url.pathname}?review=${id}#incident-report-${id}`, self.location.origin).href;
    } catch (_) {
        return fallback;
    }
};

const isReportNotificationWindow = (client) => {
    try {
        const url = new URL(client.url);
        return url.origin === self.location.origin && !url.username && !url.password
            && (['/reports', '/lora-reports', '/monitoring', '/admin'].includes(url.pathname)
                || url.pathname.startsWith('/admin/') || url.pathname.startsWith('/monitoring/'));
    } catch (_) {
        return false;
    }
};

const openNotificationReport = async (target) => {
    const clientApi = self.clients;
    let windows = [];
    try {
        if (typeof clientApi?.matchAll === 'function') {
            windows = await clientApi.matchAll({ type: 'window', includeUncontrolled: true });
        }
    } catch (_) { /* A new window can still open when existing clients are unavailable. */ }
    const candidates = Array.isArray(windows) ? windows.filter(isReportNotificationWindow) : [];
    const client = candidates.find((candidate) => candidate.url === target) || candidates[0];
    if (client && typeof client.navigate === 'function') {
        try {
            // Reload an exact match too: its review modal may have been closed.
            const navigated = await client.navigate(target);
            if (typeof navigated?.focus === 'function') {
                await navigated.focus();
                return;
            }
        } catch (_) { /* Navigation/focus may fail after a tab closes; use a new window. */ }
    }
    if (typeof clientApi?.openWindow === 'function') await clientApi.openWindow(target);
};

self.addEventListener('notificationclick', (event) => {
    try { event.notification?.close(); } catch (_) { /* Closing cannot prevent opening the review. */ }
    const target = notificationReportTarget(event.notification?.data);
    event.waitUntil(openNotificationReport(target).catch(() => {
        // Browser window restrictions cannot be bypassed, and must not leave
        // an unhandled rejection in the service worker.
    }));
});
