/**
 * FrontField Notifications Module
 * Interface for native Firebase Push Notifications (guarded for non-FCM variants)
 */
const FrontFieldNotifications = {
    plugin: null,

    async init() {
        if (typeof window.Capacitor === 'undefined') return;

        // Prevent fatal FirebaseApp IllegalStateException on variants built without Firebase client config
        if (window.NativeShell && typeof window.NativeShell.isPushReady === 'function') {
            try {
                if (!window.NativeShell.isPushReady()) {
                    return;
                }
            } catch (e) {
                return;
            }
        }

        try {
            const plugins = window.Capacitor.Plugins || {};
            const PushNotifications = plugins.PushNotifications;
            if (!PushNotifications) return;

            this.plugin = PushNotifications;
            this.setupListeners();
            await this.register();
        } catch (e) {
            console.warn('[Notifications] Push setup skipped:', e);
        }
    },

    async register() {
        if (!this.plugin) return;

        try {
            let perm = await this.plugin.checkPermissions();
            if (perm.receive === 'prompt') {
                perm = await this.plugin.requestPermissions();
            }
            if (perm.receive !== 'granted') return;
            await this.plugin.register();
        } catch (e) {
            console.warn('[Notifications] Register skipped:', e);
        }
    },

    setupListeners() {
        this.plugin.addListener('registration', (token) => {
            if (!token || !token.value) return;
            try { localStorage.setItem('push_token', token.value); } catch (e) {}
            this.sendTokenToServer(token.value);
        });

        this.plugin.addListener('registrationError', (error) => {
            console.warn('[Notifications] Registration error:', error);
        });

        this.plugin.addListener('pushNotificationReceived', (notification) => {
            if (typeof notify === 'function' && notification) {
                notify((notification.title || 'Alert') + ': ' + (notification.body || ''), 'info');
            }
        });

        this.plugin.addListener('pushNotificationActionPerformed', (notification) => {
            const url = notification && notification.notification && notification.notification.data && notification.notification.data.url;
            if (url) window.location.href = url;
        });
    },

    async sendTokenToServer(token) {
        try {
            await fetch('/user/update-push-token', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                },
                body: JSON.stringify({ token: token })
            });
        } catch (e) {
            console.warn('[Notifications] Token sync failed:', e);
        }
    }
};

window.FrontFieldNotifications = FrontFieldNotifications;
(function () {
    const start = () => FrontFieldNotifications.init();
    if (document.readyState === 'loading') {
        window.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
