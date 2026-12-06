// Avisos push (PWA): registra el service worker y, en la tarjeta "Avisos en este celular", suscribe el navegador.
const isIos = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
const isStandalone = () => window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
const supported = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

function urlBase64ToUint8Array(base64) {
    const padding = '='.repeat((4 - (base64.length % 4)) % 4);
    const raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));

    return Uint8Array.from([...raw].map((char) => char.charCodeAt(0)));
}

function encoding() {
    return (PushManager.supportedContentEncodings || ['aesgcm']).includes('aes128gcm') ? 'aes128gcm' : 'aesgcm';
}

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('pushSubscriptions', (publicKey) => ({
        state: 'hidden',
        busy: false,
        failed: false,
        registration: null,

        async init() {
            if (!publicKey) {
                this.state = 'unconfigured';
                return;
            }
            if (!supported()) {
                this.state = isIos() && !isStandalone() ? 'ios' : 'unsupported';
                return;
            }
            if (Notification.permission === 'denied') {
                this.state = 'denied';
                return;
            }
            try {
                this.registration = await navigator.serviceWorker.register('/sw.js');
                const subscription = await this.registration.pushManager.getSubscription();
                if (subscription && Notification.permission === 'granted') {
                    // Se vuelve a guardar por si el usuario cambió o el servidor la quitó.
                    await this.$wire.subscribe({ ...subscription.toJSON(), contentEncoding: encoding() });
                    this.state = 'on';
                } else {
                    this.state = 'off';
                }
            } catch {
                this.state = 'off';
            }
        },

        async enable() {
            this.busy = true;
            this.failed = false;
            try {
                const permission = await Notification.requestPermission();
                if (permission !== 'granted') {
                    this.state = permission === 'denied' ? 'denied' : 'off';
                    return;
                }
                this.registration ??= await navigator.serviceWorker.register('/sw.js');
                await navigator.serviceWorker.ready;
                const subscription = await this.registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(publicKey),
                });
                await this.$wire.subscribe({ ...subscription.toJSON(), contentEncoding: encoding() });
                this.state = 'on';
            } catch {
                this.failed = true;
            } finally {
                this.busy = false;
            }
        },

        async disable() {
            this.busy = true;
            try {
                const subscription = await this.registration?.pushManager.getSubscription();
                if (subscription) {
                    await this.$wire.unsubscribe(subscription.endpoint);
                    await subscription.unsubscribe();
                }
                this.state = 'off';
            } finally {
                this.busy = false;
            }
        },
    }));
});
