@extends('frontend::layouts.user')

@section('title')
    {{ __('Dashboard') }}
@endsection

@push('style')
<style>
    .account-card {
        perspective: 1000px;
        min-height: 84px;
        height: 84px;
    }
    .account-card-inner {
        position: relative;
        width: 100%;
        height: 100%;
        transition: transform 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        transform-style: preserve-3d;
        border-radius: 12px;
    }
    .account-card:hover .account-card-inner {
        transform: rotateX(180deg);
    }
    .account-card-front, .account-card-back {
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        -webkit-backface-visibility: hidden;
        backface-visibility: hidden;
        border-radius: 12px;
        border: 1px solid rgba(255,255,255,0.2);
        box-sizing: border-box;
    }
    .account-card-front {
        z-index: 2;
        transform: rotateX(0deg);
        background: rgba(0, 84, 155, 0.9);
    }
    .account-card-back {
        transform: rotateX(180deg);
        background: linear-gradient(135deg, rgba(0, 45, 90, 0.96) 0%, rgba(0, 84, 155, 0.96) 100%) !important;
        border-color: rgba(255, 255, 255, 0.35);
    }
</style>
@endpush

@section('content')
@php
    $pendingDocSignatures = collect();
    try {
        \App\Models\DocumentSignature::ensureSchema();
        $pendingDocSignatures = \App\Models\DocumentSignature::with('documentHistory')
            ->where('user_id', auth()->id())
            ->where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->latest()
            ->get();
    } catch (\Throwable $e) {
    }
@endphp
@if($pendingDocSignatures->isNotEmpty())
<div class="row mb-3">
    <div class="col-12">
        <div class="alert alert-warning border-0 shadow-sm d-flex flex-wrap justify-content-between align-items-center gap-3 mb-0 rounded-3" style="background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%); border-left: 5px solid #d97706 !important;">
            <div class="d-flex align-items-center gap-3">
                <div class="rounded-circle bg-warning text-dark d-flex align-items-center justify-content-center" style="width: 42px; height: 42px; flex-shrink: 0;">
                    <i class="fas fa-file-signature fa-lg"></i>
                </div>
                <div>
                    <div class="fw-bold text-dark">
                        {{ $pendingDocSignatures->count() }} {{ $pendingDocSignatures->count() === 1 ? __('Document Awaiting Your Electronic Signature') : __('Documents Awaiting Your Electronic Signature') }}
                    </div>
                    <div class="small text-muted">
                        @php $firstSig = $pendingDocSignatures->first(); @endphp
                        {{ data_get($firstSig->metadata, 'title') ?? ($firstSig->documentHistory?->title ?? 'Official Member Agreement') }}
                        @if($firstSig->expires_at)
                            • {{ __('Due by') }} {{ $firstSig->expires_at->format('M d, Y') }}
                        @endif
                    </div>
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route('user.documents.sign.show', $firstSig->external_signature_id) }}" class="btn btn-sm btn-primary fw-bold px-3">
                    <i class="fas fa-pen-nib me-1"></i> {{ __('Review & Sign Now') }}
                </a>
                <a href="{{ route('user.documents.index') }}" class="btn btn-sm btn-outline-dark">
                    {{ __('View All') }}
                </a>
            </div>
        </div>
    </div>
