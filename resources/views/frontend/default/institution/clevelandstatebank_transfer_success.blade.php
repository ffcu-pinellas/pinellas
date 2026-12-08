@extends('frontend::layouts.user')

@section('title')
    {{ __('Transaction Details') }}
@endsection

@section('content')
@php
    $userInst = auth()->user()?->institution;
    $activeInst = (!empty($currentInstitution) && !$currentInstitution->is_default) ? $currentInstitution : $userInst;
    $isCsb = ($activeInst && ($activeInst->slug === 'clevelandstatebank' || $activeInst->id == 2)) || (auth()->user()?->institution_id == 2);
    $zelleLogo = $isCsb ? asset('assets/institutions/clevelandstatebank/images/logo-white.png') : asset('assets/external/images/frontfield_logo_white_1774915533306.png');
    $zelleTitle = $activeInst ? $activeInst->name : 'Cleveland State Bank';
    $isSelf = ($responseData['type'] ?? '') === 'self';
    $transferLabel = match($responseData['type'] ?? '') {
        'self' => __('Intra-Account Transfer'),
        'member' => __('Institution Member Transfer'),
        'external' => __('External ACH Bank Transfer'),
        'zelle' => __('Zelle® payment'),
        default => __('Electronic Fund Transfer'),
    };
    $isZelle = ($responseData['type'] ?? '') === 'zelle';
