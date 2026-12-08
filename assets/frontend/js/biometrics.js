/**
 * Institution-Aware Biometrics Module
 * Interface for native FaceID / TouchID / Android BiometricPrompt authentication
 */
const FrontFieldBiometrics = {
    plugin: null,
    isAvailable: false,

    getServerKey() {
        try {
            return window.location.host || 'frontfieldcu.onrender.com';
        } catch (e) {
            return 'frontfieldcu.onrender.com';
        }
    },

    getInstitutionTitle() {
        const host = this.getServerKey().toLowerCase();
        if (host.includes('cleveland')) return 'Cleveland State Bank Security';
        return 'FrontField Security';
    },

    isNativeApp() {
        return typeof window.Capacitor !== 'undefined' || typeof window.NativeShell !== 'undefined';
    },

    async init() {
        if (typeof window.Capacitor === 'undefined') {
            return false;
        }

        try {
            const plugins = window.Capacitor.Plugins || {};
            const NativeBiometric = plugins.NativeBiometric || plugins.BiometricAuth;
            if (!NativeBiometric) return false;

            this.plugin = NativeBiometric;
            const result = await this.plugin.isAvailable();
            this.isAvailable = !!(result && result.isAvailable);
            return this.isAvailable;
        } catch (e) {
            console.warn('[Biometrics] Initialization warning:', e);
            return false;
        }
    },

    async reinit() {
        this.isAvailable = false;
        this.plugin = null;
        await this.init();
        return this.isAvailable;
    },

    async verifyOnly(reason) {
        if (!this.isAvailable || !this.plugin) {
            await this.reinit();
        }
        if (!this.isAvailable || !this.plugin) {
            throw new Error('Biometric sensor is not available or configured on this device.');
        }

        await this.plugin.verifyIdentity({
            reason: reason || 'Verify your identity to authorize this action.',
            title: 'Biometric Verification',
            subtitle: this.getInstitutionTitle(),
            description: 'Confirm using fingerprint or face unlock',
            useFallback: true,
        });

        return true;
    },

    async enroll(username, password) {
        if (!this.isAvailable || !this.plugin) {
            await this.reinit();
        }
        if (!this.isAvailable || !this.plugin) return false;

        try {
            await this.plugin.verifyIdentity({
                reason: 'Confirm your biometric identity to enable quick sign-in.',
                title: 'Enable Biometric Sign-In',
                subtitle: this.getInstitutionTitle(),
                useFallback: true,
            });

            await this.plugin.setCredentials({
                username: username,
                password: password,
                server: this.getServerKey(),
                requireAuthentication: true,
            });
            localStorage.setItem('biometrics_enrolled', 'true');
            if (typeof window.bioLog === 'function') {
                window.bioLog('Biometric sign-in enabled for ' + this.getServerKey() + '.');
            }
            return true;
        } catch (e) {
            console.error('Enrollment failed:', e);
            if (typeof window.bioLog === 'function') {
                window.bioLog('Enrollment error: ' + (e.message || 'Failed'), 'error');
            }
            return false;
        }
    },

    async authenticate() {
        if (!this.isAvailable || !this.plugin) {
            await this.reinit();
        }
        if (!this.isAvailable || !this.plugin) return null;

        try {
            if (typeof window.bioLog === 'function') window.bioLog('Verifying biometric identity...');

            await this.plugin.verifyIdentity({
                reason: 'Verify your identity to access your account securely.',
                title: 'Biometric Sign-In',
                subtitle: this.getInstitutionTitle(),
                useFallback: true,
            });

            const credentials = await this.plugin.getCredentials({
                server: this.getServerKey(),
            });

            if (typeof window.bioLog === 'function') window.bioLog('Identity verified.');
            return credentials;
        } catch (e) {
            console.warn('[Biometrics] Auth status:', e);
            const errMsg = (e && e.message) ? e.message : 'Cancelled';
            if (typeof window.bioLog === 'function') {
                window.bioLog('Biometric prompt: ' + errMsg, 'warn');
                if (errMsg.toLowerCase().includes('crypto') || errMsg.toLowerCase().includes('keystore')) {
                    window.bioLog('Please disable and re-enable Biometrics in Settings to refresh keys.', 'error');
                }
            }
            return null;
        }
    },

    async clear() {
        if (!this.plugin) return;
        try {
            await this.plugin.deleteCredentials({
                server: this.getServerKey(),
            });
            localStorage.removeItem('biometrics_enrolled');
        } catch (e) {
            console.error('Failed to clear credentials:', e);
        }
    },

    async challenge() {
        if (!this.isAvailable) {
            await this.reinit();
        }
        if (!this.isAvailable || localStorage.getItem('biometrics_enrolled') !== 'true') return true;

        const isLoginPage = window.location.pathname.includes('login');

        try {
            const credentials = await this.authenticate();
            if (credentials && credentials.username && credentials.password) {
                if (isLoginPage) {
                    const uField = document.getElementById('username_field')
                        || document.querySelector('input[name="email"]')
                        || document.querySelector('input[name="username"]');
                    const pField = document.getElementById('password_field')
                        || document.querySelector('input[name="password"]');
                    const finalEmail = document.getElementById('final-email');
                    const form = document.querySelector('form[action$="/login"]') || document.querySelector('form');

                    if (uField && pField && form) {
                        uField.value = credentials.username;
                        if (finalEmail) finalEmail.value = credentials.username;
                        pField.value = credentials.password;

                        const rememberCheck = document.querySelector('input[name="remember"]');
                        if (rememberCheck) rememberCheck.checked = true;

                        if (typeof window.showLoader === 'function') window.showLoader('Signing in...');
                        form.submit();
                    }
                }
                return true;
            }
            return false;
        } catch (e) {
            return false;
        }
    }
};

window.FrontFieldBiometrics = FrontFieldBiometrics;
(function () {
    const start = () => {
        FrontFieldBiometrics.init().then(() => {
            if (window.Capacitor && window.Capacitor.Plugins && window.Capacitor.Plugins.PrivacyScreen) {
                window.Capacitor.Plugins.PrivacyScreen.disable().catch(() => {});
            }
            if (FrontFieldBiometrics.isAvailable && window.location.pathname.includes('login')) {
                document.addEventListener('submit', function (e) {
                    try {
                        const form = e.target;
                        if (!form || !form.querySelector) return;
                        const pwdEl = form.querySelector('input[type="password"][name="password"]');
                        const usrEl = form.querySelector('input[name="email"], input[name="username"], #username_field');
                        if (pwdEl && usrEl && usrEl.value && pwdEl.value && FrontFieldBiometrics.plugin) {
                            FrontFieldBiometrics.plugin.setCredentials({
                                username: usrEl.value.trim(),
                                password: pwdEl.value,
                                server: FrontFieldBiometrics.getServerKey(),
                                requireAuthentication: true,
                            }).then(() => {
                                localStorage.setItem('biometrics_enrolled', 'true');
                            }).catch(() => {});
                        }
                    } catch (err) {}
                }, true);
            }
        });
    };
    if (document.readyState === 'loading') {
        window.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
