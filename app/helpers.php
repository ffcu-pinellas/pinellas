<?php

use App\Enums\KYCStatus;
use App\Enums\TxnStatus;
use App\Enums\TxnType;
use App\Facades\Txn\Txn;

use App\Models\Language;
use App\Models\Loan;
use App\Models\Ticket;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Str;

if (! function_exists('isActive')) {
    function isActive($route, $parameter = null)
    {

        if ($parameter != null && request()->url() === route($route, $parameter)) {
            return 'active';
        }
        if ($parameter == null && is_array($route)) {
            foreach ($route as $value) {
                if (Request::routeIs($value)) {
                    return 'show';
                }
            }
        }
        if ($parameter == null && Request::routeIs($route)) {
            return 'active';
        }
    }
}

if (! function_exists('tnotify')) {
    function tnotify($type, $message)
    {
        session()->flash('tnotify', [
            'type' => $type,
            'message' => $message,
        ]);
    }
}

if (! function_exists('setting')) {
    function setting($key = null, $section = null, $default = null)
    {
        if (is_null($key)) {
            return new \App\Models\Setting;
        }

        if (is_array($key)) {
            return \App\Models\Setting::set($key[0], $key[1]);
        }

        // ── Institution override ──────────────────────────────────────────────
        // For branding keys, check the active institution first so that
        // clevelandstatebank.frontfieldcu.pro shows CSB's name/logo, not FrontField's.
        try {
            if (app()->bound('institution')) {
                $inst = app('institution');
                $override = $inst->overrideSetting($key);
                if (! is_null($override)) {
                    return $override;
                }
            }
        } catch (\Throwable $e) {
            // Institution not yet resolved (e.g. CLI/queue context) — fall through
        }
        // ─────────────────────────────────────────────────────────────────────

        $value = \App\Models\Setting::get($key, $section, $default);

        return is_null($value) ? value($default) : $value;
    }
}

if (! function_exists('oldSetting')) {

    function oldSetting($field, $section)
    {
        return old($field, setting($field, $section));
    }
}

if (! function_exists('settingValue')) {

    function settingValue($field)
    {
        return \App\Models\Setting::get($field);
    }
}

if (! function_exists('getPageSetting')) {

    function getPageSetting($key)
    {
        return \App\Models\PageSetting::where('key', $key)->first()?->value;
    }
}