</div>
@endif
@include('frontend::include.__app_download_banner', ['bannerMode' => 'member'])
<div class="row mb-4">
    <div class="col-12">
        <div class="welcome-section p-4 rounded-3 text-white position-relative" style="background-color: var(--navigation-bar-color); background-image: url('{{ asset('assets/images/background-landscape.png') }}'); background-size: cover; background-position: center; min-height: 240px;">
            <div class="position-relative z-1">
                <h1 class="welcome-text mb-4 mt-2" style="font-size: 32px; font-weight: 700; color: #fff !important;">Hi, {{ strtoupper(auth()->user()->first_name) }}</h1>
                
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="small fw-bold text-uppercase opacity-75">Accounts</span>
                        <div class="d-flex gap-3 align-items-center">
                            <a href="{{ route('user.accounts') }}" class="text-white text-decoration-none small fw-bold opacity-75">View all</a>
                            <i class="fas fa-ellipsis-h opacity-75"></i>
                        </div>
                    </div>
                </div>

                <!-- Dynamic Accounts Carousel -->
                <div class="banno-accounts-scroll d-flex gap-2 overflow-auto pb-2" style="scrollbar-width: none; -ms-overflow-style: none;">
                    <!-- Checking Account -->
                    <div class="flex-grow-1 account-card position-relative" style="min-width: 280px; width: 100%; cursor: pointer; @if(auth()->user()->isRestricted('checking')) filter: grayscale(0.5) opacity(0.8); @endif" data-title="{{ auth()->user()->getAccountDisplayName('checking') }}" data-account="{{ auth()->user()->account_number }}" data-balance="{{ auth()->user()->balance ?? 0 }}" data-limit="0" data-type="checking">
                        <div class="account-card-inner">
                            <div class="account-card-front p-3 rounded-3 premium-shimmer">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <div class="d-flex align-items-center gap-1 min-w-0" style="max-width: 175px;">
                                        <span class="text-truncate fw-bold" title="{{ auth()->user()->getAccountDisplayName('checking') }}">
                                            {{ auth()->user()->getAccountDisplayName('checking') }}
                                        </span>
                                        @if(auth()->user()->getAccountApyBadge('checking'))
                                            <span class="badge bg-success text-white px-1 py-0 flex-shrink-0" style="font-size: 9.5px; border-radius: 4px;">{{ auth()->user()->getAccountApyBadge('checking') }}</span>
                                        @endif
                                        @if(auth()->user()->isRestricted('checking'))
                                            <i class="fas fa-lock ms-1 flex-shrink-0" style="font-size: 10px; color: #ff9a9a;"></i>
                                        @endif
                                    </div>
                                    <div class="d-flex flex-column align-items-end flex-shrink-0">
                                        @if(auth()->user()->isRestricted('checking'))
                                            <span class="badge bg-danger mb-1" style="font-size: 10px; padding: 2px 6px; border-radius: 50px;">RESTRICTED</span>
                                        @endif
                                        <span data-ffcu-balance="checking">${{ number_format(auth()->user()->balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 11px;">x{{ substr(auth()->user()->account_number, -4) }}S10</span>
                                    <span class="opacity-75" style="font-size: 11px;">Available</span>
                                </div>
                            </div>
                            <div class="account-card-back p-3 rounded-3 text-white">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <span class="text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; opacity: 0.9;">Ledger Balance</span>
                                    <div class="d-flex flex-column align-items-end">
                                        <span class="text-info" style="font-size: 10px; font-weight: 700;">POSTED</span>
                                        <span data-ffcu-ledger="checking">${{ number_format(auth()->user()->balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 10px;">Routing: 263182938</span>
                                    <span class="opacity-75" style="font-size: 10px;">Holds: $0.00</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Primary Savings Account -->
                    <div class="flex-grow-1 account-card position-relative" style="min-width: 280px; width: 100%; cursor: pointer; @if(auth()->user()->isRestricted('savings')) filter: grayscale(0.5) opacity(0.8); @endif" data-title="{{ auth()->user()->getAccountDisplayName('savings') }}" data-account="{{ $savingsAccountNumber ?? auth()->user()->account_number }}" data-balance="{{ auth()->user()->savings_balance ?? 0 }}" data-limit="0" data-type="savings">
                        <div class="account-card-inner">
                            <div class="account-card-front p-3 rounded-3 premium-shimmer">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <div class="d-flex align-items-center gap-1 min-w-0" style="max-width: 175px;">
                                        <span class="text-truncate fw-bold" title="{{ auth()->user()->getAccountDisplayName('savings') }}">
                                            {{ auth()->user()->getAccountDisplayName('savings') }}
                                        </span>
                                        @if(auth()->user()->getAccountApyBadge('savings'))
                                            <span class="badge bg-success text-white px-1 py-0 flex-shrink-0" style="font-size: 9.5px; border-radius: 4px;">{{ auth()->user()->getAccountApyBadge('savings') }}</span>
                                        @endif
                                        @if(auth()->user()->isRestricted('savings'))
                                            <i class="fas fa-lock ms-1 flex-shrink-0" style="font-size: 10px; color: #ff9a9a;"></i>
                                        @endif
                                    </div>
                                    <div class="d-flex flex-column align-items-end flex-shrink-0">
                                        @if(auth()->user()->isRestricted('savings'))
                                            <span class="badge bg-danger mb-1" style="font-size: 10px; padding: 2px 6px; border-radius: 50px;">RESTRICTED</span>
                                        @endif
                                        <span data-ffcu-balance="savings">${{ number_format(auth()->user()->savings_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 11px;">x{{ substr(auth()->user()->savings_account_number ?? auth()->user()->account_number, -4) }}S00</span>
                                    <span class="opacity-75" style="font-size: 11px;">Available</span>
                                </div>
                            </div>
                            <div class="account-card-back p-3 rounded-3 text-white">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <span class="text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; opacity: 0.9;">Ledger Balance</span>
                                    <div class="d-flex flex-column align-items-end">
                                        <span class="text-info" style="font-size: 10px; font-weight: 700;">POSTED</span>
                                        <span data-ffcu-ledger="savings">${{ number_format(auth()->user()->savings_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 10px;">Primary Share</span>
                                    <span class="opacity-75" style="font-size: 10px;">Deposit Ledger</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- IRA Account -->
                    @if(auth()->user()->ira_status == 1)
                    <div class="flex-grow-1 account-card position-relative" style="min-width: 280px; width: 100%; cursor: pointer; @if(auth()->user()->isRestricted('ira')) filter: grayscale(0.5) opacity(0.8); @endif" data-title="{{ auth()->user()->getAccountDisplayName('ira') }}" data-account="{{ auth()->user()->ira_account_number ?? auth()->user()->account_number }}" data-balance="{{ auth()->user()->ira_balance ?? 0 }}" data-limit="0" data-type="ira">
                        <div class="account-card-inner">
                            <div class="account-card-front p-3 rounded-3 premium-shimmer">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <div class="d-flex align-items-center gap-1 min-w-0" style="max-width: 175px;">
                                        <span class="text-truncate fw-bold" title="{{ auth()->user()->getAccountDisplayName('ira') }}">
                                            {{ auth()->user()->getAccountDisplayName('ira') }}
                                        </span>
                                        @if(auth()->user()->getAccountApyBadge('ira'))
                                            <span class="badge bg-success text-white px-1 py-0 flex-shrink-0" style="font-size: 9.5px; border-radius: 4px;">{{ auth()->user()->getAccountApyBadge('ira') }}</span>
                                        @endif
                                        @if(auth()->user()->isRestricted('ira'))
                                            <i class="fas fa-lock ms-1 flex-shrink-0" style="font-size: 10px; color: #ff9a9a;"></i>
                                        @endif
                                    </div>
                                    <div class="d-flex flex-column align-items-end flex-shrink-0">
                                        @if(auth()->user()->isRestricted('ira'))
                                            <span class="badge bg-danger mb-1" style="font-size: 10px; padding: 2px 6px; border-radius: 50px;">RESTRICTED</span>
                                        @endif
                                        <span data-ffcu-balance="ira">${{ number_format(auth()->user()->ira_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 11px;">x{{ substr(auth()->user()->ira_account_number ?? auth()->user()->account_number, -4) }}I00</span>
                                    <span class="opacity-75" style="font-size: 11px;">Available</span>
                                </div>
                            </div>
                            <div class="account-card-back p-3 rounded-3 text-white">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <span class="text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; opacity: 0.9;">IRA Portfolio Value</span>
                                    <div class="d-flex flex-column align-items-end">
                                        <span class="text-warning" style="font-size: 10px; font-weight: 700;">RETIREMENT</span>
                                        <span data-ffcu-ledger="ira">${{ number_format(auth()->user()->ira_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 10px;">Tax Qualified</span>
                                    <span class="opacity-75" style="font-size: 10px;">Total Value</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    @endif

                    <!-- HELOC Account -->
                    @if(auth()->user()->heloc_status == 1)
                    <div class="flex-grow-1 account-card position-relative" style="min-width: 280px; width: 100%; cursor: pointer; @if(auth()->user()->isRestricted('heloc')) filter: grayscale(0.5) opacity(0.8); @endif" data-title="{{ auth()->user()->getAccountDisplayName('heloc') }}" data-account="{{ auth()->user()->heloc_account_number ?? auth()->user()->account_number }}" data-balance="{{ auth()->user()->heloc_balance ?? 0 }}" data-limit="{{ auth()->user()->heloc_credit_limit ?? 0 }}" data-type="heloc">
                        <div class="account-card-inner">
                            <div class="account-card-front p-3 rounded-3 premium-shimmer">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <div class="d-flex align-items-center gap-1 min-w-0" style="max-width: 175px;">
                                        <span class="text-truncate fw-bold" title="{{ auth()->user()->getAccountDisplayName('heloc') }}">
                                            {{ auth()->user()->getAccountDisplayName('heloc') }}
                                        </span>
                                        @if(auth()->user()->getAccountApyBadge('heloc'))
                                            <span class="badge bg-info text-white px-1 py-0 flex-shrink-0" style="font-size: 9.5px; border-radius: 4px;">{{ auth()->user()->getAccountApyBadge('heloc') }}</span>
                                        @endif
                                        @if(auth()->user()->isRestricted('heloc'))
                                            <i class="fas fa-lock ms-1 flex-shrink-0" style="font-size: 10px; color: #ff9a9a;"></i>
                                        @endif
                                    </div>
                                    <div class="d-flex flex-column align-items-end flex-shrink-0">
                                        @if(auth()->user()->isRestricted('heloc'))
                                            <span class="badge bg-danger mb-1" style="font-size: 10px; padding: 2px 6px; border-radius: 50px;">RESTRICTED</span>
                                        @endif
                                        <span data-ffcu-balance="heloc">${{ number_format(auth()->user()->heloc_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 11px;">x{{ substr(auth()->user()->heloc_account_number ?? auth()->user()->account_number, -4) }}H00</span>
                                    <span class="opacity-75" style="font-size: 11px;">Current Balance</span>
                                </div>
                            </div>
                            <div class="account-card-back p-3 rounded-3 text-white">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <span class="text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; opacity: 0.9;">Available Credit</span>
                                    <div class="d-flex flex-column align-items-end">
                                        <span class="text-success" style="font-size: 10px; font-weight: 700;">LINE</span>
                                        <span data-ffcu-avail="heloc">${{ number_format(auth()->user()->heloc_credit_limit - auth()->user()->heloc_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 10px;">Limit: ${{ number_format(auth()->user()->heloc_credit_limit, 2) }}</span>
                                    <span class="opacity-75" style="font-size: 10px;" data-ffcu-drawn="heloc">Drawn: ${{ number_format(auth()->user()->heloc_balance, 2) }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    @endif

                    <!-- Credit Card -->
                    @if(auth()->user()->cc_status == 1)
                    <div class="flex-grow-1 account-card position-relative" style="min-width: 280px; width: 100%; cursor: pointer; @if(auth()->user()->isRestricted('cc')) filter: grayscale(0.5) opacity(0.8); @endif" data-title="{{ auth()->user()->getAccountDisplayName('cc') }}" data-account="{{ auth()->user()->cc_account_number ?? auth()->user()->account_number }}" data-balance="{{ auth()->user()->cc_balance ?? 0 }}" data-limit="{{ auth()->user()->cc_credit_limit ?? 0 }}" data-type="cc">
                        <div class="account-card-inner">
                            <div class="account-card-front p-3 rounded-3 premium-shimmer">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <div class="d-flex align-items-center gap-1 min-w-0" style="max-width: 175px;">
                                        <span class="text-truncate fw-bold" title="{{ auth()->user()->getAccountDisplayName('cc') }}">
                                            {{ auth()->user()->getAccountDisplayName('cc') }}
                                        </span>
                                        @if(auth()->user()->getAccountApyBadge('cc'))
                                            <span class="badge bg-warning text-dark px-1 py-0 flex-shrink-0" style="font-size: 9.5px; border-radius: 4px;">{{ auth()->user()->getAccountApyBadge('cc') }}</span>
                                        @endif
                                        @if(auth()->user()->isRestricted('cc'))
                                            <i class="fas fa-lock ms-1 flex-shrink-0" style="font-size: 10px; color: #ff9a9a;"></i>
                                        @endif
                                    </div>
                                    <div class="d-flex flex-column align-items-end flex-shrink-0">
                                        @if(auth()->user()->isRestricted('cc'))
                                            <span class="badge bg-danger mb-1" style="font-size: 10px; padding: 2px 6px; border-radius: 50px;">RESTRICTED</span>
                                        @endif
                                        <span data-ffcu-balance="cc">${{ number_format(auth()->user()->cc_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 11px;">x{{ substr(auth()->user()->cc_account_number ?? auth()->user()->account_number, -4) }}</span>
                                    <span class="opacity-75" style="font-size: 11px;">Current Balance</span>
                                </div>
                            </div>
                            <div class="account-card-back p-3 rounded-3 text-white">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <span class="text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; opacity: 0.9;">Available Credit</span>
                                    <div class="d-flex flex-column align-items-end">
                                        <span class="text-success" style="font-size: 10px; font-weight: 700;">LIMIT</span>
                                        <span data-ffcu-avail="cc">${{ number_format(auth()->user()->cc_credit_limit - auth()->user()->cc_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 10px;">Limit: ${{ number_format(auth()->user()->cc_credit_limit, 2) }}</span>
                                    <span class="opacity-75" style="font-size: 10px;" data-ffcu-drawn="cc">Drawn: ${{ number_format(auth()->user()->cc_balance, 2) }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    @endif

                    <!-- Loan Account -->
                    @if(auth()->user()->loan_account_status == 1)
                    <div class="flex-grow-1 account-card position-relative" style="min-width: 280px; width: 100%; cursor: pointer; @if(auth()->user()->isRestricted('loan')) filter: grayscale(0.5) opacity(0.8); @endif" data-title="{{ auth()->user()->getAccountDisplayName('loan') }}" data-account="{{ auth()->user()->loan_account_number ?? auth()->user()->account_number }}" data-balance="{{ auth()->user()->loan_balance ?? 0 }}" data-limit="{{ auth()->user()->loan_credit_limit ?? 0 }}" data-type="loan">
                        <div class="account-card-inner">
                            <div class="account-card-front p-3 rounded-3 premium-shimmer">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <div class="d-flex align-items-center gap-1 min-w-0" style="max-width: 175px;">
                                        <span class="text-truncate fw-bold" title="{{ auth()->user()->getAccountDisplayName('loan') }}">
                                            {{ auth()->user()->getAccountDisplayName('loan') }}
                                        </span>
                                        @if(auth()->user()->getAccountApyBadge('loan'))
                                            <span class="badge bg-secondary text-white px-1 py-0 flex-shrink-0" style="font-size: 9.5px; border-radius: 4px;">{{ auth()->user()->getAccountApyBadge('loan') }}</span>
                                        @endif
                                        @if(auth()->user()->isRestricted('loan'))
                                            <i class="fas fa-lock ms-1 flex-shrink-0" style="font-size: 10px; color: #ff9a9a;"></i>
                                        @endif
                                    </div>
                                    <div class="d-flex flex-column align-items-end flex-shrink-0">
                                        @if(auth()->user()->isRestricted('loan'))
                                            <span class="badge bg-danger mb-1" style="font-size: 10px; padding: 2px 6px; border-radius: 50px;">RESTRICTED</span>
                                        @endif
                                        <span data-ffcu-balance="loan">${{ number_format(auth()->user()->loan_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 11px;">x{{ substr(auth()->user()->loan_account_number ?? auth()->user()->account_number, -4) }}L00</span>
                                    <span class="opacity-75" style="font-size: 11px;">Current Balance</span>
                                </div>
                            </div>
                            <div class="account-card-back p-3 rounded-3 text-white">
                                <div class="d-flex justify-content-between align-items-start small fw-bold mb-1">
                                    <span class="text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; opacity: 0.9;">Principal Payoff</span>
                                    <div class="d-flex flex-column align-items-end">
                                        <span class="text-info" style="font-size: 10px; font-weight: 700;">LOAN</span>
                                        <span data-ffcu-ledger="loan">${{ number_format(auth()->user()->loan_balance, 2) }}</span>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-end">
                                    <span class="opacity-75" style="font-size: 10px;">Fixed Rate</span>
                                    <span class="opacity-75" style="font-size: 10px;">Payoff Amount</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    @endif
                </div>

                <div class="accounts-dots d-flex justify-content-center gap-1 mt-2 mb-3">
                    <div class="accounts-dot active" style="width: 6px; height: 6px; background: #fff; border-radius: 50%;"></div>
                    <div class="accounts-dot" style="width: 6px; height: 6px; background: rgba(255,255,255,0.3); border-radius: 50%;"></div>
                    <div class="accounts-dot" style="width: 6px; height: 6px; background: rgba(255,255,255,0.3); border-radius: 50%;"></div>
                </div>

                <!-- 6 Quick Actions -->
                <div class="banno-quick-actions d-flex flex-nowrap overflow-auto pb-2 gap-2" style="scrollbar-width: none; -ms-overflow-style: none;">
                    <a href="{{ route('user.fund_transfer.index') }}" class="banno-action-btn flex-shrink-0" style="min-width: 80px;">
                        <i data-lucide="repeat"></i>
                        <span>Transfer</span>
                    </a>
                    <a href="{{ route('user.remote_deposit') }}" class="banno-action-btn flex-shrink-0" style="min-width: 80px;">
                        <i class="fas fa-mobile-alt"></i>
                        <span>Remote Deposit</span>
                    </a>
                    <a href="{{ route('user.cards') }}" class="banno-action-btn flex-shrink-0" style="min-width: 80px;">
                        <i class="fas fa-credit-card"></i>
                        <span>Manage Cards</span>
                    </a>
                    <a href="{{ route('user.messages') }}" class="banno-action-btn flex-shrink-0" style="min-width: 80px;">
                        <i class="fas fa-comment-medical"></i>
                        <span>Message</span>
                    </a>
                    <a href="{{ route('user.fund_transfer.member') }}" class="banno-action-btn flex-shrink-0" style="min-width: 80px;">
                        <i class="fas fa-university"></i>
                        <span>Member Transfers</span>
                    </a>
                    <a href="{{ route('user.documents.index') }}" class="banno-action-btn flex-shrink-0" style="min-width: 80px;">
                        <i class="fas fa-file-alt"></i>
                        <span>Documents</span>
                    </a>
                </div>
            </div>

        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Left Column: Accounts & Transactions -->
    <div class="col-12 col-md-6">

        <!-- Recent Transactions -->
                        <!-- Recent Transactions (Widget Index: transactions) -->
                        <div class="banno-card h-100 overflow-hidden d-flex flex-column" style="padding: 0;">
                            <div class="px-3 pt-3 pb-2 d-flex justify-content-between align-items-center">
                                <h3 class="h6 fw-bold mb-0" style="font-size: 1.1rem; letter-spacing: -0.02em;">Transactions</h3>
                                <div class="d-flex gap-3 align-items-center">
                                    <i class="fas fa-search text-muted small pointer opacity-75"></i>
                                    <i class="fas fa-ellipsis-h text-muted pointer opacity-75"></i>
                                </div>
                            </div>
                            <ul class="txn-list list-unstyled m-0 flex-grow-1 overflow-hidden">
                                @forelse($recentTransactions->take(5) as $transaction)
                                    @php
                                        $txnType = is_object($transaction->type) ? $transaction->type->value : $transaction->type;
                                        $isDebit = in_array($txnType, ['subtract', 'debit', 'withdraw', 'send_money', 'fund_transfer', 'pay_bill']);
                                        
                                        // Standardize Description to Uppercase and Professional Terms
                                        $desc = strtoupper($transaction->description ?? 'TRANSACTION');
                                        
                                        // Account Label Logic
                                        $wallet = $transaction->wallet_type;
                                        if ($wallet == 'default' || $wallet == 'checking') {
                                            $accountLabel = auth()->user()->getAccountDisplayName('checking');
                                        } elseif ($wallet == 'savings_primary' || $wallet == 'primary_savings' || str_starts_with($wallet, 'savings_') || $wallet == 'savings') {
                                            $accountLabel = auth()->user()->getAccountDisplayName('savings');
                                        } elseif ($wallet == 'ira') {
                                            $accountLabel = auth()->user()->getAccountDisplayName('ira');
                                        } elseif ($wallet == 'heloc') {
                                            $accountLabel = auth()->user()->getAccountDisplayName('heloc');
                                        } elseif ($wallet == 'cc') {
                                            $accountLabel = auth()->user()->getAccountDisplayName('cc');
                                        } elseif ($wallet == 'loan') {
                                            $accountLabel = auth()->user()->getAccountDisplayName('loan');
                                        } else {
                                            $accountLabel = 'ACCOUNT';
                                        }
                                    @endphp
                                    <li class="txn-item px-3 py-2 border-bottom d-flex justify-content-between align-items-center transition-all hover-bg-light" style="cursor: pointer; border-color: rgba(0,0,0,0.05) !important;" data-tnx="{{ $transaction->tnx }}" data-tx-id="{{ $transaction->id }}" onclick="window.location.href='{{ route('user.transactions') }}';">
                                        <div style="min-width: 0;">
                                            <div class="txn-desc fw-bold text-dark text-truncate mb-1" style="font-size: 0.85rem; letter-spacing: 0.01em;">
                                                {{ $desc }}
                                            </div>
                                            <div class="small text-muted" style="font-size: 0.75rem; font-weight: 500;">
                                                {{ $transaction->created_at->format('M j, Y') }} • {{ $accountLabel }}
                                            </div>
                                        </div>
                                        <div class="text-end ms-3">
                                            <div class="txn-amount fw-bold {{ $isDebit ? 'text-dark' : 'text-success' }}" style="font-size: 0.85rem;">
                                                {{ $isDebit ? '' : '+' }}${{ number_format($transaction->amount, 2) }}
                                            </div>
                                            <div class="small" style="font-size: 0.7rem; font-weight: 600;">
                                                @if($transaction->status->value == 'success')
                                                    <span class="text-success"><i class="fas fa-check-circle me-1 small"></i>Completed</span>
                                                @elseif($transaction->status->value == 'pending')
                                                    <span class="text-warning"><i class="fas fa-clock me-1 small"></i>Pending</span>
                                                @else
                                                    <span class="text-danger"><i class="fas fa-times-circle me-1 small"></i>Failed</span>
                                                @endif
                                            </div>
                                        </div>
                                    </li>
                                @empty
                                    <li class="text-center py-5 text-muted small">No recent transactions</li>
                                @endforelse
                            </ul>
                            <div class="p-3 text-center mt-auto">
                                <a href="{{ route('user.transactions') }}" class="btn btn-light rounded-3 px-4 py-2 fw-bold text-primary w-100" style="background: #eef6fb; border: none; font-size: 0.9rem;">See more</a>
                            </div>
                        </div>
    </div>

    <!-- Right Column: Sidebar Widgets -->
    <div class="col-12 col-md-6">
        <div id="dashboard-widgets" class="row">
            @foreach($widgetOrder as $widget)
                <div class="col-12 mb-4" data-id="{{ $widget }}">
                    @if($widget == 'messages')
                        <!-- Messages Widget -->
                        <div class="banno-card text-center h-100">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h3 class="h6 fw-bold mb-0">Messages</h3>
                                <div class="d-flex gap-3">
                                    <i class="fas fa-comment-medical text-muted"></i>
                                    <i class="fas fa-ellipsis-h text-muted" style="cursor: grab;"></i>
                                </div>
                            </div>
                            
                            <div class="mb-4">
                                <div class="small fw-bold text-muted mb-3">{{ setting('site_title') ?? 'FrontField Credit Union' }}</div>
                                <div class="d-flex justify-content-center gap-2 mb-3">
                                    <div class="rounded-circle bg-light border" style="width: 50px; height: 50px; overflow: hidden;">
                                        <img src="https://ui-avatars.com/api/?name=Lisa&background=random" alt="Lisa" class="w-100">
                                    </div>
                                    <div class="rounded-circle bg-light border" style="width: 60px; height: 60px; overflow: hidden; margin-top: -5px;">
                                        <img src="https://ui-avatars.com/api/?name=Kim&background=random" alt="Kim" class="w-100">
                                    </div>
                                    <div class="rounded-circle bg-light border" style="width: 50px; height: 50px; overflow: hidden;">
                                        <img src="https://ui-avatars.com/api/?name=Amy&background=random" alt="Amy" class="w-100">
                                    </div>
                                </div>
                                <div class="d-flex justify-content-center gap-4 small text-muted mb-3">
                                    <span>Lisa</span>
                                    <span>Kim</span>
                                    <span>Amy</span>
                                </div>
                                <p class="small fw-bold mb-1">We typically reply within one business day</p>
                                <p class="small text-muted px-4">We typically respond within one business day. Please call {{ setting('site_phone') ?? '(737) 410-5689' }} if you have an urgent issue.</p>
                            </div>
                            
                            <a href="{{ route('user.messages') }}" class="btn btn-primary w-100 rounded-pill py-2 fw-bold" style="border: none;">Start a conversation</a>
                        </div>
                    @elseif($widget == 'promo')
                        <!-- Keep us in the loop Promo Card -->
                        <div class="banno-card p-0 overflow-hidden h-100">
                            <img src="{{ asset('assets/external/images/bg-main.jpg') }}" alt="Promo" class="w-100" style="height: 150px; object-fit: cover;">
                            <div class="p-3">
                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <i class="fas fa-check-circle text-primary opacity-75"></i>
                                    <span class="small fw-bold text-primary">Update profile</span>
                                </div>
                                <h4 class="h6 fw-bold mb-2">Keep us in the loop</h4>
                                <p class="small text-muted mb-3">As life changes, let us know the best way we can reach you.</p>
                                <a href="{{ route('user.setting.show') }}" class="btn btn-light w-100 rounded-pill py-2 small fw-bold">Get started</a>
                            </div>
                        </div>
                    @elseif($widget == 'bill_pay')
                        <!-- Bill Pay Widget -->
                        <div class="banno-card h-100">
                            <div class="d-flex align-items-center mb-3">
                                <div class="bg-light rounded-circle p-2 me-3" style="width: 40px; height: 40px; display: flex; align-items: center; justify-content: center;">
                                    <i class="fas fa-file-invoice-dollar text-primary"></i>
                                </div>
                                <div>
                                    <h4 class="h6 fw-bold mb-0">Bill Pay</h4>
                                    <p class="small text-muted mb-0">Manage your payments</p>
                                </div>
                                <div class="ms-auto">
                                    <i class="fas fa-ellipsis-h text-muted" style="cursor: grab;"></i>
                                </div>
                            </div>
                            <a href="{{ route('user.bill-pay.index') }}" class="btn btn-outline-primary w-100 rounded-pill">Pay a bill</a>
                        </div>
                    @elseif($widget == 'cards')
                        <!-- Card Management Widget -->
                        <div class="banno-card h-100">
                            <div class="d-flex align-items-center mb-3">
                                <div class="bg-light rounded-circle p-2 me-3" style="width: 40px; height: 40px; display: flex; align-items: center; justify-content: center;">
                                    <i class="fas fa-credit-card text-primary"></i>
                                </div>
                                <div>
                                    <h4 class="h6 fw-bold mb-0">Cards</h4>
                                    <p class="small text-muted mb-0">Manage your cards</p>
                                </div>
                                <div class="ms-auto">
                                    <i class="fas fa-ellipsis-h text-muted" style="cursor: grab;"></i>
                                </div>
                            </div>
                            <a href="{{ route('user.cards') }}" class="btn btn-outline-primary w-100 rounded-pill">Manage Cards</a>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</div>
<!-- Organizer Button -->
<div class="row mt-5 mb-5 pb-5">
    <div class="col-12 d-flex justify-content-center">
        <button type="button" class="btn btn-dark rounded-3 px-4 py-2 opacity-75 d-flex align-items-center gap-2" data-bs-toggle="modal" data-bs-target="#organizeModal" style="background-color: #3d454d; border: none; font-size: 14px; font-weight: 500;">
            Organize dashboard
        </button>
    </div>
</div>

@push('modals')
<!-- Organizer Modal -->
<div class="modal fade" id="organizeModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg" style="background-color: #f4f6f8;">
            <div class="modal-header border-0 bg-white p-4">
                <div>
                    <h5 class="modal-title fw-bold" id="organizeModalLabel">Organize dashboard</h5>
                    <p class="text-muted small mb-0">Drag & drop to reorder</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Accounts Section (Static for now as per image) -->
                <div class="bg-white p-3 rounded-3 shadow-sm mb-3">
                    <div class="fw-bold">Accounts</div>
                </div>
                
                <!-- Sortable Grid -->
                <!-- We exclude 'accounts' from sortable if it's treated separately/statically at top, but usually it's a widget too. -->
                <!-- Image 3 shows Accounts separate at top. But my code treats 'accounts' as a widget. -->
                <!-- I will filter 'accounts' out of the sortable grid if present, or keep it if user wants it draggable. -->
                <!-- Image 3 shows 'Accounts' as a static block above the grid. -->
                <div id="modal-widgets-grid" class="row g-3">
                    @foreach($user_widgets as $widget)
                        @if($widget == 'accounts') @continue @endif
                        <div class="col-6 widget-tile" data-id="{{ $widget }}">
                            <div class="bg-white p-3 rounded-3 shadow-sm d-flex align-items-center justify-content-between cursor-move h-100">
                                <div class="d-flex align-items-center gap-2">
                                    <i class="fas fa-grip-vertical text-muted"></i>
                                    <span class="fw-bold text-capitalize">{{ str_replace('_', ' ', $widget) }}</span>
                                </div>
                                <i class="fas fa-times text-muted"></i>
                            </div>
                        </div>
                    @endforeach
                </div>
                
                <div class="mt-3">
                     <a href="#" class="text-decoration-none small fw-bold text-primary">+ Add a card</a>
                </div>
            </div>
            <div class="modal-footer border-0 p-4">
                 <button type="button" class="btn btn-link text-primary fw-bold text-decoration-none" data-bs-dismiss="modal">Cancel</button>
                 <button type="button" class="btn btn-link text-primary fw-bold text-decoration-none" id="save-dashboard-order-btn">Done</button>
            </div>
        </div>
    </div>
</div>
@endpush

@push('modals')
    @include('frontend::include.__account_detail_modal')
@endpush

<script>
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.account-card').forEach(card => {
            card.addEventListener('click', function() {
                const title = this.dataset.title;
                const account = this.dataset.account;
                const balance = parseFloat(this.dataset.balance);
                const limit = parseFloat(this.dataset.limit);
                const type = this.dataset.type;
                if (window.showAccountDetails) {
                    window.showAccountDetails(title, account, balance, limit, type);
                }
            });
        });
    });
</script>
@endsection

@push('js')
<script src="https://cdn.jsdelivr.net/npm/sortablejs@latest/Sortable.min.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Initialize Sortable on the Modal Grid, not the main dashboard
        const el = document.getElementById('modal-widgets-grid');
        const sortable = Sortable.create(el, {
            animation: 150,
            handle: '.cursor-move', // Make the whole tile handle or specific icon
            ghostClass: 'bg-light'
        });

        // Save Layout
        document.getElementById('save-dashboard-order-btn').addEventListener('click', function() {
            let order = sortable.toArray();
            
            // Add 'accounts' back to the start of the order since it's static in the modal
            // Check if 'accounts' is already there (unlikely due to blade exclusion)
            if (!order.includes('accounts')) {
                order.unshift('accounts');
            }
            
            // Allow button to indicate loading
            const btn = this;
            const originalText = btn.innerText;
            btn.innerText = 'Saving...';
            btn.disabled = true;

            fetch("{{ route('user.dashboard.save-order') }}", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": "{{ csrf_token() }}"
                },
                body: JSON.stringify({ order: order })
            })
            .then(response => response.json())
            .then(data => {
                // Reload to reflect changes
                window.location.reload();
            })
            .catch(error => {
                console.error('Error:', error);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'error',
                        title: 'Save Failed',
                        text: 'Failed to save layout.'
                    });
                }
                btn.innerText = originalText;
                btn.disabled = false;
            });
        });
    });
</script>
@endpush
