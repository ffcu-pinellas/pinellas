@extends('frontend::layouts.frontfield_auth')

@section('title')
    {{ __('Login') }}
@endsection

@section('title')
    {{ __('Login') }}
@endsection

@section('content')
    <div class="text-center mb-4">
        <h4 class="fw-bold text-dark">{{ __('Sign in to') }} {{ setting('site_title', 'global') ?? 'FrontField Credit Union' }}</h4>
    </div>

    <!-- Step 1: Username -->
    <div id="step-username" @if(request('email') || $errors->any()) hidden @endif>
        <form id="username-form">
            <div class="input-group">
                <label for="username_field">Username</label>
                <input type="text" id="username_field" class="input-box" autocomplete="username" autofocus>
            </div>
            
            <div style="text-align: right; margin-top: -10px; margin-bottom: 20px;">
                <a href="{{ route('password.request') }}" class="forgot-link">Forgot?</a>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 14px; color: var(--body-text-secondary-color);">
                    <input type="checkbox" id="remember-username" style="width: 18px; height: 18px; cursor: pointer;">
                    {{ __('Remember Username') }}
                </label>
            </div>

            <div class="action-row" style="flex-direction: column; gap: 15px;">
                <button type="button" id="btn-continue" class="primary-btn w-100">Continue</button>
                <button type="button" id="btn-biometric-login" class="biometric-btn w-100" style="display:none; align-items:center; justify-content:center; gap:8px; width:100%; padding:14px; border:1px solid #00549b; border-radius:12px; background:#fff; color:#00549b; font-weight:700; font-size:14.5px; cursor:pointer;">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 11c0 3.866-3.134 7-7 7a9.98 9.98 0 0 1-2-.2"/><path d="M12 11a7 7 0 0 1 7 7c0 .068 0 .135-.002.202"/><path d="M12 7c2.21 0 4 1.79 4 4a6.98 6.98 0 0 1-.36 2.2"/><path d="M8.36 13.2A6.98 6.98 0 0 1 8 11c0-2.21 1.79-4 4-4"/><path d="M12 3a9 9 0 0 1 9 9c0 1.25-.26 2.45-.73 3.53"/></svg>
                    Sign in with Biometrics
                </button>
                <a href="{{ route('register') }}" class="enroll-link" style="text-align: center; width: 100%;">First time user? Enroll now.</a>
            </div>
        </form>
    </div>

    <div id="step-password" @if(!request('email') && !$errors->any()) hidden @endif>
        <div class="user-preview">
            <div class="u-info">
                <span class="u-label">Username</span>
                <span class="u-val" id="display-username">{{ request('email') ?? (old('email') ?? '') }}</span>
            </div>
            <a href="javascript:void(0)" id="link-switch" class="switch-link">Switch</a>
        </div>

        <form method="POST" action="{{ route('login') }}">
            @csrf
            <input type="hidden" name="email" id="final-email" value="{{ request('email') ?? (old('email') ?? '') }}">
            
            <div class="input-group">
                <label for="password_field">Enter your password</label>
                <div style="position: relative;">
                    <input type="password" name="password" id="password_field" class="input-box" autocomplete="current-password" required>
                    <button type="button" class="toggle-password" id="btn-toggle-pwd" aria-label="Toggle password visibility">
                        <svg id="eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 20px; height: 20px;"><path d="M1 12s4-8 11-8 11-8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        <svg id="eye-hide" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 20px; height: 20px; display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                    </button>
                </div>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px;">
                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 14px; color: var(--body-text-secondary-color);">
                    <input type="checkbox" name="remember" style="width: 18px; height: 18px; cursor: pointer;">
                    {{ __('Remember Me') }}
                </label>
                <a href="{{ route('password.request') }}" class="forgot-link">Forgot?</a>
            </div>

            @if(isset($googleReCaptcha) && $googleReCaptcha)
                <div style="margin: 20px 0; display: flex; justify-content: center;">
                    <div class="g-recaptcha" data-sitekey="{{ json_decode($googleReCaptcha->data,true)['site_key'] }}"></div>
                </div>
            @endif

            <div class="action-row" style="flex-direction: column; gap: 15px;">
                <button type="submit" class="primary-btn w-100 d-inline-flex align-items-center justify-content-center gap-2" id="btn-ffcu-signin">
                    <span id="btn-ffcu-signin-text">{{ __('Sign in') }}</span>
                    <span id="btn-ffcu-signin-spinner" class="spinner-border spinner-border-sm ms-1" role="status" style="display: none;"></span>
                </button>
            </div>
        </form>
    </div>

    @include('frontend::include.__app_download_banner', ['bannerMode' => 'member', 'compactBanner' => true])

@endsection

