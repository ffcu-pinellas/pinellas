<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
@include('backend.include.__head')

<body>
<div id="ff-nav-progress"></div>
<!--Full Layout-->
<div class="layout">
    <!--Notification-->
    @include('global._notify')

    <!--Header-->
    @include('backend.include.__header')
    <!--/Header-->

    <!--Side Nav-->
    @include('backend.include.__side_nav')
    <!--/Side Nav-->

    <!--Page Content-->
    <div class="page-container">
        @yield('content')
    </div>
    <!--Page Content-->
</div>
<!--/Full Layout-->

<!-- Mobile Admin Bottom Navigation Dock -->
<nav class="ff-admin-mobile-dock" aria-label="Admin Quick Navigation">
    <a href="{{ route('admin.dashboard') }}" class="ff-admin-dock-item {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">
        <i data-lucide="layout-dashboard"></i>
        <span>Overview</span>
    </a>
    <a href="{{ route('admin.fund.transfer.pending') }}" class="ff-admin-dock-item {{ request()->routeIs('admin.fund.transfer*') ? 'active' : '' }}">
        <i data-lucide="clock"></i>
        <span>Pending</span>
    </a>
    <a href="{{ route('admin.remote.deposit.index') }}" class="ff-admin-dock-item {{ request()->routeIs('admin.remote.deposit*') ? 'active' : '' }}">
        <i data-lucide="camera"></i>
        <span>Deposits</span>
    </a>
    <a href="{{ route('admin.user.index') }}" class="ff-admin-dock-item {{ request()->routeIs('admin.user*') ? 'active' : '' }}">
        <i data-lucide="users"></i>
        <span>Members</span>
    </a>
    <button type="button" class="ff-admin-dock-item" id="ffAdminMobileMenuBtn" onclick="var l=document.querySelector('.layout'); if(l){ l.classList.toggle('nav-folded'); }">
        <i data-lucide="menu"></i>
        <span>Menu</span>
    </button>
</nav>

@include('backend.include.__script')
<script src="{{ asset('assets/frontend/js/native-app-shell.js') }}?v=1.0"></script>
<script>
    (function () {
        // Ensure mobile sidebar starts CLOSED on load and closes when tapping content/nav links
        function closeMobileSidebar() {
            var l = document.querySelector('.layout');
            if (window.innerWidth <= 991 && l) {
                l.classList.remove('nav-folded');
            }
        }
        closeMobileSidebar();
        document.addEventListener('DOMContentLoaded', function () {
            closeMobileSidebar();
            document.addEventListener('click', function (e) {
                if (window.innerWidth > 991) return;
                var l = document.querySelector('.layout');
                if (!l || !l.classList.contains('nav-folded')) return;
                if (e.target.closest('.side-nav a:not([data-bs-toggle])') ||
                    (!e.target.closest('.side-nav') && !e.target.closest('.sidebar-toggle') && !e.target.closest('#ffAdminMobileMenuBtn'))) {
                    l.classList.remove('nav-folded');
                }
            });
        });
    })();
</script>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Capacitor Android Back Button Handling for Admin
        if (window.Capacitor && window.Capacitor.Plugins.App) {
            let lastBackPress = 0;
            window.Capacitor.Plugins.App.addListener('backButton', ({ canGoBack }) => {
                const now = Date.now();
                
                // 1. Handle Sidebar (nav-folded class)
                // On mobile, the sidebar is visible if .layout DOES NOT have .nav-folded
                const layout = document.querySelector('.layout');
                if (window.innerWidth < 992 && layout && !layout.classList.contains('nav-folded')) {
                    layout.classList.add('nav-folded');
                    return;
                }
                
                // 2. Handle Bootstrap Modals
                if (typeof $ !== 'undefined' && $('.modal.show').length > 0) {
                    $('.modal.show').modal('hide');
                    return;
                }

                // 3. Navigation / Exit Logic
                const isDashboard = window.location.pathname.includes('/admin/dashboard') || window.location.pathname === '/admin';
                
                if (canGoBack && !isDashboard) {
                    window.history.back();
                } else {
                    // Double tap to exit logic for Dashboard
                    if (now - lastBackPress < 2000) {
                        window.Capacitor.Plugins.App.exitApp();
                    } else {
                        lastBackPress = now;
                        if (window.Capacitor.Plugins.Toast) {
                            window.Capacitor.Plugins.Toast.show({
                                text: 'Press back again to exit',
                                duration: 'short'
                            });
                        } else {
                            const toastElem = document.createElement('div');
                            toastElem.textContent = 'Press back again to exit';
                            toastElem.style.cssText = 'position:fixed; bottom:100px; left:50%; transform:translateX(-50%); background:rgba(0,0,0,0.8); color:white; padding:8px 16px; border-radius:20px; z-index:10000; font-size:14px;';
                            document.body.appendChild(toastElem);
                            setTimeout(() => toastElem.remove(), 2000);
                        }
                    }
                }
            });
        }

        if (window.Capacitor && window.Capacitor.Plugins && window.Capacitor.Plugins.SplashScreen) {
            window.Capacitor.Plugins.SplashScreen.hide().catch(() => {});
        }

        const prog = document.getElementById('ff-nav-progress');
        function startNavProgress() {
            if (!prog) return;
            prog.classList.add('active');
            prog.style.width = '72%';
        }
        document.addEventListener('click', function (e) {
            const a = e.target.closest('a[href]');
            if (!a) return;
            const href = a.getAttribute('href') || '';
            if (!href || href.startsWith('#') || href.startsWith('javascript') || a.target === '_blank' || a.hasAttribute('download')) return;
            startNavProgress();
        });
        document.addEventListener('submit', function () { startNavProgress(); });
        window.addEventListener('pageshow', function () {
            if (prog) { prog.classList.remove('active'); prog.style.width = '0%'; }
        });

        // Wrap any bare tables on mobile so wide tables scroll horizontally instead of cutting off the page
        document.querySelectorAll('.main-content table').forEach(function (tbl) {
            if (!tbl.closest('.table-responsive') && !tbl.closest('.site-table')) {
                const wrap = document.createElement('div');
                wrap.className = 'table-responsive';
                tbl.parentNode.insertBefore(wrap, tbl);
                wrap.appendChild(tbl);
            }
        });
    });
</script>


</body>
</html>






