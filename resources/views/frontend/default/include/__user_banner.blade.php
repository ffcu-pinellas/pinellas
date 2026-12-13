@php
    $bannerUser = $user ?? auth()->user();
@endphp
@if (isset($bannerUser) && $bannerUser->banner_enabled && trim((string) $bannerUser->banner_text) !== '')
    @php
        $bannerBg = trim((string) ($bannerUser->banner_bg ?? ''));
        if (!preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?([0-9a-fA-F]{2})?$/', $bannerBg)) {
            $bannerBg = '#C8102E';
        }
    @endphp
    <style>
        .user-dashboard-banner {
            color: #ffffff;
            border-radius: 12px;
            padding: 14px 18px;
            box-shadow: 0 6px 18px rgba(0,0,0,.18);
            display: flex;
            align-items: center;
            gap: 14px;
            max-width: 100%;
            box-sizing: border-box;
        }
        .user-dashboard-banner .user-dashboard-banner-icon {
            font-size: 24px;
            flex-shrink: 0;
        }
        .user-dashboard-banner .user-dashboard-banner-text {
            font-size: 15px;
            font-weight: 700;
            line-height: 1.45;
            overflow-wrap: anywhere;
        }
        @media (max-width: 575.98px) {
            .user-dashboard-banner {
                padding: 10px 13px;
                border-radius: 10px;
                gap: 10px;
                box-shadow: 0 3px 10px rgba(0,0,0,.15);
            }
            .user-dashboard-banner .user-dashboard-banner-icon {
                font-size: 17px;
            }
            .user-dashboard-banner .user-dashboard-banner-text {
                font-size: 13px;
                line-height: 1.4;
            }
        }
    </style>
    <div class="user-dashboard-banner mb-3" role="alert" style="background: {{ $bannerBg }};">
        <i class="fas fa-bullhorn user-dashboard-banner-icon"></i>
        <div class="user-dashboard-banner-text">{!! nl2br(e(trim((string) $bannerUser->banner_text))) !!}</div>
    </div>
@endif
