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

    async init() {
        if (typeof window.Capacitor === 'undefined') {
            return;
        }

        try {
            const plugins = window.Capacitor.Plugins || {};
            const NativeBiometric = plugins.NativeBiometric;
            if (!NativeBiometric) return;

            this.plugin = NativeBiometric;
            const result = await this.plugin.isAvailable();
            this.isAvailable = !!(result && result.isAvailable);
        } catch (e) {
            console.warn('[Biometrics] Initialization warning:', e);
        }
    },

    async reinit() {
        this.isAvailable = false;
        this.plugin = null;
        await this.init();
        return this.isAvailable;
    },

    async enroll(username, password) {
        if (!this.isAvailable || !this.plugin) return false;

        try {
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
        if (!this.isAvailable || !this.plugin) return null;

        try {
            if (typeof window.bioLog === 'function') window.bioLog('Verifying biometric identity...');

            await this.plugin.verifyIdentity({
                reason: 'Verify your identity to access your account securely.',
                title: 'Biometric Sign-In',
                subtitle: this.getInstitutionTitle(),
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
        if (!this.isAvailable || localStorage.getItem('biometrics_enrolled') !== 'true') return true;

        const isLoginPage = window.location.pathname.includes('login');

        try {
            const credentials = await this.authenticate();
            if (credentials && credentials.username && credentials.password) {
                if (isLoginPage) {
                    const uField = document.getElementById('username_field') || document.querySelector('input[name="email"]');
                    const pField = document.getElementById('password_field') || document.querySelector('input[name="password"]');
                    const finalEmail = document.getElementById('final-email');
                    const form = document.querySelector('form[action$="/login"]');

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
        });
    };
    if (document.readyState === 'loading') {
        window.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
