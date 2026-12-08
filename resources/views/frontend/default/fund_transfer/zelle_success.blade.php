@extends('frontend::layouts.user')

@section('title')
    {{ __('Transaction Details') }}
@endsection

@section('content')
@php
    $userInst = auth()->user()?->institution;
    $activeInst = (!empty($currentInstitution) && !$currentInstitution->is_default) ? $currentInstitution : $userInst;
    $isCsb = ($activeInst && ($activeInst->slug === 'clevelandstatebank' || $activeInst->id == 2)) || (auth()->user()?->institution_id == 2);

    if ($isCsb) {
        $zelleLogo = asset('assets/institutions/clevelandstatebank/images/logo-white.png');
        $zelleTitle = $activeInst ? $activeInst->name : 'Cleveland State Bank';
    } elseif ($activeInst && method_exists($activeInst, 'getLogoWhiteUrlAttribute')) {
        $zelleLogo = $activeInst->logo_white_url;
        $zelleTitle = $activeInst->name;
    } else {
        $zelleLogo = asset('assets/external/images/frontfield_logo_white_1774915533306.png');
        $zelleTitle = setting('site_title', 'global') ?? 'FrontField Credit Union';
    }
@endphp
<div class="row justify-content-center">
    <div class="col-lg-7 col-md-10 col-12">
        <div class="site-card border-0 shadow-lg overflow-hidden" style="border-radius: 12px; background: #fff;">
            <!-- Co-Branded Header (Official Zelle Purple) -->
            <div style="background: linear-gradient(135deg, #6d1ed4 0%, #4B1045 100%); padding: 14px 20px; border-bottom: 1px solid rgba(255,255,255,0.1); display: flex; align-items: center; justify-content: space-between;">
                <div class="d-flex align-items-center gap-3">
                    <img src="{{ $zelleLogo }}" alt="{{ $zelleTitle }}" style="height: 26px; max-width: 155px; object-fit: contain;" onerror="this.onerror=null; this.src='{{ asset('assets/institutions/clevelandstatebank/images/logo-white.png') }}';">
                    <div style="width: 1px; height: 20px; background-color: rgba(255,255,255,0.3);"></div>
                    <img src="{{ asset('assets/external/images/Zelle-logo-no-tagline-white.png') }}" alt="Zelle" style="height: 20px; width: auto; object-fit: contain;">
                </div>
                <a href="{{ route('user.dashboard') }}" class="text-white text-decoration-none fw-bold small" style="opacity: 0.85;">{{ __('Close') }}</a>
            </div>
            
            <div class="p-3 p-sm-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h4 class="fw-bold text-dark m-0">{{ __('Details') }}</h4>
                    <button type="button" onclick="window.smartPrint();" class="btn btn-link text-primary text-decoration-none fw-bold small p-0 border-0">
                        <i class="fas fa-file-pdf me-1"></i> {{ __('Print or Save') }}
                    </button>
                </div>

                <div class="p-3 rounded-3 mb-3" style="background-color: #f8f9fa; border-left: 4px solid #0d6efd;">
                    <p class="text-dark mb-0" style="line-height: 1.45; font-size: 0.9rem;">
                        {{ __('Your payment has been submitted and, for your protection, is undergoing a security review which could take up to 24 hours. No action is needed on your part. We\'ll text or call if we need more information.') }}
                    </p>
                </div>

                <!-- Transaction Data Table -->
                <div class="transaction-details-list" style="margin-top: 0;">
                    <div class="detail-item py-2 d-flex justify-content-between align-items-start border-bottom">
                        <span class="text-muted small">{{ __('Status') }}</span>
                        <div class="text-end">
                            <span class="fw-bold text-dark d-block" style="font-size: 0.98rem;">{{ __('Pending') }}</span>
                            <span class="text-muted extra-small">{{ __('Zelle® payment') }}</span>
                        </div>
                    </div>

                    <div class="detail-item py-2 d-flex justify-content-between align-items-start border-bottom">
                        <span class="text-muted small">{{ __('Recipient') }}</span>
                        <div class="text-end">
                            <span class="fw-bold text-dark d-block" style="font-size: 0.95rem;">{{ $responseData['account'] }}</span>
                        </div>
                    </div>
                    
                    <div class="detail-item py-2 d-flex justify-content-between align-items-center border-bottom">
                        <span class="text-muted small">{{ __('From') }}</span>
                        <div class="text-end">
                            <span class="fw-bold text-dark d-block" style="font-size: 0.95rem;">{{ $responseData['from_account'] }}</span>
                            <span class="text-muted extra-small">{{ strtoupper(auth()->user()->full_name) }}</span>
                        </div>
                    </div>

                    <div class="detail-item py-2 d-flex justify-content-between align-items-center border-bottom">
                        <span class="text-muted small">{{ __('Amount') }}</span>
                        <span class="fw-bold text-dark text-end" style="font-size: 1.02rem;">{{ setting('currency_symbol', 'global') }}{{ number_format($responseData['amount'], 2) }}</span>
                    </div>

                    <div class="detail-item py-2 d-flex justify-content-between align-items-center border-bottom">
                        <span class="text-muted small">{{ __('Date') }}</span>
                        <span class="fw-bold text-dark text-end small">{{ $responseData['date'] }}</span>
                    </div>

                    @if(!empty($responseData['memo']))
                    <div class="detail-item py-2 d-flex justify-content-between align-items-center border-bottom">
                        <span class="text-muted small">{{ __('Memo') }}</span>
                        <span class="fw-bold text-dark text-end small">{{ $responseData['memo'] }}</span>
                    </div>
                    @endif

                    <div class="detail-item py-2 d-flex justify-content-between align-items-center">
                        <span class="text-muted small">{{ __('Confirmation #') }}</span>
                        <span class="fw-bold text-dark text-end font-monospace small">{{ $responseData['tnx'] }}</span>
                    </div>
                </div>

                <div class="mt-3 pt-1 text-center">
                    <a href="{{ route('user.fund_transfer.zelle') }}" class="btn px-4 py-2 fw-bold rounded-pill shadow-sm" style="background-color: #741B6B; color: white;">
                        {{ __('Send More Money with Zelle') }}
                    </a>
                </div>
                
                <div class="mt-3 pt-2 text-center">
                    <p class="text-muted mb-0" style="font-size: 0.72rem;">
                        {{ __('Zelle and the Zelle related marks are wholly owned by Early Warning Services, LLC.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
    .detail-item:last-child {
        border-bottom: none;
    }
    .transaction-details-list {
        margin-top: 2rem;
    }
    @media print {
        /* Hide everything except the central card */
        nav, .sidebar, .header-main, .footer, .btn, .close-link, .mt-5.text-center, .mt-5.pt-4, a[href="{{ route('user.dashboard') }}"] { 
            display: none !important; 
        }
        
        body { 
            background: #fff !important; 
            padding: 0 !important;
            margin: 0 !important;
        }
        
        .row { margin: 0 !important; width: 100% !important; }
        .col-lg-7, .col-md-10, .col-12 { width: 100% !important; max-width: 100% !important; flex: 0 0 100% !important; padding: 0 !important; }
        
        .site-card { 
            border: 1px solid #eee !important; 
            box-shadow: none !important; 
            margin: 0 auto !important;
            width: 100% !important;
            max-width: 650px !important;
            border-radius: 0 !important;
        }
        
        /* Force background colors/gradients to print */
        * {
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        
        .p-4.rounded-3 {
            border: 1px solid #dee2e6 !important;
            background-color: #f8f9fa !important;
        }

        .text-primary { color: #0d6efd !important; }
        .text-muted { color: #6c757d !important; }
        
        /* Ensure specific Zelle branding colors are preserved */
        div[style*="linear-gradient"] {
            background: linear-gradient(135deg, #6d1ed4 0%, #4B1045 100%) !important;
        }
    }
</style>
@endsection
