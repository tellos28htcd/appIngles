// Service worker de AppIngles (PWA): muestra los avisos push y contesta la oferta de lugar desde la notificación.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let payload = {};
    try {
        payload = event.data ? event.data.json() : {};
    } catch {
        payload = { title: 'AppIngles', body: event.data ? event.data.text() : '' };
    }
    const { title = 'AppIngles', ...options } = payload;
    event.waitUntil(self.registration.showNotification(title, options));
});

async function openUrl(url) {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of windows) {
        if (client.url === url && 'focus' in client) {
            return client.focus();
        }
    }
    return self.clients.openWindow(url);
}

async function respond(data, answer) {
    try {
        const response = await fetch(data.respond, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ answer }),
        });
        const result = await response.json();
        await self.registration.showNotification('AppIngles', { body: result.message, icon: '/icons/icon-192.png', badge: '/icons/badge-96.png' });
    } catch {
        // Sin conexión: se abre la pantalla de la oferta para contestar ahí.
        await openUrl(data.url);
    }
}

self.addEventListener('notificationclick', (event) => {
    const data = event.notification.data || {};
    event.notification.close();

    if ((event.action === 'accept' || event.action === 'decline') && data.respond) {
        event.waitUntil(respond(data, event.action));
    } else if (data.url) {
        event.waitUntil(openUrl(data.url));
    }
});