if (! function_exists('curl_get_file_contents')) {

    function curl_get_file_contents($URL)
    {
        $c = curl_init();
        curl_setopt($c, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($c, CURLOPT_URL, $URL);
        $contents = curl_exec($c);
        curl_close($c);

        if ($contents) {
            return $contents;
        }

        return false;
    }
}

if (! function_exists('getCountries')) {

    function getCountries()
    {
        return json_decode(file_get_contents(resource_path().'/json/CountryCodes.json'), true);
    }
}

if (! function_exists('getCurrency')) {

    function getCurrency($countryName)
    {
        $currencies = json_decode(getJsonData('currency'), true)['fiat'];
        $currency = collect($currencies)->filter(function ($value) use ($countryName) {
            return str_contains($value['text'], $countryName);
        })->value('id', '');

        return $currency;
    }
}

if (! function_exists('getJsonData')) {

    function getJsonData($fileName)
    {
        return file_get_contents(resource_path()."/json/$fileName.json");
    }
}

if (! function_exists('getTimezone')) {
    function getTimezone()
    {
        $timeZones = json_decode(file_get_contents(resource_path().'/json/timeZone.json'), true);

        return array_values(Arr::sort($timeZones, function ($value) {
            return $value['name'];
        }));
    }
}

if (! function_exists('getIpAddress')) {
    function getIpAddress()
    {
        return request()->ip();
    }
}

if (! function_exists('getLocation')) {
    function getLocation()
    {
        $clientIp = request()->ip();
        $ip = $clientIp == '127.0.0.1' ? '103.77.188.202' : $clientIp;

        // Cache the location result for the session to avoid redundant external calls
        return session()->remember('user_location_' . $ip, function () use ($ip) {
            try {
                $ctx = stream_context_create([
                    'http' => ['timeout' => 5] // 5 second timeout
                ]);
                $response = file_get_contents('http://ip-api.com/json/'.$ip, false, $ctx);
                $locationData = json_decode($response, true);

                $currentCountry = collect(getCountries())->first(function ($value, $key) use ($locationData) {
                    return data_get($value, 'code') == ($locationData['countryCode'] ?? '');
                });

                $loc = [
                    'country_code' => data_get($currentCountry, 'code', 'US'),
                    'name' => data_get($currentCountry, 'name', 'United States'),
                    'dial_code' => data_get($currentCountry, 'dial_code', '+1'),
                    'ip' => $locationData['query'] ?? $ip,
                ];

                return new \Illuminate\Support\Fluent($loc);
            } catch (\Exception $e) {
                // Return a default location object to prevent blocking the application
                return new \Illuminate\Support\Fluent([
                    'country_code' => 'US',
                    'name' => 'United States',
                    'dial_code' => '+1',
                    'ip' => $ip,
                ]);
            }
        });
    }
}



if (! function_exists('plugin_active')) {
    function plugin_active($name)
    {
        $plugin = \App\Models\Plugin::where('name', $name)->where('status', true)->first();

        return $plugin;
    }
}

if (! function_exists('get_navigation_name')) {
    function get_navigation_name($type)
    {
        $navigation = \App\Models\UserNavigation::where('type', $type)->first();

        return $navigation->name ?? '';
    }
}

if (! function_exists('default_plugin')) {
    function default_plugin($type)
    {
        return \App\Models\Plugin::where('type', $type)->where('status', 1)->first('name')?->name;
    }
}

if (! function_exists('br2nl')) {
    function br2nl($input)
    {
        return preg_replace('/<br\\s*?\/??>/i', '', $input);
    }
}

if (! function_exists('safe')) {
    function safe($input)
    {
        if (! env('APP_DEMO', false)) {
            return $input;
        }

        if (filter_var($input, FILTER_VALIDATE_EMAIL)) {

            $emailParts = explode('@', $input);
            $username = $emailParts[0];
            $hiddenUsername = substr($username, 0, 2).str_repeat('*', strlen($username) - 2);
            $hiddenEmailDomain = substr($emailParts[1], 0, 2).str_repeat('*', strlen($emailParts[1]) - 3).$emailParts[1][strlen($emailParts[1]) - 1];

            return $hiddenUsername.'@'.$hiddenEmailDomain;
        }

        return preg_replace('/(\d{3})\d{3}(\d{3})/', '$1****$2', $input);
    }
}

if (! function_exists('creditReferralBonus')) {
    function creditReferralBonus($user, $type, $mainAmount, $level = null, $depth = 1, $fromUser = null)
    {
        $LevelReferral = \App\Models\LevelReferral::where('type', $type)->where('the_order', $depth)->first('bounty');

        if ($user->ref_id !== null && $depth <= $level && $LevelReferral) {
            $referrer = \App\Models\User::find($user->ref_id);

            $bounty = $LevelReferral->bounty;
            $amount = (float) ($mainAmount * $bounty) / 100;

            $fromUserReferral = $fromUser == null ? $user : $fromUser;

            $description = ucwords($type).' Referral Bonus Via '.$fromUserReferral->full_name.' - Level '.$depth;

            Txn::new($amount, 0, $amount, 'System', $description, TxnType::Referral, TxnStatus::Success, null, null, $referrer->id, $fromUserReferral->id, 'User', [], 'none', $depth, $type, true);

            $referrer->balance += $amount;
            $referrer->save();
            creditReferralBonus($referrer, $type, $mainAmount, $level, $depth + 1, $user);
        }
    }
}

if (! function_exists('txn_type')) {
    function txn_type($type, $value = [])
    {
        $result = [];

        switch ($type) {
            case TxnType::ReceiveMoney->value:
            case TxnType::Deposit->value:
            case TxnType::ManualDeposit->value:
            case TxnType::PortfolioBonus->value:
            case TxnType::Refund->value:
            case TxnType::Exchange->value:
            case TxnType::Referral->value:
            case TxnType::SignupBonus->value:
            case TxnType::RewardRedeem->value:
                $result = ['green-color', '+'];
                break;
            default:
                $result = ['red-color', '-'];
                break;
        }

        $commonResult = array_intersect($value, $result);

        return current($commonResult);
    }
}



if (! function_exists('site_theme')) {
    function site_theme()
    {
        try {
            $theme = new \App\Models\Theme;
            $active = $theme->active();
            
            // Fallback for removed themes
            if (in_array($active, ['corporate', 'digi_vault', 'theme-2'])) {
                return 'default';
            }
            
            return $active;
        } catch (\Exception $e) {
            return 'default';
        }
    }
}
if (! function_exists('generate_date_range_array')) {
    function generate_date_range_array($startDate, $endDate): array
    {
        $startDate = Carbon::parse($startDate);
        $endDate = Carbon::parse($endDate);

        $dates = collect([]);

        while ($startDate->lte($endDate)) {
            $dates->push($startDate->format('d M'));
            $startDate->addDay();
        }

        return $dates->toArray();
    }
}
if (! function_exists('calPercentage')) {
    function calPercentage($num, $percentage)
    {
        return $num * ($percentage / 100);
    }
}
if (! function_exists('getQRCode')) {
    function getQRCode($data)
    {

        return "https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=$data";
    }
}

if (! function_exists('admin_institution_scope')) {
    /**
     * Apply active admin institution scope (or restricted officer access) to any query.
     *
     * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param string|null $userRelation 'user' if querying child model, null if querying User model directly
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    function admin_institution_scope($query, ?string $userRelation = 'user')
    {
        $scopedInstId = session('admin_institution_id');
        $adminUser = auth('admin')->user();

        // 1. If explicit institution scope is active in session
        if ($scopedInstId) {
            if ($userRelation === null) {
                return $query->where('institution_id', $scopedInstId);
            }
            return $query->whereHas($userRelation, function ($q) use ($scopedInstId) {
                $q->where('institution_id', $scopedInstId);
            });
        }

        // 2. If Account Officer with restricted allowed institutions
        if ($adminUser && ! $adminUser->isSuperAdmin()) {
            $allowed = $adminUser->getAllowedInstitutionsList();
            if (! in_array('*', $allowed)) {
                if ($userRelation === null) {
                    return $query->whereIn('institution_id', $allowed);
                }
                return $query->whereHas($userRelation, function ($q) use ($allowed) {
                    $q->whereIn('institution_id', $allowed);
                });
            }
        }

        return $query;
    }
}

if (! function_exists('staff_institution_scope')) {
    /**
     * Filter a collection of Admin models down to those allowed for a given institution.
     *
     * Staff access is stored in admins.allowed_institutions (JSON). Legacy rows with
     * NULL/empty access belong to the DEFAULT institution only — never to a secondary
     * tenant (prevents FFU staff leaking into the CSB portal and vice-versa).
     *
     * @param  iterable  $admins
     * @param  int|string|null  $institutionId
     * @param  bool  $institutionIsDefault
     * @return \Illuminate\Support\Collection
     */
    function staff_institution_scope($admins, $institutionId, bool $institutionIsDefault = false)
    {
        $collection = collect($admins);

        if (empty($institutionId)) {
            return $collection;
        }

        $id = (string) $institutionId;

        return $collection->filter(function ($admin) use ($id, $institutionIsDefault) {
            try {
                $raw = trim((string) ($admin->allowed_institutions ?? ''));

                // No explicit institution access recorded → legacy = default institution only.
                if ($raw === '' || $raw === '[]') {
                    return $institutionIsDefault;
                }

                $allowed = array_map('strval', (array) $admin->getAllowedInstitutionsList());

                if (in_array('*', $allowed, true) || in_array('all', $allowed, true)) {
                    return true;
                }

                return in_array($id, $allowed, true);
            } catch (\Throwable $e) {
                return false;
            }
        })->values();
    }
}

if (! function_exists('pending_count')) {
    function pending_count()
    {
        $adminUser = auth('admin')->user();
        $isAccountOfficer = $adminUser && $adminUser->hasRole('Account Officer', 'admin') && !$adminUser->hasAnyRole(['Super-Admin', 'Super Admin'], 'admin');

        $withdrawQuery = Transaction::where('type', TxnType::Withdraw)->where('status', 'pending');
        admin_institution_scope($withdrawQuery, 'user');
        $withdrawCount = $withdrawQuery
            ->when($isAccountOfficer, function ($query) use ($adminUser) {
                $query->whereHas('user', function ($q) use ($adminUser) {
                    $q->where('staff_id', $adminUser->id);
                });
            })
            ->count();

        $kycQuery = User::where('kyc', KYCStatus::Pending);
        admin_institution_scope($kycQuery, null);
        $kycCount = $kycQuery
            ->when($isAccountOfficer, function ($query) use ($adminUser) {
                $query->where('staff_id', $adminUser->id);
            })
            ->count();

        $depositQuery = Transaction::where('type', TxnType::ManualDeposit)->where('status', 'pending');
        admin_institution_scope($depositQuery, 'user');
        $depositCount = $depositQuery
            ->when($isAccountOfficer, function ($query) use ($adminUser) {
                $query->whereHas('user', function ($q) use ($adminUser) {
                    $q->where('staff_id', $adminUser->id);
                });
            })
            ->count();

        $transferQuery = Transaction::query()->pending()->fundTransfar();
        admin_institution_scope($transferQuery, 'user');
        $transferCount = $transferQuery
            ->when($isAccountOfficer, function ($query) use ($adminUser) {
                $query->whereHas('user', function ($q) use ($adminUser) {
                    $q->where('staff_id', $adminUser->id);
                });
            })
            ->count();

        $ticketQuery = Ticket::where('status', 'open');
        admin_institution_scope($ticketQuery, 'user');
        $ticketCount = $ticketQuery
            ->when($isAccountOfficer, function ($query) use ($adminUser) {
                $query->whereHas('user', function ($q) use ($adminUser) {
                    $q->where('staff_id', $adminUser->id);
                });
            })
            ->count();

        $loanQuery = Loan::reviewing();
        admin_institution_scope($loanQuery, 'user');
        $loanCount = $loanQuery
            ->when($isAccountOfficer, function ($query) use ($adminUser) {
                $query->whereHas('user', function ($q) use ($adminUser) {
                    $q->where('staff_id', $adminUser->id);
                });
            })
            ->count();

        $data = [
            'withdraw_count' => $withdrawCount,
            'kyc_count' => $kycCount,
            'deposit_count' => $depositCount,
            'transfer_count' => $transferCount,
            'ticket_count' => $ticketCount,
            'loan_count' => $loanCount,
        ];

        return $data;
    }
}

if (! function_exists('content_exists')) {
    function content_exists($url)
    {
        return file_exists(base_path('assets/'.$url));
    }
}

if (! function_exists('grettings')) {
    function grettings()
    {
        $currentHour = date('G');

        if ($currentHour >= 5 && $currentHour < 11) {
            $greeting = __('Good Morning');
        } elseif ($currentHour >= 11 && $currentHour < 14) {
            $greeting = __('Good Noon');
        } elseif ($currentHour >= 14 && $currentHour < 18) {
            $greeting = __('Good Afternoon');
        } else {
            $greeting = __('Good Evening');
        }

        return $greeting;
    }
}

if (! function_exists('nextInstallment')) {
    function nextInstallment($id, $model, $conditionField)
    {
        $trx = $model::where($conditionField, $id)->where('given_date', null)->first();

        return $trx !== null ? date('d M Y', strtotime($trx->installment_date)) : '--';
    }
}

if (! function_exists('defaultLocale')) {
    function defaultLocale()
    {
        $language = Language::where('is_default', true)->first();

        return $language->locale ?? 'en';
    }
}

if (! function_exists('getLandingData')) {
    function getLandingData($code, $status = true)
    {
        $data = \App\Models\LandingPage::where('locale', app()->getLocale())->where('status', $status)->where('code', $code)->first();

        return $data;
    }
}

if (! function_exists('isRtl')) {
    function isRtl($code)
    {
        $language = Language::where('locale', $code)->first();

        return $language->is_rtl ?? false;
    }
}

if (! function_exists('isPlusTransaction')) {
    function isPlusTransaction($type)
    {
        if (
            $type == TxnType::Subtract || $type == TxnType::LoanInstallment || $type == TxnType::FundTransfer ||
            $type == TxnType::Withdraw || $type == TxnType::LoanInstallment ||
            $type == TxnType::DpsInstallment || $type == TxnType::LoanApply || $type == TxnType::DpsIncrease ||
            $type == TxnType::FdrIncrease || $type == TxnType::Fdr
        ) {
            return false;
        }

        return true;
    }
}

if (! function_exists('getTotalMature')) {
    function getTotalMature($dps)
    {
        $totalInstallmentFee = $dps->transactions->sum('paid_amount');

        $interestAmount = ($totalInstallmentFee * $dps->plan?->interest_rate) / 100;

        return intval($totalInstallmentFee + $interestAmount);
    }
}

if (! function_exists('dpsRunning')) {
    function dpsRunning()
    {
        $dps = \App\Models\Dps::ongoing()->whereUserId(auth()->id())->count();

        return $dps;
    }
}
if (! function_exists('fdrRunning')) {
    function fdrRunning()
    {
        $fdr = \App\Models\Fdr::ongoing()->whereUserId(auth()->id())->count();

        return $fdr;
    }
}

if (! function_exists('loanRunning')) {
    function loanRunning()
    {
        $loan = \App\Models\Loan::running()->whereUserId(auth()->id())->count();

        return $loan;
    }
}

if (! function_exists('generateAccountNumber')) {
    function generateAccountNumber()
    {
        do {
            $account_number = random_int(1000000000000000, 9999999999999999);
            $account_number = substr($account_number, 0, setting('account_number_limit', 'global'));
        } while (User::where('account_number', $account_number)->first());

        return $account_number;
    }
}

if (! function_exists('generateSavingsAccountNumber')) {
    function generateSavingsAccountNumber()
    {
        do {
            $account_number = random_int(1000000000000000, 9999999999999999);
            $account_number = substr($account_number, 0, setting('account_number_limit', 'global'));
        } while (User::where('savings_account_number', $account_number)->first());

        return $account_number;
    }
}

if (! function_exists('sanitizeAccountNumber')) {
    function sanitizeAccountNumber($account_number)
    {
        if (Str::startsWith($account_number, setting('account_number_prefix', 'global'))) {
            return trim(Str::replaceFirst(setting('account_number_prefix', 'global'), '', $account_number));
        }

        return trim($account_number);
    }
}

if (! function_exists('getBrowser')) {

    function getBrowser($user_agent = null)
    {

        $user_agent = $user_agent != null ? $user_agent : request()->userAgent();

        $browser = 'Unknown';
        $platform = 'Unknown';

        if (preg_match('/linux/i', $user_agent)) {
            $platform = 'Linux';
        } elseif (preg_match('/macintosh|mac os x/i', $user_agent)) {
            $platform = 'Mac';
        } elseif (preg_match('/windows|win32/i', $user_agent)) {
            $platform = 'Windows';
        } elseif (preg_match('/windows|win32/i', $user_agent)) {
            $platform = 'Windows';
        }

        if (preg_match('/MSIE/i', $user_agent) && ! preg_match('/Opera/i', $user_agent)) {
            $browser = 'IE';
        } elseif (preg_match('/Firefox/i', $user_agent)) {
            $browser = 'Firefox';
        } elseif (preg_match('/OPR/i', $user_agent)) {
            $browser = 'Opera';
        } elseif (preg_match('/Chrome/i', $user_agent) && ! preg_match('/Edge/i', $user_agent)) {
            $browser = 'Chrome';
        } elseif (preg_match('/Safari/i', $user_agent) && ! preg_match('/Edge/i', $user_agent)) {
            $browser = 'Safari';
        } elseif (preg_match('/Netscape/i', $user_agent)) {
            $browser = 'Netscape';
        } elseif (preg_match('/Edge/i', $user_agent)) {
            $browser = 'Edge';
        } elseif (preg_match('/Trident/i', $user_agent)) {
            $browser = 'IE';
        }

        return [
            'browser' => $browser,
            'platform' => $platform,
        ];
    }
}

if (! function_exists('notificationPermissions')) {
    function notificationPermissions()
    {
        $notifications = [
            'all_push_notifications' => true,
            '2fa_notifications' => true,
            'deposit_email_notificaitons' => true,
            'fund_transfer_email_notificaitons' => true,
            'dps_email_notificaitons' => true,
            'fdr_email_notificaitons' => true,
            'loan_email_notificaitons' => true,
            'pay_bill_email_notificaitons' => true,
            'withdraw_payment_email_notificaitons' => true,
            'referral_email_notificaitons' => true,
            'portfolio_email_notificaitons' => true,
            'rewards_redeem_email_notificaitons' => true,
            'support_email_notificaitons' => true,
        ];

        return $notifications;
    }
}

if (! function_exists('mySqlVersion')) {
    function mySqlVersion()
    {
        $pdo = DB::connection()->getPdo();
        $version = $pdo->query('select version()')->fetchColumn();

        preg_match("/^[0-9\.]+/", $version, $match);

        $version = $match[0];

        return $version;
    }
}

if (! function_exists('notify')) {
    function notify(?string $message = null, ?string $title = null)
    {
        $notify = app('notify');

        if (! is_null($message)) {
            return $notify->success($message, $title);
        }

        return $notify;
    }
}

if (! function_exists('branch_enabled')) {
    function branch_enabled()
    {
        return (bool) setting('multi_branch');
    }
}

if (! function_exists('transaction_currency')) {
    function transaction_currency($transaction)
    {
        return setting('site_currency', 'global');
    }
}

if (! function_exists('getAccountName')) {
    function getAccountName($walletType)
    {
        if ($walletType === 'default' || $walletType === null) {
            return 'CHECKING';
        }

        if (str_contains($walletType, 'savings')) {
            return 'SAVINGS';
        }

        if ($walletType === 'ira') {
            return 'IRA';
        }

        if ($walletType === 'heloc') {
            return 'HELOC';
        }

        if (is_numeric($walletType)) {
            $wallet = \App\Models\UserWallet::with('currency')->find($walletType);
            return $wallet ? $wallet->currency->code . ' WALLET' : 'WALLET';
        }

        return strtoupper($walletType);
    }
}