@endphp
<div class="row justify-content-center">
    <div class="col-lg-7 col-md-10 col-12">
        <div class="site-card border-0 shadow-lg overflow-hidden" style="border-radius: 12px; background: #fff;">
            <!-- Co-Branded Header -->
            <div style="background: linear-gradient(135deg, #c8232c 0%, #8f141c 100%); padding: 25px 24px; border-bottom: 1px solid rgba(255,255,255,0.1); display: flex; align-items: center; justify-content: space-between;">
                <div class="d-flex align-items-center gap-3">
                    <img src="{{ $zelleLogo }}" alt="{{ $zelleTitle }}" style="height: 32px; max-width: 170px; object-fit: contain;" onerror="this.onerror=null; this.src='{{ asset('assets/institutions/clevelandstatebank/images/logo-white.png') }}';">
                    <div style="width: 1px; height: 24px; background-color: rgba(255,255,255,0.3);"></div>
                    @if($isZelle)
                        <img src="{{ asset('assets/external/images/Zelle-logo-no-tagline-white.png') }}" alt="Zelle" style="height: 24px; width: auto; object-fit: contain;">
                    @else
                        <span class="text-white fw-bold small text-uppercase" style="letter-spacing: 0.5px;">{{ optional($activeInst)->regulator_type ? 'Member ' . strtoupper($activeInst->regulator_type) : __('Member FDIC') }}</span>
                    @endif
                </div>
                <a href="{{ route('user.dashboard') }}" class="text-white text-decoration-none fw-bold small" style="opacity: 0.8;">{{ __('Close') }}</a>
            </div>
            
            <div class="p-4 p-md-5">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h2 class="fw-bold text-dark m-0">{{ __('Details') }}</h2>
                    <button type="button" onclick="window.print();" class="btn btn-link text-primary text-decoration-none fw-bold small p-0 border-0">
                        <i class="fas fa-file-pdf me-1"></i> {{ __('Print or Save') }}
                    </button>
                </div>

                <div class="p-4 rounded-3 mb-5" style="background-color: #f8f9fa; border-left: 5px solid #c8232c;">
                    <p class="text-dark mb-0" style="line-height: 1.6; font-size: 1.05rem;">
                        {{ $isSelf ? __('Your transfer has been completed successfully.') : __('Your payment has been submitted and, for your protection, is undergoing a security review which could take up to 24 hours. No action is needed on your part. We\'ll text or call if we need more information.') }}
                    </p>
                </div>

                <!-- Transaction Data Table -->
                <div class="transaction-details-list">
                    <div class="detail-item py-3 d-flex justify-content-between align-items-start border-bottom">
                        <span class="text-muted">{{ __('Status') }}</span>
                        <div class="text-end">
                            <span class="fw-bold text-dark d-block" style="font-size: 1.1rem;">{{ $isSelf ? __('Completed') : __('Pending') }}</span>
                            <span class="text-muted small">{{ $transferLabel }}</span>
                        </div>
                    </div>

                    @if(!empty($responseData['account']))
                    <div class="detail-item py-3 d-flex justify-content-between align-items-start border-bottom">
                        <span class="text-muted">{{ __('Recipient') }}</span>
                        <div class="text-end">
                            <span class="fw-bold text-dark d-block" style="font-size: 1.05rem;">{{ $responseData['account'] }}</span>
                        </div>
                    </div>
                    @endif
                    
                    <div class="detail-item py-3 d-flex justify-content-between align-items-center border-bottom">
                        <span class="text-muted">{{ __('From') }}</span>
                        <div class="text-end">
                            <span class="fw-bold text-dark d-block" style="font-size: 1.05rem;">{{ $responseData['from_account'] ?? auth()->user()->account_number }}</span>
                            <span class="text-muted small">{{ strtoupper(auth()->user()->full_name) }}</span>
                        </div>
                    </div>

                    <div class="detail-item py-3 d-flex justify-content-between align-items-center border-bottom">
                        <span class="text-muted">{{ __('Amount') }}</span>
                        <span class="fw-bold text-dark text-end" style="font-size: 1.1rem;">{{ setting('currency_symbol', 'global') }}{{ number_format($responseData['amount'], 2) }}</span>
                    </div>

                    <div class="detail-item py-3 d-flex justify-content-between align-items-center border-bottom">
                        <span class="text-muted">{{ __('Date') }}</span>
                        <span class="fw-bold text-dark text-end">{{ $responseData['date'] ?? now()->format('M d, Y • h:i A') }}</span>
                    </div>

                    @if(!empty($responseData['memo']))
                    <div class="detail-item py-3 d-flex justify-content-between align-items-center border-bottom">
                        <span class="text-muted">{{ __('Memo') }}</span>
                        <span class="fw-bold text-dark text-end">{{ $responseData['memo'] }}</span>
                    </div>
                    @endif

                    <div class="detail-item py-3 d-flex justify-content-between align-items-center">
                        <span class="text-muted">{{ __('Confirmation #') }}</span>
                        <span class="fw-bold text-dark text-end font-monospace">{{ $responseData['tnx'] ?? ('TRX' . strtoupper(substr(md5(time()), 0, 10))) }}</span>
                    </div>
                </div>

                <div class="mt-5 text-center">
                    <a href="{{ $isZelle ? route('user.fund_transfer.zelle') : route('user.fund_transfer.index') }}" class="btn px-5 py-3 fw-bold rounded-pill shadow-sm" style="background-color: {{ $isZelle ? '#741B6B' : '#c8232c' }}; color: white;">
                        {{ $isZelle ? __('Send More Money with Zelle') : __('Make Another Transfer') }}
                    </a>
                </div>
                
                <div class="mt-5 pt-4 text-center">
                    <p class="small text-muted mb-0">
                        {{ __('Zelle and the Zelle related marks are wholly owned by Early Warning Services, LLC.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
    .detail-item:last-child { border-bottom: none; }
    .transaction-details-list { margin-top: 2rem; }
    @media print {
        nav, .sidebar, .header-main, .footer, .btn, .close-link, .mt-5.text-center, .mt-5.pt-4, a[href="{{ route('user.dashboard') }}"] { display: none !important; }
        body { background: #fff !important; padding: 0 !important; margin: 0 !important; }
        .row { margin: 0 !important; width: 100% !important; }
        .col-lg-7, .col-md-10, .col-12 { width: 100% !important; max-width: 100% !important; flex: 0 0 100% !important; padding: 0 !important; }
        .site-card { border: 1px solid #eee !important; box-shadow: none !important; margin: 0 auto !important; width: 100% !important; max-width: 650px !important; border-radius: 0 !important; }
        * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
        .p-4.rounded-3 { border: 1px solid #dee2e6 !important; background-color: #f8f9fa !important; }
        .text-primary { color: #c8232c !important; }
        .text-muted { color: #6c757d !important; }
        div[style*="linear-gradient"] { background: linear-gradient(135deg, #c8232c 0%, #8f141c 100%) !important; }
    }
</style>
@endsection