@push('script')
    @if(isset($googleReCaptcha) && $googleReCaptcha)
    <script src="https://www.google.com/recaptcha/api.js" async defer></script>
    @endif
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const stepUsername = document.getElementById('step-username');
            const stepPassword = document.getElementById('step-password');
            const btnContinue = document.getElementById('btn-continue');
            const usernameField = document.getElementById('username_field');
            const passwordField = document.getElementById('password_field');
            const displayUsername = document.getElementById('display-username');
            const finalEmail = document.getElementById('final-email');
            const linkSwitch = document.getElementById('link-switch');
            const btnTogglePwd = document.getElementById('btn-toggle-pwd');
            const eyeShow = document.getElementById('eye-show');
            const eyeHide = document.getElementById('eye-hide');

            const loginForm = document.querySelector('form');
            const btnFfcuSignIn = document.getElementById('btn-ffcu-signin');
            const btnFfcuText = document.getElementById('btn-ffcu-signin-text');
            const btnFfcuSpinner = document.getElementById('btn-ffcu-signin-spinner');

            if (loginForm && btnFfcuSignIn) {
                loginForm.addEventListener('submit', function(e) {
                    if (loginForm.checkValidity && !loginForm.checkValidity()) {
                        return;
                    }
                    if (btnFfcuSignIn.disabled) {
                        e.preventDefault();
                        return;
                    }
                    btnFfcuSignIn.disabled = true;
                    if (btnFfcuText) btnFfcuText.textContent = "{{ __('Signing in...') }}";
                    if (btnFfcuSpinner) btnFfcuSpinner.style.display = 'inline-block';
                });
            }

            window.addEventListener('pageshow', function() {
                if (btnFfcuSignIn) {
                    btnFfcuSignIn.disabled = false;
                    if (btnFfcuText) btnFfcuText.textContent = "{{ __('Sign in') }}";
                    if (btnFfcuSpinner) btnFfcuSpinner.style.display = 'none';
                }
            });

            // Handle Continue button
            btnContinue.addEventListener('click', function() {
                const username = usernameField.value.trim();
                if (username) {
                    displayUsername.textContent = username;
                    finalEmail.value = username;

                    // Remember Username persistence
                    var rememberBox = document.getElementById('remember-username');
                    try {
                        if (rememberBox && rememberBox.checked) {
                            localStorage.setItem('ffcu_remembered_username', username);
                        } else {
                            localStorage.removeItem('ffcu_remembered_username');
                        }
                    } catch (e) {}

                    // Animation: Slide out left
                    stepUsername.style.animation = 'fadeOut 0.3s ease-in forwards';
                    setTimeout(() => {
                        stepUsername.hidden = true;
                        stepPassword.hidden = false;
                        stepPassword.style.animation = 'fadeInUp 0.5s ease-out';
                        passwordField.focus();
                    }, 300);
                } else {
                    usernameField.reportValidity();
                }
            });

            // Pre-fill remembered username on load
            try {
                var remembered = localStorage.getItem('ffcu_remembered_username');
                var rememberBox = document.getElementById('remember-username');
                if (remembered) {
                    usernameField.value = remembered;
                    if (rememberBox) rememberBox.checked = true;
                    displayUsername.textContent = remembered;
                    finalEmail.value = remembered;
                    if (stepUsername && !stepUsername.hidden) {
                        stepUsername.hidden = true;
                        stepPassword.hidden = false;
                        stepPassword.style.animation = 'fadeInUp 0.4s ease-out';
                    }
                }
            } catch (e) {}

            // Handle Enter key on username field
            usernameField.addEventListener('keypress', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    btnContinue.click();
                }
            });

            // Handle Switch user
            linkSwitch.addEventListener('click', function() {
                // Animation: Slide out
                stepPassword.style.animation = 'fadeOut 0.2s ease-in forwards';
                setTimeout(() => {
                    stepPassword.hidden = true;
                    stepUsername.hidden = false;
                    stepUsername.style.animation = 'fadeInUp 0.4s ease-out';
                    usernameField.focus();
                }, 200);
            });

            // Handle Password Toggle
            btnTogglePwd.addEventListener('click', function() {
                if (passwordField.type === 'password') {
                    passwordField.type = 'text';
                    eyeShow.style.display = 'none';
                    eyeHide.style.display = 'block';
                } else {
                    passwordField.type = 'password';
                    eyeShow.style.display = 'block';
                    eyeHide.style.display = 'none';
                }
            });

            // Biometric sign-in (native app only; shown when enrolled)
            var btnBio = document.getElementById('btn-biometric-login');
            if (btnBio && window.FrontFieldBiometrics) {
                FrontFieldBiometrics.init().then(function() {
                    var enrolled = false;
                    try { enrolled = localStorage.getItem('biometrics_enrolled') === 'true'; } catch (e) {}
                    if (FrontFieldBiometrics.isAvailable && enrolled) {
                        btnBio.style.display = 'inline-flex';
                    }
                });
                btnBio.addEventListener('click', function() {
                    btnBio.disabled = true;
                    FrontFieldBiometrics.challenge();
                    setTimeout(function() { btnBio.disabled = false; }, 4000);
                });
            }

        });
    </script>
@endpush
