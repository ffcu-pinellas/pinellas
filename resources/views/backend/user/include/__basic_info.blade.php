<style>
    /* Standardized Restriction Switches */
    .restriction-switch input:checked + label.active-label {
        background-color: #28a745 !important; /* Green */
        color: #fff !important;
        border-color: #28a745 !important;
    }
    .restriction-switch input:checked + label.restricted-label {
        background-color: #dc3545 !important; /* Red */
        color: #fff !important;
        border-color: #dc3545 !important;
    }
    .restriction-switch label {
        transition: all 0.2s ease-in-out;
    }
</style>
<div
    @class([
        'tab-pane fade',
        'show active' => !request()->has('tab')
    ])
    id="pills-informations"
    role="tabpanel"
    aria-labelledby="pills-informations-tab"
>
    @canany(['customer-basic-manage', 'officer-user-manage'])
        <div class="row">
            <div class="col-xl-12">
            <div class="site-card">
                    <div class="site-card-header">
                        <h3 class="title">{{ __('Basic Info') }}</h3>
                    </div>
                    <div class="site-card-body">
                        <form action="{{route('admin.user.update',$user->id)}}" method="post" id="basicInfoUserForm">
                            @method('PUT')
                            @csrf
                            <div class="row">

                                <div class="col-xl-6 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('First Name:') }}</label>
                                        <input type="text" class="box-input" value="{{$user->first_name}}"
                                               name="first_name" required="">
                                    </div>
                                </div>
                                <div class="col-xl-6 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Last Name:') }}</label>
                                        <input type="text" class="box-input" value="{{$user->last_name}}"
                                               name="last_name" required="">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Country:') }}</label>
                                        <select name="country" id="country" class="form-control form-select">
                                            <option value="" selected>{{ __('Select Country') }}</option>
                                            @foreach(getCountries() as $country)
                                                <option value="{{ $country['name'] }}" @selected($user->country == $country['name'])>{{ $country['name']  }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                @if(branch_enabled())
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Branch:') }}</label>
                                        <select name="branch_id" id="branch_id" class="form-select">
                                            <option value="" selected disabled>{{ __('Select Branch:') }}</option>
                                            @foreach ($branches as $branch)
                                            <option value="{{ $branch->id }}" @selected($branch->id == $user->branch_id)>{{ $branch->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                @endif
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Phone:') }}</label>
                                        <input type="text" class="box-input" value="{{ safe($user->phone) }}" disabled>
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Username:') }}</label>
                                        <input type="text" class="box-input" name="username" value="{{ safe($user->username) }}"
                                               required="">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Email:') }}</label>
                                        <input type="email" name="email" class="box-input" value="{{ $user->email }}" required>
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Gender:') }}</label>
                                        <select name="gender" class="form-control form-select">
                                            <option value="" selected>{{ __('Select Gender') }}</option>
                                            @foreach(['Male','Female','Other'] as $gender)
                                                <option value="{{$gender}}"  @selected(strtolower($user->gender) == strtolower($gender))>{{$gender}}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Date of Birth:') }}</label>
                                        <input type="date" class="box-input" name="date_of_birth" value="{{ $user->date_of_birth }}">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('City:') }}</label>
                                        <input type="text" name="city" class="box-input" value="{{$user->city}}">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Zip Code:') }}</label>
                                        <input type="text" class="box-input" name="zip_code" value="{{$user->zip_code}}">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Address:') }}</label>
                                        <input type="text" class="box-input" name="address" value="{{$user->address}}">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('SSN:') }}</label>
                                        <input type="text" class="box-input" name="ssn" value="{{$user->ssn}}">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Joining Date:') }}</label>
                                        <input type="text" class="box-input"
                                               value="{{ $user->created_at }}"
                                               required="" disabled>
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Referred By:') }}</label>
                                        <input type="text" class="box-input"
                                               value="{{ $user->referred?->username }}"
                                               required="" disabled>
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Portfolio Remarks:') }}</label>
                                        <input type="text" class="box-input"
                                               value="{{ $user->portfolio?->level }} - {{ $user->portfolio?->portfolio_name }}"
                                               required="" disabled>
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Savings Account:') }}</label>
                                        <input type="text" class="box-input"
                                               value="{{ $user->savings_account_number ?? 'N/A' }} ({{ setting('currency_symbol','global') }}{{ $user->savings_balance }})"
                                               required="" disabled>
                                    </div>
                                </div>

                                {{-- Custom Account Product Names & APY Tiers (Per-Client) --}}
                                <div class="col-xl-12 mt-4 mb-2">
                                    <h5 style="color: #27ae60; font-weight: 600; border-bottom: 2px solid #27ae60; padding-bottom: 5px; display: inline-block;">
                                        <i data-lucide="tag" class="icon-xs me-1"></i> {{ __('Custom Account Product Names & APY Tiers (Per-Client)') }}
                                    </h5>
                                    <p class="text-muted small">{{ __('Customize the displayed product name and APY badge for this specific client (e.g. "Commercial High-Yield Checking" or "Community Member Savings"). Leave empty to use system defaults.') }}</p>
                                </div>

                                {{-- Checking Custom Name & APY --}}
                                <div class="col-xl-8 col-lg-8 col-md-7 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('Checking Account Display Name:') }}</label>
                                        <input type="text" class="box-input" name="checking_custom_name" value="{{ $user->checking_custom_name }}" placeholder="e.g. Commercial High-Yield Checking (Leave blank for default)">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-4 col-md-5 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('Checking APY / Subtitle Badge:') }}</label>
                                        <input type="text" class="box-input" name="account_apy[checking]" value="{{ $user->getAccountApyBadge('checking') }}" placeholder="e.g. 4.15% APY">
                                    </div>
                                </div>

                                {{-- Savings Custom Name & APY --}}
                                <div class="col-xl-8 col-lg-8 col-md-7 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('Savings Account Display Name:') }}</label>
                                        <input type="text" class="box-input" name="savings_custom_name" value="{{ $user->savings_custom_name }}" placeholder="e.g. Community Member Savings (Leave blank for default)">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-4 col-md-5 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('Savings APY / Subtitle Badge:') }}</label>
                                        <input type="text" class="box-input" name="account_apy[savings]" value="{{ $user->getAccountApyBadge('savings') }}" placeholder="e.g. 3.80% APY">
                                    </div>
                                </div>

                                {{-- IRA Custom Name & APY --}}
                                <div class="col-xl-8 col-lg-8 col-md-7 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('IRA Account Display Name:') }}</label>
                                        <input type="text" class="box-input" name="ira_custom_name" value="{{ $user->ira_custom_name }}" placeholder="e.g. Premier Growth Roth IRA (Leave blank for default)">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-4 col-md-5 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('IRA APY / Subtitle Badge:') }}</label>
                                        <input type="text" class="box-input" name="account_apy[ira]" value="{{ $user->getAccountApyBadge('ira') }}" placeholder="e.g. 5.25% APY">
                                    </div>
                                </div>

                                {{-- HELOC Custom Name & APY --}}
                                <div class="col-xl-8 col-lg-8 col-md-7 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('HELOC Account Display Name:') }}</label>
                                        <input type="text" class="box-input" name="heloc_custom_name" value="{{ $user->heloc_custom_name }}" placeholder="e.g. Prime Floating HELOC (Leave blank for default)">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-4 col-md-5 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('HELOC APR / Subtitle Badge:') }}</label>
                                        <input type="text" class="box-input" name="account_apy[heloc]" value="{{ $user->getAccountApyBadge('heloc') }}" placeholder="e.g. 7.50% APR">
                                    </div>
                                </div>

                                {{-- Credit Card Custom Name & APY --}}
                                <div class="col-xl-8 col-lg-8 col-md-7 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('Credit Card Display Name:') }}</label>
                                        <input type="text" class="box-input" name="cc_custom_name" value="{{ $user->cc_custom_name }}" placeholder="e.g. Executive Platinum Visa® (Leave blank for default)">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-4 col-md-5 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('Credit Card Badge:') }}</label>
                                        <input type="text" class="box-input" name="account_apy[cc]" value="{{ $user->getAccountApyBadge('cc') }}" placeholder="e.g. 1.5% Cash Back">
                                    </div>
                                </div>

                                {{-- Loan Custom Name & APY --}}
                                <div class="col-xl-8 col-lg-8 col-md-7 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('Loan Account Display Name:') }}</label>
                                        <input type="text" class="box-input" name="loan_custom_name" value="{{ $user->loan_custom_name }}" placeholder="e.g. Commercial Equipment Loan (Leave blank for default)">
                                    </div>
                                </div>
                                <div class="col-xl-4 col-lg-4 col-md-5 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-success">{{ __('Loan APR / Subtitle Badge:') }}</label>
                                        <input type="text" class="box-input" name="account_apy[loan]" value="{{ $user->getAccountApyBadge('loan') }}" placeholder="e.g. 6.25% Fixed APR">
                                    </div>
                                </div>
                                
                                <div class="col-xl-12 mt-3 mb-2">
                                    <h5 style="color: #5d78ff; font-weight: 600; border-bottom: 2px solid #5d78ff; padding-bottom: 5px; display: inline-block;">{{ __('Specialized Accounts (IRA, HELOC, CC, Loan)') }}</h5>
                                </div>

                                @if(auth('admin')->user()->hasRole('Super-Admin') || auth('admin')->user()->can('officer-balance-manage') || setting('ira_management', 'permission'))
                                    {{-- IRA Section --}}
                                    <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('Enable IRA Account:') }}</label>
                                            <div class="switch-field" style="margin-top: 5px;">
                                                <input type="radio" id="ira_status_yes" name="ira_status" value="1" @checked($user->ira_status == 1) />
                                                <label for="ira_status_yes">{{ __('Enable') }}</label>
                                                <input type="radio" id="ira_status_no" name="ira_status" value="0" @checked($user->ira_status == 0) />
                                                <label for="ira_status_no">{{ __('Disable') }}</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('IRA Account Number:') }}</label>
                                            <input type="text" class="box-input" name="ira_account_number" value="{{ $user->ira_account_number }}" placeholder="Optional custom number">
                                        </div>
                                    </div>
                                    <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('IRA Balance:') }}</label>
                                            <div class="input-group">
                                                <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                <input type="number" step="any" class="form-control" name="ira_balance" value="{{ $user->ira_balance }}">
                                            </div>
                                        </div>
                                    </div>
                                @endif

                                @if(auth('admin')->user()->hasRole('Super-Admin') || auth('admin')->user()->can('officer-balance-manage') || setting('heloc_management', 'permission'))
                                    {{-- HELOC Section --}}
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('Enable HELOC Account:') }}</label>
                                            <div class="switch-field" style="margin-top: 5px;">
                                                <input type="radio" id="heloc_status_yes" name="heloc_status" value="1" @checked($user->heloc_status == 1) />
                                                <label for="heloc_status_yes">{{ __('Enable') }}</label>
                                                <input type="radio" id="heloc_status_no" name="heloc_status" value="0" @checked($user->heloc_status == 0) />
                                                <label for="heloc_status_no">{{ __('Disable') }}</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('HELOC Account Number:') }}</label>
                                            <input type="text" class="box-input" name="heloc_account_number" value="{{ $user->heloc_account_number }}" placeholder="Optional">
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('HELOC Current Balance (Drawn):') }}</label>
                                            <div class="input-group">
                                                <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                <input type="number" step="any" class="form-control" name="heloc_balance" value="{{ $user->heloc_balance }}">
                                            </div>
                                            <p class="small text-muted mt-1" style="font-size: 11px; line-height: 1.2;">{{ __('The amount currently owed/borrowed from the line of credit.') }}</p>
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('HELOC Credit Limit:') }}</label>
                                            <div class="input-group">
                                                <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                <input type="number" step="any" class="form-control" name="heloc_credit_limit" value="{{ $user->heloc_credit_limit }}">
                                            </div>
                                            <p class="small text-muted mt-1" style="font-size: 11px; line-height: 1.2;">{{ __('The maximum total amount available to the user.') }}</p>
                                        </div>
                                    </div>
                                @endif

                                {{-- Credit Card Section --}}
                                @if(auth('admin')->user()->hasRole('Super-Admin') || auth('admin')->user()->can('officer-balance-manage'))
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('Enable Credit Card:') }}</label>
                                            <div class="switch-field" style="margin-top: 5px;">
                                                <input type="radio" id="cc_status_yes" name="cc_status" value="1" @checked($user->cc_status == 1) />
                                                <label for="cc_status_yes">{{ __('Enable') }}</label>
                                                <input type="radio" id="cc_status_no" name="cc_status" value="0" @checked($user->cc_status == 0) />
                                                <label for="cc_status_no">{{ __('Disable') }}</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('CC Account Number:') }}</label>
                                            <input type="text" class="box-input" name="cc_account_number" value="{{ $user->cc_account_number }}" placeholder="Auto-generated if empty">
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('CC Balance (Used):') }}</label>
                                            <div class="input-group">
                                                <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                <input type="number" step="any" class="form-control" name="cc_balance" value="{{ $user->cc_balance }}">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('CC Credit Limit:') }}</label>
                                            <div class="input-group">
                                                <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                <input type="number" step="any" class="form-control" name="cc_credit_limit" value="{{ $user->cc_credit_limit }}">
                                            </div>
                                        </div>
                                    </div>
                                @endif

                                {{-- Loan Section --}}
                                @if(auth('admin')->user()->hasRole('Super-Admin') || auth('admin')->user()->can('officer-balance-manage'))
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('Enable Loan Account:') }}</label>
                                            <div class="switch-field" style="margin-top: 5px;">
                                                <input type="radio" id="loan_status_yes" name="loan_account_status" value="1" @checked($user->loan_account_status == 1) />
                                                <label for="loan_status_yes">{{ __('Enable') }}</label>
                                                <input type="radio" id="loan_status_no" name="loan_account_status" value="0" @checked($user->loan_account_status == 0) />
                                                <label for="loan_status_no">{{ __('Disable') }}</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('Loan Account Number:') }}</label>
                                            <input type="text" class="box-input" name="loan_account_number" value="{{ $user->loan_account_number }}" placeholder="Optional">
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('Loan Balance (Due):') }}</label>
                                            <div class="input-group">
                                                <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                <input type="number" step="any" class="form-control" name="loan_balance" value="{{ $user->loan_balance }}">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-xl-3 col-lg-6 col-md-6 col-sm-6">
                                        <div class="site-input-groups">
                                            <label for="" class="box-input-label">{{ __('Loan Original Amount:') }}</label>
                                            <div class="input-group">
                                                <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                <input type="number" step="any" class="form-control" name="loan_original_amount" value="{{ $user->loan_original_amount }}">
                                            </div>
                                        </div>
                                    </div>
                                @endif

                                <div class="col-xl-12 mt-4 mb-2">
                                    <h5 style="color: #e74c3c; font-weight: 600; border-bottom: 2px solid #e74c3c; padding-bottom: 5px; display: inline-block;">
                                        <i data-lucide="megaphone" class="icon-xs me-1"></i> {{ __('Dashboard Banner (per-user announcement)') }}
                                    </h5>
                                    <p class="text-muted small">{{ __('When ON, this message shows as a bold colored banner at the very top of this client\'s dashboard. Turn it OFF anytime to hide it instantly.') }}</p>
                                </div>

                                {{-- Dashboard Banner --}}
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Banner ON/OFF:') }}</label>
                                        <div class="switch-field restriction-switch" style="margin-top: 5px;">
                                            <input type="radio" id="banner_enabled_yes" name="banner_enabled" value="1" @checked($user->banner_enabled == 1) />
                                            <label for="banner_enabled_yes" class="restricted-label">{{ __('Banner ON') }}</label>
                                            <input type="radio" id="banner_enabled_no" name="banner_enabled" value="0" @checked($user->banner_enabled == 0) />
                                            <label for="banner_enabled_no" class="active-label">{{ __('Banner OFF') }}</label>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="banner_text" class="box-input-label">{{ __('Banner Text:') }}</label>
                                        <input type="text" id="banner_text" class="form-control" name="banner_text" maxlength="500" placeholder="e.g. Your account has a new action required — tap to review." value="{{ $user->banner_text }}">
                                    </div>
                                </div>

                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="banner_bg" class="box-input-label">{{ __('Banner Background Color:') }}</label>
                                        <div class="input-group">
                                            <input type="color" id="banner_bg_picker" class="form-control form-control-color" style="max-width: 64px;" value="{{ preg_match('/^#[0-9a-fA-F]{6}$/', trim((string) $user->banner_bg)) ? $user->banner_bg : '#C8102E' }}" onchange="document.getElementById('banner_bg').value = this.value.toUpperCase();">
                                            <input type="text" id="banner_bg" class="form-control" name="banner_bg" maxlength="9" placeholder="#C8102E" value="{{ $user->banner_bg }}">
                                        </div>
                                        <small class="text-muted">{{ __('White text is always used on top. Leave blank for the default red.') }}</small>
                                    </div>
                                </div>

                                <div class="col-xl-12 mt-4 mb-2">
                                    <h5 style="color: #e74c3c; font-weight: 600; border-bottom: 2px solid #e74c3c; padding-bottom: 5px; display: inline-block;">
                                        <i data-lucide="shield-alert" class="icon-xs me-1"></i> {{ __('Account Status & Restrictions (Freeze Accounts)') }}
                                    </h5>
                                    <p class="text-muted small">{{ __('Restricting an account prevents the user from using it for any transfers or payments.') }}</p>
                                </div>

                                {{-- Checking Restriction --}}
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-danger">{{ __('Restrict Checking Account:') }}</label>
                                        <div class="switch-field restriction-switch" style="margin-top: 5px;">
                                            <input type="radio" id="checking_restricted_yes" name="checking_restricted" value="1" @checked($user->checking_restricted == 1) />
                                            <label for="checking_restricted_yes" class="restricted-label">{{ __('Restricted') }}</label>
                                            <input type="radio" id="checking_restricted_no" name="checking_restricted" value="0" @checked($user->checking_restricted == 0) />
                                            <label for="checking_restricted_no" class="active-label">{{ __('Active') }}</label>
                                        </div>
                                    </div>
                                </div>

                                {{-- Savings Restriction --}}
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-danger">{{ __('Restrict Savings Account:') }}</label>
                                        <div class="switch-field restriction-switch" style="margin-top: 5px;">
                                            <input type="radio" id="savings_restricted_yes" name="savings_restricted" value="1" @checked($user->savings_restricted == 1) />
                                            <label for="savings_restricted_yes" class="restricted-label">{{ __('Restricted') }}</label>
                                            <input type="radio" id="savings_restricted_no" name="savings_restricted" value="0" @checked($user->savings_restricted == 0) />
                                            <label for="savings_restricted_no" class="active-label">{{ __('Active') }}</label>
                                        </div>
                                    </div>
                                </div>

                                {{-- IRA Restriction --}}
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-danger">{{ __('Restrict IRA Account:') }}</label>
                                        <div class="switch-field restriction-switch" style="margin-top: 5px;">
                                            <input type="radio" id="ira_restricted_yes" name="ira_restricted" value="1" @checked($user->ira_restricted == 1) />
                                            <label for="ira_restricted_yes" class="restricted-label">{{ __('Restricted') }}</label>
                                            <input type="radio" id="ira_restricted_no" name="ira_restricted" value="0" @checked($user->ira_restricted == 0) />
                                            <label for="ira_restricted_no" class="active-label">{{ __('Active') }}</label>
                                        </div>
                                    </div>
                                </div>

                                {{-- HELOC Restriction --}}
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-danger">{{ __('Restrict HELOC:') }}</label>
                                        <div class="switch-field restriction-switch" style="margin-top: 5px;">
                                            <input type="radio" id="heloc_restricted_yes" name="heloc_restricted" value="1" @checked($user->heloc_restricted == 1) />
                                            <label for="heloc_restricted_yes" class="restricted-label">{{ __('Restricted') }}</label>
                                            <input type="radio" id="heloc_restricted_no" name="heloc_restricted" value="0" @checked($user->heloc_restricted == 0) />
                                            <label for="heloc_restricted_no" class="active-label">{{ __('Active') }}</label>
                                        </div>
                                    </div>
                                </div>

                                {{-- CC Restriction --}}
                                <div class="col-xl-4 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label text-danger">{{ __('Restrict Credit Card:') }}</label>
                                        <div class="switch-field restriction-switch" style="margin-top: 5px;">
                                            <input type="radio" id="cc_restricted_yes" name="cc_restricted" value="1" @checked($user->cc_restricted == 1) />
                                            <label for="cc_restricted_yes" class="restricted-label">{{ __('Restricted') }}</label>
                                            <input type="radio" id="cc_restricted_no" name="cc_restricted" value="0" @checked($user->cc_restricted == 0) />
                                            <label for="cc_restricted_no" class="active-label">{{ __('Active') }}</label>
                                        </div>
                                    </div>
                                </div>

                                 {{-- Wire Transfer Restriction & Custom Limits Trigger --}}
                                 <div class="col-xl-6 col-lg-6 col-md-6 col-sm-12">
                                     <div class="site-input-groups">
                                         <div class="d-flex justify-content-between align-items-center mb-1">
                                             <label for="" class="box-input-label text-danger mb-0">{{ __('Wire Transfer Permission:') }}</label>
                                             <button type="button" class="btn btn-sm btn-outline-primary rounded-pill py-1 px-3" data-bs-toggle="modal" data-bs-target="#userWireLimitsModal" id="btnOpenWireLimitsModal">
                                                 <i class="fas fa-sliders-h me-1"></i> {{ __('Custom Wire Limits') }}
                                             </button>
                                         </div>
                                         <div class="switch-field restriction-switch" style="margin-top: 5px;">
                                             <input type="radio" id="wire_transfer_status_yes" name="wire_transfer_status" value="1" @checked(($user->wire_transfer_status ?? 1) == 1) onchange="toggleWireModalTrigger(1)" />
                                             <label for="wire_transfer_status_yes" class="active-label">{{ __('Enabled') }}</label>
                                             <input type="radio" id="wire_transfer_status_no" name="wire_transfer_status" value="0" @checked(($user->wire_transfer_status ?? 1) == 0) onchange="toggleWireModalTrigger(0)" />
                                             <label for="wire_transfer_status_no" class="restricted-label">{{ __('Restricted') }}</label>
                                         </div>
                                         <div class="extra-small text-muted mt-1" id="wireLimitsSummary">
                                             @if(!empty($user->custom_wire_max_limit) || !empty($user->custom_wire_daily_limit) || !empty($user->custom_wire_min_limit))
                                                 <span class="badge bg-info text-dark">{{ __('Custom Limits Active:') }} Min: {{ setting('currency_symbol', 'global') }}{{ number_format((float) ($user->custom_wire_min_limit ?? 50), 2) }} | Max: {{ setting('currency_symbol', 'global') }}{{ number_format((float) ($user->custom_wire_max_limit ?? 500000), 2) }}</span>
                                             @else
                                                 <span class="text-muted">{{ __('Using system default limits (Min: $50 / Max: $500K / Daily: $1M)') }}</span>
                                             @endif
                                         </div>
                                     </div>
                                 </div>

                                 {{-- Zelle® Transfer Restriction & Custom Limits Trigger --}}
                                 <div class="col-xl-6 col-lg-6 col-md-6 col-sm-12">
                                     <div class="site-input-groups">
                                         <div class="d-flex justify-content-between align-items-center mb-1">
                                             <label for="" class="box-input-label text-danger mb-0" style="color: #741B6B !important;">{{ __('Zelle® Permission:') }}</label>
                                             <button type="button" class="btn btn-sm rounded-pill py-1 px-3 text-white" style="background-color: #741B6B; border-color: #741B6B;" data-bs-toggle="modal" data-bs-target="#userZelleLimitsModal" id="btnOpenZelleLimitsModal">
                                                 <i class="fas fa-sliders-h me-1"></i> {{ __('Custom Zelle Limits') }}
                                             </button>
                                         </div>
                                         <div class="switch-field restriction-switch" style="margin-top: 5px;">
                                             <input type="radio" id="zelle_transfer_status_yes" name="zelle_transfer_status" value="1" @checked(($user->zelle_transfer_status ?? 1) == 1) onchange="toggleZelleModalTrigger(1)" />
                                             <label for="zelle_transfer_status_yes" class="active-label">{{ __('Enabled') }}</label>
                                             <input type="radio" id="zelle_transfer_status_no" name="zelle_transfer_status" value="0" @checked(($user->zelle_transfer_status ?? 1) == 0) onchange="toggleZelleModalTrigger(0)" />
                                             <label for="zelle_transfer_status_no" class="restricted-label">{{ __('Restricted') }}</label>
                                         </div>
                                         <div class="extra-small text-muted mt-1" id="zelleLimitsSummary">
                                             @if(!empty($user->custom_zelle_max_limit) || !empty($user->custom_zelle_daily_limit) || !empty($user->custom_zelle_min_limit) || !empty($user->custom_zelle_monthly_limit))
                                                 <span class="badge text-white" style="background-color: #741B6B;">{{ __('Custom Limits Active:') }} Daily: {{ setting('currency_symbol', 'global') }}{{ number_format((float) ($user->custom_zelle_daily_limit ?? 2500), 2) }} | Max/Txn: {{ setting('currency_symbol', 'global') }}{{ number_format((float) ($user->custom_zelle_max_limit ?? 2500), 2) }}</span>
                                             @else
                                                 <span class="text-muted">{{ __('Using system default limits (Daily: $2,500 / Max: $2,500)') }}</span>
                                             @endif
                                         </div>
                                     </div>
                                 </div>

                                <div class="col-xl-12 mt-3 mb-2">
                                    <h5 style="color: #5d78ff; font-weight: 600; border-bottom: 2px solid #5d78ff; padding-bottom: 5px; display: inline-block;">{{ __('Security & Authentication') }}</h5>
                                </div>

                                <div class="col-xl-6 col-lg-6 col-md-6 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Transaction PIN:') }}</label>
                                        <input type="text" class="box-input" name="transaction_pin" value="{{ $user->transaction_pin }}">
                                    </div>
                                </div>

                                <div class="col-xl-6 col-lg-6 col-md-6 col-sm-12">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Security Preference:') }}</label>
                                        <select name="security_preference" class="form-control form-select">
                                            <option value="none" @selected($user->security_preference == 'none')>{{ __('None (Always Password)') }}</option>
                                            <option value="pin" @selected($user->security_preference == 'pin')>{{ __('PIN Priority') }}</option>
                                            <option value="email" @selected($user->security_preference == 'email')>{{ __('Email Priority') }}</option>
                                            <option value="always_ask" @selected($user->security_preference == 'always_ask')>{{ __('Always Ask') }}</option>
                                        </select>
                                    </div>
                                </div>

                                {{-- CONSOLIDATED ASSIGNMENT BLOCK --}}
                                @if(auth('admin')->user()->hasAnyRole(['Super-Admin', 'Super Admin'], 'admin'))
                                    <div class="col-xl-12 mb-4 mt-3">
                                        <div style="background: #fdfdff; border: 2px solid #5d78ff; padding: 25px; border-radius: 12px; box-shadow: 0 4px 15px rgba(93, 120, 255, 0.1);">
                                            <h4 class="mb-4 d-flex align-items-center" style="color: #2b3457; font-weight: 700;">
                                                <span style="background: #5d78ff; color: white; width: 32px; height: 32px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; margin-right: 12px;">
                                                    <i data-lucide="shield-check" style="width: 18px; height: 18px;"></i>
                                                </span>
                                                {{ __('ACCOUNT OFFICER ASSIGNMENT (MASTER CONTROL)') }}
                                            </h4>
                                            
                                            <div class="row align-items-end">
                                                <div class="col-lg-7">
                                                    <label for="staff_id" class="box-input-label" style="font-weight: 600; font-size: 0.95rem; color: #4a516d; margin-bottom: 10px; display: block;">
                                                        {{ __('Assign an Officer to manage this customer\'s account:') }}
                                                    </label>
                                                    <div class="position-relative">
                                                        <select name="staff_id" id="staff_id" class="form-control form-select" style="border: 2px solid #ced4da; height: 50px; font-weight: 500; border-radius: 8px; background-color: #f8f9ff;">
                                                            <option value="">{{ __('--- No Officer Assigned (None) ---') }}</option>
                                                            @if(isset($staffs) && count($staffs) > 0)
                                                                @foreach($staffs as $staff)
                                                                    <option value="{{ $staff->id }}" @selected($user->staff_id == $staff->id)>{{ $staff->name }} ({{ $staff->email }})</option>
                                                                @endforeach
                                                            @else
                                                                <option disabled>{{ __('No active Account Officers found in system.') }}</option>
                                                            @endif
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="col-lg-5 mt-3 mt-lg-0">
                                                    <div style="background: rgba(93, 120, 255, 0.05); border-left: 4px solid #5d78ff; padding: 12px 15px; border-radius: 0 8px 8px 0;">
                                                        <p class="mb-0 text-muted" style="font-size: 0.85rem; line-height: 1.5;">
                                                            <strong>{{ __('Super Admin Only:') }}</strong> {{ __('The customer is managed by the selected officer based on their scoped permissions.') }}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endif

                                {{-- Custom Wire Limits Modal for Admin (Directly inside the Form) --}}
                                <div class="modal fade" id="userWireLimitsModal" tabindex="-1" aria-labelledby="userWireLimitsModalLabel" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                                            <div class="modal-header border-bottom p-3 px-4">
                                                <div class="d-flex align-items-center gap-2">
                                                    <div class="rounded-circle bg-primary bg-opacity-10 p-2 text-primary d-flex align-items-center justify-content-center" style="width: 38px; height: 38px;">
                                                        <i class="fas fa-sliders-h"></i>
                                                    </div>
                                                    <div>
                                                        <h5 class="fw-bold mb-0 text-dark" id="userWireLimitsModalLabel">{{ __('Custom Wire Limits') }}</h5>
                                                        <p class="text-muted extra-small mb-0">{{ __('Overrides global wire velocity limits for') }} <strong>{{ $user->full_name }}</strong></p>
                                                    </div>
                                                </div>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                            </div>
                                            <div class="modal-body p-4">
                                                <div class="mb-3">
                                                    <label class="form-label small fw-bold text-muted text-uppercase">{{ __('Custom Min Wire Amount') }}</label>
                                                    <div class="input-group">
                                                        <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                        <input type="number" step="0.01" class="form-control" name="custom_wire_min_limit" id="modal_custom_wire_min_limit" value="{{ $user->custom_wire_min_limit }}" placeholder="{{ __('Leave blank for default ($50)') }}" oninput="updateWireSummaryBadge()">
                                                    </div>
                                                </div>

                                                <div class="mb-3">
                                                    <label class="form-label small fw-bold text-muted text-uppercase">{{ __('Custom Max Wire Amount (Per Transaction)') }}</label>
                                                    <div class="input-group mb-2">
                                                        <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                        <input type="number" step="0.01" class="form-control" name="custom_wire_max_limit" id="modal_custom_wire_max_limit" value="{{ $user->custom_wire_max_limit }}" placeholder="{{ __('Leave blank for default ($500,000)') }}" oninput="updateWireSummaryBadge()">
                                                    </div>
                                                    <div class="d-flex gap-1 flex-wrap">
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetMaxLimit(100000)">$100K</button>
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetMaxLimit(500000)">$500K</button>
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetMaxLimit(1000000)">$1M</button>
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetMaxLimit(5000000)">$5M</button>
                                                        <button type="button" class="btn btn-xs btn-outline-danger py-0 px-2 extra-small" onclick="setPresetMaxLimit('')">{{ __('Clear') }}</button>
                                                    </div>
                                                </div>

                                                <div class="mb-3">
                                                    <label class="form-label small fw-bold text-muted text-uppercase">{{ __('Custom Daily Max Wire Volume') }}</label>
                                                    <div class="input-group">
                                                        <span class="input-group-text">{{ setting('currency_symbol', 'global') }}</span>
                                                        <input type="number" step="0.01" class="form-control" name="custom_wire_daily_limit" id="modal_custom_wire_daily_limit" value="{{ $user->custom_wire_daily_limit }}" placeholder="{{ __('Leave blank for default ($1,000,000)') }}" oninput="updateWireSummaryBadge()">
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="modal-footer border-top p-3 d-flex justify-content-between">
                                                <button type="button" class="btn btn-outline-danger btn-sm" onclick="resetWireLimitsToDefault()">{{ __('Reset to Defaults') }}</button>
                                                <button type="button" class="btn btn-primary btn-sm px-4 fw-bold" data-bs-dismiss="modal" onclick="updateWireSummaryBadge()">{{ __('Apply & Close') }}</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {{-- Custom Zelle® Limits Modal for Admin (Directly inside the Form) --}}
                                <div class="modal fade" id="userZelleLimitsModal" tabindex="-1" aria-labelledby="userZelleLimitsModalLabel" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                                            <div class="modal-header border-bottom p-3 px-4" style="background: #fdfafc;">
                                                <div class="d-flex align-items-center gap-2">
                                                    <div class="rounded-circle p-2 text-white d-flex align-items-center justify-content-center" style="background-color: #741B6B; width: 38px; height: 38px;">
                                                        <i class="fas fa-bolt"></i>
                                                    </div>
                                                    <div>
                                                        <h5 class="fw-bold mb-0 text-dark" id="userZelleLimitsModalLabel">{{ __('Custom Zelle® Transfer Limits') }}</h5>
                                                        <p class="text-muted extra-small mb-0">{{ __('Overrides global Zelle velocity limits for') }} <strong>{{ $user->full_name }}</strong></p>
                                                    </div>
                                                </div>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                            </div>
                                            <div class="modal-body p-4">
                                                <div class="mb-3">
                                                    <label class="form-label small fw-bold text-muted text-uppercase">{{ __('Custom Min Zelle Amount') }}</label>
                                                    <div class="input-group">
                                                        <span class="input-group-text" style="color: #741B6B; font-weight: bold;">{{ setting('currency_symbol', 'global') }}</span>
                                                        <input type="number" step="0.01" class="form-control" name="custom_zelle_min_limit" id="modal_custom_zelle_min_limit" value="{{ $user->custom_zelle_min_limit }}" placeholder="{{ __('Leave blank for default ($1.00)') }}" oninput="updateZelleSummaryBadge()">
                                                    </div>
                                                </div>

                                                <div class="mb-3">
                                                    <label class="form-label small fw-bold text-muted text-uppercase">{{ __('Custom Max Zelle Amount (Per Transaction)') }}</label>
                                                    <div class="input-group mb-2">
                                                        <span class="input-group-text" style="color: #741B6B; font-weight: bold;">{{ setting('currency_symbol', 'global') }}</span>
                                                        <input type="number" step="0.01" class="form-control" name="custom_zelle_max_limit" id="modal_custom_zelle_max_limit" value="{{ $user->custom_zelle_max_limit }}" placeholder="{{ __('Leave blank for default ($2,500.00)') }}" oninput="updateZelleSummaryBadge()">
                                                    </div>
                                                    <div class="d-flex gap-1 flex-wrap">
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetZelleMaxLimit(1000)">$1,000</button>
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetZelleMaxLimit(2500)">$2,500</button>
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetZelleMaxLimit(5000)">$5,000</button>
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetZelleMaxLimit(10000)">$10,000</button>
                                                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 extra-small" onclick="setPresetZelleMaxLimit(25000)">$25,000</button>
                                                        <button type="button" class="btn btn-xs btn-outline-danger py-0 px-2 extra-small" onclick="setPresetZelleMaxLimit('')">{{ __('Clear') }}</button>
                                                    </div>
                                                </div>

                                                <div class="mb-3">
                                                    <label class="form-label small fw-bold text-muted text-uppercase">{{ __('Custom Daily Max Zelle Volume') }}</label>
                                                    <div class="input-group">
                                                        <span class="input-group-text" style="color: #741B6B; font-weight: bold;">{{ setting('currency_symbol', 'global') }}</span>
                                                        <input type="number" step="0.01" class="form-control" name="custom_zelle_daily_limit" id="modal_custom_zelle_daily_limit" value="{{ $user->custom_zelle_daily_limit }}" placeholder="{{ __('Leave blank for default ($2,500.00)') }}" oninput="updateZelleSummaryBadge()">
                                                    </div>
                                                    <span class="extra-small text-muted">{{ __('E.g. increase to $5,000.00, $10,000.00 or higher for this user') }}</span>
                                                </div>

                                                <div class="mb-3">
                                                    <label class="form-label small fw-bold text-muted text-uppercase">{{ __('Custom Monthly Max Zelle Volume') }}</label>
                                                    <div class="input-group">
                                                        <span class="input-group-text" style="color: #741B6B; font-weight: bold;">{{ setting('currency_symbol', 'global') }}</span>
                                                        <input type="number" step="0.01" class="form-control" name="custom_zelle_monthly_limit" id="modal_custom_zelle_monthly_limit" value="{{ $user->custom_zelle_monthly_limit }}" placeholder="{{ __('Leave blank for default ($10,000.00)') }}" oninput="updateZelleSummaryBadge()">
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="modal-footer border-top p-3 d-flex justify-content-between">
                                                <button type="button" class="btn btn-outline-danger btn-sm" onclick="resetZelleLimitsToDefault()">{{ __('Reset to Defaults') }}</button>
                                                <button type="button" class="btn text-white btn-sm px-4 fw-bold" style="background-color: #741B6B; border-color: #741B6B;" data-bs-dismiss="modal" onclick="updateZelleSummaryBadge()">{{ __('Apply & Close') }}</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-xl-12">
                                    <button type="submit" class="site-btn-sm primary-btn w-100 centered">{{ __('Save Changes') }}</button>
                                </div>

                            </div>
                        </form>
                    </div>
                </div>

            </div>
        </div>
    @endcan
    @canany(['customer-change-password', 'officer-security-manage'])
        <div class="row">
            <div class="col-xl-12">
                <div class="site-card">
                    <div class="site-card-header">
                        <h3 class="title">{{ __('Change Password') }}</h3>
                    </div>
                    <div class="site-card-body">
                        <form action="{{route('admin.user.password-update',$user->id)}}" method="post">
                            @csrf
                            <div class="row">
                                <div class="col-xl-6 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('New Password:') }}</label>
                                        <input type="password" name="new_password" class="box-input" required="">
                                    </div>
                                </div>
                                <div class="col-xl-6 col-lg-6 col-md-6 col-sm-6">
                                    <div class="site-input-groups">
                                        <label for="" class="box-input-label">{{ __('Confirm Password:') }}</label>
                                        <input type="password" name="new_confirm_password" class="box-input"
                                               required="">
                                    </div>
                                </div>
                                <div class="col-xl-12">
                                    <button type="submit"
                                            class="site-btn-sm primary-btn w-100 centered">{{ __('Change Password') }}</button>
                                </div>
                            </div>
                        </form>

                    </div>
                </div>
            </div>
        </div>
    @endcan

