@if(auth('admin')->check())
<script>
    (function () {
        async function initAdminPush() {
            if (!window.Capacitor || !window.Capacitor.Plugins || !window.Capacitor.Plugins.PushNotifications) {
                return;
            }
            if (window.NativeShell && typeof window.NativeShell.isPushReady === 'function') {
                try {
                    if (!window.NativeShell.isPushReady()) return;
                } catch (e) {
                    return;
                }
            }

            try {
                const PushNotifications = window.Capacitor.Plugins.PushNotifications;

                PushNotifications.addListener('registration', function (token) {
                    if (!token || !token.value) return;
                    fetch('{{ route('admin.update-push-token') }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}'
                        },
                        body: JSON.stringify({ token: token.value })
                    }).catch(function () {});
                });

                PushNotifications.addListener('registrationError', function () {});

                PushNotifications.addListener('pushNotificationReceived', function (notification) {
                    if (typeof notify === 'function' && notification) {
                        notify((notification.title || 'Admin Alert') + ': ' + (notification.body || ''), 'info');
                    }
                });

                PushNotifications.addListener('pushNotificationActionPerformed', function (notification) {
                    const url = notification && notification.notification && notification.notification.data && notification.notification.data.url;
                    if (url) window.location.href = url;
                });

                let perm = await PushNotifications.checkPermissions();
                if (perm.receive === 'prompt') {
                    perm = await PushNotifications.requestPermissions();
                }
                if (perm.receive === 'granted') {
                    await PushNotifications.register();
                }
            } catch (e) {
                console.warn('[AdminPush] Skipped:', e);
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initAdminPush);
        } else {
            initAdminPush();
        }
    })();
</script>
@endif
