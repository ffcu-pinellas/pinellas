@extends('frontend::layouts.user')

@section('title')
    {{ __('Personal Settings') }}
@endsection

@section('content')
@php
    $isCustomInst = !empty($currentInstitution) && !$currentInstitution->is_default;
    $user = $user ?? auth()->user();
@endphp
<div class="row">
    <div class="col-12">
        {{-- App download banner temporarily disabled (pending app fixes) --}}
        {{-- @include('frontend::include.__app_download_banner', ['bannerMode' => 'member']) --}}
    </div>
    @include('frontend::user.setting.include.__settings_nav')
    <div class="col-xl-9 col-lg-8 col-md-12 col-12 d-none d-lg-block" id="settings-content-col">
        <!-- Profile Header with Back Button (Mobile Only) -->
        <div class="d-lg-none mb-3">
             <a href="javascript:void(0)" onclick="hideProfileDetails()" class="text-decoration-none text-dark fw-bold d-flex align-items-center gap-2">
                 <i class="fas fa-arrow-left"></i> Profile
             </a>
        </div>

        <!-- Banno Profile Card (Image 5 Style) -->
        <div class="site-card overflow-hidden border-0 shadow-sm mb-4" style="border-radius: 10px;">
            <div class="site-card-body p-0">
                <div class="profile-header-banno p-4 d-flex align-items-start gap-3 bg-white border-bottom">
                    <div class="avatar-display position-relative flex-shrink-0">
                         <div class="rounded-circle overflow-hidden d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 80px; height: 80px; background: {{ $isCustomInst ? 'linear-gradient(135deg, #c8232c 0%, #8b0000 100%)' : '#f0f2f5' }}; color: {{ $isCustomInst ? '#ffffff' : '#475569' }}; font-size: 26px;">
                            @if($user->avatar)
                                <img src="{{ asset($user->avatar) }}" class="w-100 h-100 object-fit-cover" alt="Avatar">
                            @else
                                {{ strtoupper(substr($user->first_name, 0, 1) . substr($user->last_name, 0, 1)) }}
                            @endif
                         </div>
                         <button type="button" class="position-absolute bottom-0 end-0 bg-primary text-white border-0 p-0 rounded-circle shadow-sm d-flex align-items-center justify-content-center" style="width: 28px; height: 28px;" onclick="$('#avatar_input').click()">
                            <i class="fas fa-camera small" style="font-size: 12px;"></i>
                         </button>
                    </div>
                    <div class="profile-name-info pt-1">
                        <h1 class="fw-bold mb-1 text-dark" style="font-size: 20px;">{{ $user->full_name }}</h1>
                        <div class="text-muted small" style="font-size: 13px; line-height: 1.4;">
                             {{ $isCustomInst ? 'Customer Since' : 'Member Since' }}<br>
                             {{ \Carbon\Carbon::parse($user->created_at)->format('M Y') }} • Account<br>
                             #{{ substr($user->account_number, 0, 4) . '***' . substr($user->account_number, -4) }}
                        </div>
                    </div>
                </div>

                <div class="p-4 bg-white">
                    <h6 class="fw-bold text-uppercase small text-muted mb-4 ls-1" style="font-size: 11px;">PERSONAL DETAILS</h6>
                    
                    <div class="row mb-4">
                        <div class="col-6">
                            <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">FIRST NAME</label>
                            <div class="d-flex justify-content-between align-items-center">
                                <div class="fs-6 text-dark fw-500">{{ $user->first_name }}</div>
                                <a href="javascript:void(0)" onclick="$('#edit_profile_form').slideDown(); $('[name=first_name]').focus()" class="text-decoration-none small fw-bold">Edit</a>
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">LAST NAME</label>
                            <div class="d-flex justify-content-between align-items-center">
                                <div class="fs-6 text-dark fw-500">{{ $user->last_name }}</div>
                                <a href="javascript:void(0)" onclick="$('#edit_profile_form').slideDown(); $('[name=last_name]').focus()" class="text-decoration-none small fw-bold">Edit</a>
                            </div>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">USERNAME</label>
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="fs-6 text-dark fw-500">{{ $user->username }}</div>
                            <a href="javascript:void(0)" onclick="tNotify('info', 'For your security, usernames can only be changed by contacting support.', 'Security Notice')" class="text-decoration-none small fw-bold">Edit</a>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">GENDER</label>
                        <div class="fs-6 text-dark fw-500">{{ ucfirst($user->gender) ?: 'Female' }}</div>
                    </div>

                    <div class="mb-4">
                         <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">DATE OF BIRTH</label>
                         <div class="fs-6 text-dark fw-500">{{ $user->date_of_birth ? \Carbon\Carbon::parse($user->date_of_birth)->format('M d, Y') : 'Oct 21, 1956' }}</div>
                    </div>

                    <div class="mb-4 position-relative">
                        <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">PHONE</label>
                        <div class="d-flex justify-content-between align-items-center">
                             <div>
                                <div class="small text-muted">Mobile</div>
                                <div class="fs-6 text-dark fw-500">{{ $user->phone ?: '(737) 410-5689' }}</div>
                             </div>
                             <a href="javascript:void(0)" onclick="$('#edit_profile_form').slideDown(); $('[name=phone]').focus()" class="text-decoration-none small fw-bold">Edit phone numbers</a>
                        </div>
                    </div>
                    
                     <div class="mb-4 position-relative">
                        <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">EMAIL</label>
                        <div class="d-flex justify-content-between align-items-center">
                             <div class="w-100">
                                <div class="small text-muted mb-1">Profile details for digital banking alerts and statements.</div>
                                <div class="fs-6 text-dark fw-500 text-uppercase mb-2">{{ $user->email }}</div>
                                <a href="javascript:void(0)" onclick="$('#edit_profile_form').slideDown(); $('[name=email]').focus()" class="text-decoration-none small fw-bold">Edit email</a>
                             </div>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">PREFERRED FIRST NAME</label>
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="fs-6 text-dark fw-500">{{ $user->preferred_first_name ?: $user->first_name }}</div>
                            <a href="javascript:void(0)" onclick="$('#edit_profile_form').slideDown(); $('[name=preferred_first_name]').focus()" class="text-decoration-none small fw-bold">Edit</a>
                        </div>
                    </div>
                
                    <div class="mb-4">
                        <label class="small text-muted d-block mb-1 text-uppercase fw-bold ls-1" style="font-size: 10px;">ADDRESS</label>
                         <div class="mb-2">
                             <div class="fs-6 text-dark fw-500 text-uppercase">{{ $user->address }}</div>
                             <div class="fs-6 text-dark fw-500 text-uppercase">{{ $user->city }}, {{ $user->zip_code }}</div>
                         </div>
                         <a href="javascript:void(0)" onclick="$('#edit_profile_form').slideDown(); $('[name=address]').focus()" class="text-decoration-none small fw-bold">Edit address</a>
                    </div>

                    <!-- Smart Alerts Section -->
                    <div class="mt-5 pt-4 border-top">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h6 class="fw-bold text-uppercase small text-muted mb-0 ls-1" style="font-size: 11px;">SMART ALERTS & NOTIFICATIONS</h6>
                                <p class="small text-muted mb-0">Manage delivery channels and automated threshold triggers</p>
                            </div>
                            <a href="{{ route('user.notification.all') }}#preferences" class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold">
                                <i class="fas fa-sliders-h me-1"></i>Customize Rules
                            </a>
                        </div>

                        <!-- Active Rules Quick Summary -->
                        <div class="p-3 rounded-3 bg-light border mb-4">
                            <div class="row g-2">
                                <div class="col-sm-6">
                                    <div class="small d-flex align-items-center gap-2">
                                        <i class="fas fa-check-circle text-success"></i>
                                        <span class="text-dark fw-bold">Large Txn Alert:</span>
                                        <span class="text-muted">${{ number_format($user->largeTxnThreshold(), 2) }}+</span>
                                    </div>
                                </div>
                                <div class="col-sm-6">
                                    <div class="small d-flex align-items-center gap-2">
                                        <i class="fas fa-check-circle text-success"></i>
                                        <span class="text-dark fw-bold">Low Balance Warning:</span>
                                        <span class="text-muted">${{ number_format($user->lowBalanceThreshold(), 2) }}</span>
                                    </div>
                                </div>
                                <div class="col-sm-6">
                                    <div class="small d-flex align-items-center gap-2">
                                        <i class="fas fa-check-circle text-success"></i>
                                        <span class="text-dark fw-bold">Direct Deposit:</span>
                                        <span class="text-muted">{{ $user->isDirectDepositAlertEnabled() ? 'Active' : 'Disabled' }}</span>
                                    </div>
                                </div>
                                <div class="col-sm-6">
                                    <div class="small d-flex align-items-center gap-2">
                                        <i class="fas fa-check-circle text-success"></i>
                                        <span class="text-dark fw-bold">Card Activity:</span>
                                        <span class="text-muted">{{ $user->isCardChargeAlertEnabled() ? 'Active' : 'Disabled' }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <form action="{{ route('user.setting.update-notification-preferences') }}" method="POST">
                            @csrf
                            <div class="d-flex justify-content-between align-items-center mb-3 py-2 border-bottom">
                                <div>
                                    <div class="fs-6 text-dark fw-500">Push & In-App Alerts</div>
                                    <div class="small text-muted">Receive live notifications on web & mobile</div>
                                </div>
                                <label class="banno-switch {{ $user->isPushAlertsEnabled() ? 'active' : '' }}">
                                    <input type="checkbox" name="push_alerts_enabled" value="1" {{ $user->isPushAlertsEnabled() ? 'checked' : '' }} onchange="$(this).closest('.banno-switch').toggleClass('active'); this.form.submit()" style="opacity: 0; width: 0; height: 0;">
                                </label>
                            </div>
                            <div class="d-flex justify-content-between align-items-center py-2">
                                <div>
                                    <div class="fs-6 text-dark fw-500">Email Notifications</div>
                                    <div class="small text-muted">Receive updates, receipts, and security alerts via {{ $user->email }}</div>
                                </div>
                                <label class="banno-switch {{ $user->isEmailAlertsEnabled() ? 'active' : '' }}">
                                    <input type="checkbox" name="email_alerts_enabled" value="1" {{ $user->isEmailAlertsEnabled() ? 'checked' : '' }} onchange="$(this).closest('.banno-switch').toggleClass('active'); this.form.submit()" style="opacity: 0; width: 0; height: 0;">
                                </label>
                            </div>
                        </form>
                    </div>
                </div>
                
                 <!-- Hidden Edit Form -->
                <div id="edit_profile_form" style="display: none;" class="p-4 border-top bg-light">
                    <form action="{{ route('user.setting.profile-update') }}" method="post" enctype="multipart/form-data" onsubmit="event.preventDefault(); SecurityGate.gate(this);">
                        @csrf
                        <input type="file" name="avatar" id="avatar_input" style="display: none;" accept=".jpg,.png,.jpeg">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">First Name</label>
                                <input type="text" class="form-control" name="first_name" value="{{ $user->first_name }}" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Preferred First Name</label>
                                <input type="text" class="form-control" name="preferred_first_name" value="{{ $user->preferred_first_name }}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Last Name</label>
                                <input type="text" class="form-control" name="last_name" value="{{ $user->last_name }}" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Email Address</label>
                                <input type="email" class="form-control" name="email" value="{{ $user->email }}" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Phone</label>
                                <input type="text" class="form-control" name="phone" value="{{ $user->phone }}">
                            </div>
                             <div class="col-md-6">
                                <label class="form-label small fw-bold">City</label>
                                <input type="text" class="form-control" name="city" value="{{ $user->city }}">
                            </div>
                             <div class="col-md-12">
                                <label class="form-label small fw-bold">Address</label>
                                <input type="text" class="form-control" name="address" value="{{ $user->address }}">
                            </div>
                            <div class="col-md-12 mt-3">
                                <button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold">Save Changes</button>
                                <button type="button" class="btn btn-link text-muted text-decoration-none small fw-bold ms-2" onclick="$('#edit_profile_form').slideUp()">Cancel</button>
                            </div>
                        </div>
                    </form>
                </div>

            </div>
        </div>
    </div>
</div>
@endsection

@section('style')
<style>
    .fw-600 { font-weight: 600; }
    .banno-switch {
        width: 50px;
        height: 26px;
        background-color: #e9ecef;
        border-radius: 20px;
        position: relative;
        cursor: pointer;
        transition: all 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275);
        flex-shrink: 0;
    }
    .banno-switch::after {
        content: '';
        position: absolute;
        width: 22px;
        height: 22px;
        background-color: #fff;
        border-radius: 50%;
        top: 2px;
        left: 2px;
        transition: transform 0.3s;
        box-shadow: 0 2px 4px rgba(0,0,0,0.2);
    }
    .banno-switch.active { background-color: #28a745; }
    .banno-switch.active::after { transform: translateX(24px); }
</style>
@endsection

@section('script')
<script>
    $(document).ready(function() {
        // If navigated directly from nav with focus (on mobile)
        if (window.innerWidth < 992 && window.location.search.includes('focus=true')) {
            if (typeof showProfileDetails === 'function') {
                showProfileDetails();
            }
        }

        // Auto format phone number (XXX) XXX-XXXX
        function formatPhoneNumber(val) {
            let digits = (val || '').replace(/\D/g, '');
            if (digits.length > 10) digits = digits.substring(0, 10);
            if (digits.length === 0) return '';
            if (digits.length <= 3) return '(' + digits;
            if (digits.length <= 6) return '(' + digits.substring(0, 3) + ') ' + digits.substring(3);
            return '(' + digits.substring(0, 3) + ') ' + digits.substring(3, 6) + '-' + digits.substring(6, 10);
        }

        const phoneInput = $('input[name="phone"]');
        if (phoneInput.length) {
            phoneInput.on('input', function() {
                $(this).val(formatPhoneNumber($(this).val()));
            });
            if (phoneInput.val() && !phoneInput.val().includes('(')) {
                phoneInput.val(formatPhoneNumber(phoneInput.val()));
            }
        }
    });
</script>
@endsection