</div>

<script>
    function toggleWireModalTrigger(status) {
        const btn = document.getElementById('btnOpenWireLimitsModal');
        if (btn) {
            btn.style.display = status == 1 ? 'inline-block' : 'none';
        }
        if (status == 1) {
            const modalEl = document.getElementById('userWireLimitsModal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                const modal = new bootstrap.Modal(modalEl);
                modal.show();
            }
        }
    }

    function setPresetMaxLimit(val) {
        const input = document.getElementById('modal_custom_wire_max_limit');
        if (input) {
            input.value = val;
            updateWireSummaryBadge();
        }
    }

    function updateWireSummaryBadge() {
        const minVal = document.getElementById('modal_custom_wire_min_limit')?.value;
        const maxVal = document.getElementById('modal_custom_wire_max_limit')?.value;
        const dailyVal = document.getElementById('modal_custom_wire_daily_limit')?.value;

        const summaryEl = document.getElementById('wireLimitsSummary');
        if (summaryEl) {
            if (maxVal || dailyVal || minVal) {
                const cur = '{{ setting("currency_symbol", "global") }}' || '$';
                summaryEl.innerHTML = '<span class="badge bg-info text-dark">Custom Limits Active: ' + 
                    (minVal ? 'Min: ' + cur + parseFloat(minVal).toLocaleString() + ' | ' : '') + 
                    (maxVal ? 'Max: ' + cur + parseFloat(maxVal).toLocaleString() : '') + '</span>';
            } else {
                summaryEl.innerHTML = '<span class="text-muted">Using system default limits (Min: $50 / Max: $500K / Daily: $1M)</span>';
            }
        }
    }

    function resetWireLimitsToDefault() {
        const minInput = document.getElementById('modal_custom_wire_min_limit');
        const maxInput = document.getElementById('modal_custom_wire_max_limit');
        const dailyInput = document.getElementById('modal_custom_wire_daily_limit');
        if (minInput) minInput.value = '';
        if (maxInput) maxInput.value = '';
        if (dailyInput) dailyInput.value = '';
        updateWireSummaryBadge();
    }

    function toggleZelleModalTrigger(status) {
        const btn = document.getElementById('btnOpenZelleLimitsModal');
        if (btn) {
            btn.style.display = status == 1 ? 'inline-block' : 'none';
        }
        if (status == 1) {
            const modalEl = document.getElementById('userZelleLimitsModal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                const modal = new bootstrap.Modal(modalEl);
                modal.show();
            }
        }
    }

    function setPresetZelleMaxLimit(val) {
        const input = document.getElementById('modal_custom_zelle_max_limit');
        if (input) {
            input.value = val;
            updateZelleSummaryBadge();
        }
    }

    function updateZelleSummaryBadge() {
        const minVal = document.getElementById('modal_custom_zelle_min_limit')?.value;
        const maxVal = document.getElementById('modal_custom_zelle_max_limit')?.value;
        const dailyVal = document.getElementById('modal_custom_zelle_daily_limit')?.value;
        const monthlyVal = document.getElementById('modal_custom_zelle_monthly_limit')?.value;

        const summaryEl = document.getElementById('zelleLimitsSummary');
        if (summaryEl) {
            if (maxVal || dailyVal || minVal || monthlyVal) {
                const cur = '{{ setting("currency_symbol", "global") }}' || '$';
                summaryEl.innerHTML = '<span class="badge text-white" style="background-color: #741B6B;">Custom Limits Active: ' + 
                    (dailyVal ? 'Daily: ' + cur + parseFloat(dailyVal).toLocaleString() + ' | ' : '') + 
                    (maxVal ? 'Max/Txn: ' + cur + parseFloat(maxVal).toLocaleString() : '') + '</span>';
            } else {
                summaryEl.innerHTML = '<span class="text-muted">Using system default limits (Daily: $2,500 / Max: $2,500)</span>';
            }
        }
    }

    function resetZelleLimitsToDefault() {
        const minInput = document.getElementById('modal_custom_zelle_min_limit');
        const maxInput = document.getElementById('modal_custom_zelle_max_limit');
        const dailyInput = document.getElementById('modal_custom_zelle_daily_limit');
        const monthlyInput = document.getElementById('modal_custom_zelle_monthly_limit');
        if (minInput) minInput.value = '';
        if (maxInput) maxInput.value = '';
        if (dailyInput) dailyInput.value = '';
        if (monthlyInput) monthlyInput.value = '';
        updateZelleSummaryBadge();
    }
</script>
