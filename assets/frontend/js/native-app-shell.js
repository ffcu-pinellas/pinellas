/**
 * Native App Shell Speed & UX Enhancer
 * Runs smoothly inside Capacitor / NativeShell Android WebView to remove web-like friction:
 *  - Speculative prefetching on idle and touchstart/pointerdown
 *  - Slim native top navigation progress bar (replacing slow full-screen white/blur stalls)
 *  - Gentle pull-to-refresh at scrollY === 0
 *  - Proactive native permission & splash cleanup
 */
(function () {
    'use strict';

    const isNative = typeof window.Capacitor !== 'undefined' || typeof window.NativeShell !== 'undefined';
    if (!isNative) return;

    try {
        document.documentElement.classList.add('ff-native-app');
    } catch (e) {}

    const prefetched = new Set();
    const isCsb = window.location.host.toLowerCase().includes('cleveland');
    const brandColor = isCsb ? '#c8232c' : '#00549b';

    function injectStylesAndBar() {
        if (!document.getElementById('ff-native-shell-styles')) {
            const style = document.createElement('style');
            style.id = 'ff-native-shell-styles';
            style.textContent = `
                html.ff-native-app, html.ff-native-app body {
                    -webkit-tap-highlight-color: transparent;
                    overscroll-behavior-y: contain;
                    touch-action: manipulation;
                    max-width: 100vw;
                    overflow-x: hidden;
                    animation: ffNativePageEnter 0.14s ease-out;
                }
                @keyframes ffNativePageEnter {
                    from { opacity: 0.88; transform: translate3d(0, 4px, 0); }
                    to { opacity: 1; transform: translate3d(0, 0, 0); }
                }
                html.ff-native-app a, html.ff-native-app button {
                    transition: transform 0.1s ease, opacity 0.12s ease;
                }
                html.ff-native-app a:active, html.ff-native-app button:active {
                    opacity: 0.88;
                }
                #ff-native-progress {
                    position: fixed;
                    top: 0;
                    left: 0;
                    height: 3px;
                    width: 0;
                    background: ${brandColor};
                    z-index: 2147483647;
                    pointer-events: none;
                    opacity: 0;
                    transition: width 0.25s ease, opacity 0.2s ease;
                }
                #ff-native-progress.active {
                    opacity: 1;
                    width: 78%;
                }
                #ff-native-ptr {
                    position: fixed;
                    top: -48px;
                    left: 50%;
                    transform: translateX(-50%);
                    background: #fff;
                    color: ${brandColor};
                    border-radius: 999px;
                    padding: 6px 14px;
                    font-size: 12px;
                    font-weight: 700;
                    box-shadow: 0 6px 20px rgba(15, 23, 42, 0.18);
                    z-index: 2147483646;
                    transition: top 0.18s ease, opacity 0.18s ease;
                    opacity: 0;
                    pointer-events: none;
                }
            `;
            document.head.appendChild(style);
        }

        if (!document.getElementById('ff-native-progress')) {
            const bar = document.createElement('div');
            bar.id = 'ff-native-progress';
            document.body.appendChild(bar);
        }

        if (!document.getElementById('ff-native-ptr')) {
            const ptr = document.createElement('div');
            ptr.id = 'ff-native-ptr';
            ptr.innerHTML = '<i class="fas fa-sync-alt me-1"></i> Release to refresh';
            document.body.appendChild(ptr);
        }
    }

    function canPrefetchUrl(urlStr) {
        if (!urlStr) return false;
        try {
            const u = new URL(urlStr, window.location.origin);
            if (u.origin !== window.location.origin) return false;
            const p = u.pathname.toLowerCase();
            if (p.includes('logout') || p.includes('delete') || p.includes('export') || p.includes('download')) return false;
            if (u.href === window.location.href) return false;
            return true;
        } catch (e) {
            return false;
        }
    }

    function prefetchUrl(urlStr) {
        if (!canPrefetchUrl(urlStr) || prefetched.has(urlStr)) return;
        prefetched.add(urlStr);
        try {
            const link = document.createElement('link');
            link.rel = 'prefetch';
            link.as = 'document';
            link.href = urlStr;
            document.head.appendChild(link);
        } catch (e) {}
    }

    function startProgressBar() {
        const bar = document.getElementById('ff-native-progress');
        if (bar) {
            bar.classList.add('active');
        }
    }

    function finishProgressBar() {
        const bar = document.getElementById('ff-native-progress');
        if (bar) {
            bar.classList.remove('active');
            bar.style.width = '0';
        }
    }

    function initNavigationUX() {
        document.addEventListener('pointerdown', function (e) {
            const a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
            if (a && a.href && !a.hasAttribute('download') && a.target !== '_blank') {
                prefetchUrl(a.href);
            }
        }, { passive: true });

        document.addEventListener('click', function (e) {
            const a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
            if (!a || !a.href || a.target === '_blank' || a.hasAttribute('download')) return;
            const hrefAttr = a.getAttribute('href') || '';
            if (hrefAttr.startsWith('#') || hrefAttr.startsWith('javascript:') || hrefAttr.startsWith('mailto:') || hrefAttr.startsWith('tel:')) return;
            if (e.metaKey || e.ctrlKey || e.shiftKey) return;
            try {
                const u = new URL(a.href, window.location.origin);
                if (u.origin === window.location.origin) {
                    startProgressBar();
                }
            } catch (err) {}
        }, true);

        window.addEventListener('pageshow', finishProgressBar);
        window.addEventListener('load', function () {
            finishProgressBar();
            // Hide SplashScreen defensively
            try {
                if (window.Capacitor && window.Capacitor.Plugins && window.Capacitor.Plugins.SplashScreen) {
                    window.Capacitor.Plugins.SplashScreen.hide().catch(function () {});
                }
            } catch (e) {}

            // Speculative idle prefetch of key routes visible on the page
            const schedulePrefetch = window.requestIdleCallback || function (cb) { setTimeout(cb, 450); };
            schedulePrefetch(function () {
                const selectors = [
                    'a[href*="/user/dashboard"]',
                    'a[href*="/user/accounts"]',
                    'a[href*="/user/fund-transfer"]',
                    'a[href*="/user/deposit"]',
                    'a[href*="/user/setting"]'
                ];
                selectors.forEach(function (sel) {
                    const el = document.querySelector(sel);
                    if (el && el.href) prefetchUrl(el.href);
                });
            });
        });
    }

    function initPullToRefresh() {
        let startY = 0;
        let pulling = false;
        let ready = false;

        document.addEventListener('touchstart', function (e) {
            if (window.scrollY > 4 || e.touches.length !== 1) return;
            if (e.target && e.target.closest && e.target.closest('.modal, input, textarea, select, [data-bs-dismiss]')) return;
            startY = e.touches[0].clientY;
            pulling = true;
            ready = false;
        }, { passive: true });

        document.addEventListener('touchmove', function (e) {
            if (!pulling || e.touches.length !== 1) return;
            const delta = e.touches[0].clientY - startY;
            const ptr = document.getElementById('ff-native-ptr');
            if (!ptr) return;
            if (delta > 35 && window.scrollY <= 2) {
                const topPx = Math.min(20, -42 + delta * 0.5);
                ptr.style.top = topPx + 'px';
                ptr.style.opacity = '1';
                ready = delta > 115;
                ptr.innerHTML = ready
                    ? '<i class="fas fa-sync-alt fa-spin me-1"></i> Release to reload'
                    : '<i class="fas fa-arrow-down me-1"></i> Pull down to refresh';
            } else if (delta <= 10) {
                ptr.style.opacity = '0';
                ptr.style.top = '-48px';
            }
        }, { passive: true });

        document.addEventListener('touchend', function () {
            const ptr = document.getElementById('ff-native-ptr');
            if (ptr) {
                ptr.style.opacity = '0';
                ptr.style.top = '-48px';
            }
            if (pulling && ready) {
                startProgressBar();
                window.location.reload();
            }
            pulling = false;
            ready = false;
        }, { passive: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            injectStylesAndBar();
            initNavigationUX();
            initPullToRefresh();
        });
    } else {
        injectStylesAndBar();
        initNavigationUX();
        initPullToRefresh();
    }
})();
