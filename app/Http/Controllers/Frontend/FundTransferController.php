<?php

namespace App\Http\Controllers\Frontend;

use App\Models\User;
use App\Models\Admin;
use App\Enums\TxnType;
use App\Enums\TxnStatus;
use App\Facades\Txn\Txn;
use App\Models\Currency;
use App\Models\OthersBank;
use App\Enums\TransferType;
use App\Models\Beneficiary;
use App\Models\Transaction;
use App\Traits\ImageUpload;
use App\Traits\NotifyTrait;
use App\Models\WireTransfar;
use App\Models\ZelleSetting;
use App\Services\ZelleSettingAutoSync;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Services\CurrencyService;
use App\Services\TransferService;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use App\Mail\TransferPendingAdminMail;
use App\Services\WireTransferService;
use App\Http\Requests\TransferRequest;
use Illuminate\Support\Facades\Validator;

class FundTransferController extends Controller
{
    use ImageUpload, NotifyTrait;

    public function __construct(
        private TransferService $transferService,
        private WireTransferService $wireTransferService
    ) {}

    public function index($code = 'default')
    {
        if (! setting('transfer_status', 'permission') || ! Auth::user()->transfer_status) {
            notify()->error(__('Fund transfer currently unavailable!'), 'Error');

            return to_route('user.dashboard');
        } elseif (! setting('kyc_fund_transfer') && ! auth()->user()->kyc) {
            notify()->error(__('Please verify your KYC.'), 'Error');

            return to_route('user.dashboard');
        }

        $banks = OthersBank::active()->select('id', 'name')->get();
        $wallets = auth()->user()->wallets->load('currency');

        $currentInstitution = app()->bound('institution') ? app('institution') : null;
        if ($currentInstitution && ! $currentInstitution->is_default) {
            $customView = 'frontend::institution.' . $currentInstitution->slug . '_fund_transfer';
            if (view()->exists($customView)) {
                return view($customView, compact('banks', 'code', 'wallets', 'currentInstitution'));
            }
        }

        return view('frontend::fund_transfer.index', compact('banks', 'code', 'wallets'));
    }

    public function memberTransfer()
    {
        if (! setting('transfer_status', 'permission') || ! Auth::user()->transfer_status) {
            notify()->error(__('Fund transfer currently unavailable!'), 'Error');
            return to_route('user.dashboard');
        } elseif (! setting('kyc_fund_transfer') && ! auth()->user()->kyc) {
            notify()->error(__('Please verify your KYC.'), 'Error');
            return to_route('user.dashboard');
        }

        $banks = collect([]); // No banks needed for member transfer logic
        
        $wallets = auth()->user()->wallets->load('currency');
        $code = 'member';

        return view('frontend::fund_transfer.member', compact('banks', 'code', 'wallets'));
    }

    public function getBeneficiary(Request $request, $bankId)
    {
        $currencyCode = $request->get('currency_code', setting('site_currency', 'global'));
        if ($bankId != '0') {
            $beneficiaries = Beneficiary::own()->where('bank_id', $bankId)->get();
            $banksData = OthersBank::find($bankId);
            $minimumTransfer = CurrencyService::convert($banksData->minimum_transfer, setting('site_currency', 'global'), $currencyCode);
            $maximumTransfer = CurrencyService::convert($banksData->maximum_transfer, setting('site_currency', 'global'), $currencyCode);
            $banksData->minimum_transfer = $minimumTransfer;
            $banksData->maximum_transfer = $maximumTransfer;
            $charge = $banksData->charge_type === 'percentage' ? $banksData->charge : CurrencyService::convert($banksData->charge, setting('site_currency', 'global'), $currencyCode);
            $banksData->charge = $charge;
            // Ensure field_options is available as array/json
            // existing model has casts? No. But we can assume it's JSON string in DB.
        } else {
            $beneficiaries = Beneficiary::own()->whereNull('bank_id')->get();
            $banksData = [
                'minimum_transfer' => CurrencyService::convert(setting('min_fund_transfer', 'fee'), setting('site_currency', 'global'), $currencyCode),
                'maximum_transfer' => CurrencyService::convert(setting('max_fund_transfer', 'fee'), setting('site_currency', 'global'), $currencyCode),
                'charge_type' => setting('fund_transfer_charge_type', 'fee'),
                'charge' => setting('fund_transfer_charge_type', 'fee') === 'percentage' ? setting('fund_transfer_charge', 'fee') : CurrencyService::convert(setting('fund_transfer_charge', 'fee'), setting('site_currency', 'global'), $currencyCode),
            ];
        }

        return response()->json([
            'beneficiaries' => $beneficiaries,
            'banksData' => $banksData,
        ]);
    }

    public function transfer(TransferRequest $request)
    {
        if ($request->isMethod('get')) {
            return redirect()->route('user.fund_transfer.index');
        }

        try {
            $data = $request->validated();
            $user = auth()->user();

            // Account Restriction Check
            $walletType = $request->get('wallet_type', 'default');
            $restrictionKey = ($walletType === 'default') ? 'checking' : (($walletType === 'primary_savings') ? 'savings' : $walletType);
            if ($user->isRestricted($restrictionKey)) {
                 $errMsg = __('This account is currently restricted from performing transfers. Please contact support.');
                 if ($request->ajax() || $request->wantsJson()) {
                     return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                 }
                 notify()->error($errMsg);
                 return redirect()->back()->withInput();
            }
            
            // Security Gate Check — validate presence AND that the timestamp is still in the future (exempting self/internal transfers)
            if ($request->input('transfer_type') !== 'self') {
                $securityExpiry = session('security_verified_' . $user->id);
                $hasInputFlag = $request->input('security_verified') == '1';
                $isSessionValid = false;
                try {
                    if ($securityExpiry) {
                        $isSessionValid = ($securityExpiry instanceof \Carbon\Carbon) ? $securityExpiry->isFuture() : \Carbon\Carbon::parse($securityExpiry)->isFuture();
                    }
                } catch (\Throwable $t) {
                    $isSessionValid = false;
                }

                if (!$isSessionValid && !$hasInputFlag) {
                     session()->forget('security_verified_' . $user->id);
                     $errMsg = __('Security verification required to complete this transfer.');
                     if ($request->ajax() || $request->wantsJson()) {
                         return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                     }
                     notify()->error($errMsg);
                     return redirect()->back()->withInput();
                }
            }

            \Log::info("Frontend\FundTransferController::transfer Initiated", [
                'user_id' => $user->id,
                'transfer_type' => $data['transfer_type'] ?? 'unknown',
                'amount' => $data['amount'] ?? 'N/A',
                'wallet_type' => $request->get('wallet_type', 'default')
            ]);

            // 1. Resolve Transfer Type Logic
            if ($data['transfer_type'] === 'self') {
                $data['bank_id'] = 0; // Internal
                
                if ($data['to_wallet'] === 'primary_savings') {
                    $accountNumber = $user->savings_account_number ?: ($user->account_number ? $user->account_number . '-SAV' : 'SAV-' . $user->id);
                } elseif ($data['to_wallet'] === 'ira') {
                    $accountNumber = $user->ira_account_number ?: ($user->account_number ? $user->account_number . '-IRA' : 'IRA-' . $user->id);
                } elseif ($data['to_wallet'] === 'heloc') {
                    $accountNumber = $user->heloc_account_number ?: ($user->account_number ? $user->account_number . '-HELOC' : 'HELOC-' . $user->id);
                } elseif ($data['to_wallet'] === 'cc') {
                    $accountNumber = $user->cc_account_number ?: ($user->account_number ? $user->account_number . '-CC' : 'CC-' . $user->id);
                } elseif ($data['to_wallet'] === 'loan') {
                    $accountNumber = $user->loan_account_number ?: ($user->account_number ? $user->account_number . '-LOAN' : 'LOAN-' . $user->id);
                } else {
                     $accountNumber = $user->account_number ?: ('CHK-' . $user->id);
                }
                $data['manual_data']['account_number'] = $accountNumber;
                $data['manual_data']['account_name'] = $user->full_name;

                // Verify if target is restricted
                $targetType = ($data['transfer_type'] === 'self') ? $request->input('to_wallet', 'checking') : $request->input('target_account_type', 'checking');
                if ($targetType === 'default') $targetType = 'checking';
                if ($targetType === 'primary_savings') $targetType = 'savings';
                
                if ($user->isRestricted($targetType)) {
                    $errMsg = __('Your ' . $targetType . ' account is restricted and cannot receive funds.');
                    if ($request->ajax() || $request->wantsJson()) {
                        return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                    }
                    notify()->error($errMsg);
                    return redirect()->back()->withInput();
                }

        } elseif ($data['transfer_type'] === 'member') {
            $data['bank_id'] = 0; // Internal
            $identifier = $data['member_identifier'];
            $sanitizedIdentifier = sanitizeAccountNumber($identifier);
            
            // Find Receiver by Email, Checking, or Savings (scoped by institution)
            $receiverQuery = User::where(function($q) use ($identifier, $sanitizedIdentifier) {
                $q->where('email', $identifier)
                  ->orWhere('username', $identifier)
                  ->orWhere('account_number', $sanitizedIdentifier)
                  ->orWhere('savings_account_number', $sanitizedIdentifier);
            });
            if ($user && $user->institution_id) {
                $receiverQuery->where('institution_id', $user->institution_id);
            } else {
                $receiverQuery->whereNull('institution_id');
            }
            $receiver = $receiverQuery->first();

            if (!$receiver) {
                $errMsg = __('Member not found with that Email or Account Number.');
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                }
                notify()->error($errMsg);
                return redirect()->back()->withInput();
            }

            // Determine which account number to target
            $targetType = $request->input('target_account_type', 'checking');
            
            if ($targetType === 'savings' && $receiver->savings_account_number) {
                $data['manual_data']['account_number'] = $receiver->savings_account_number;
            } elseif ($targetType === 'ira' && $receiver->ira_account_number) {
                $data['manual_data']['account_number'] = $receiver->ira_account_number;
            } elseif ($targetType === 'heloc' && $receiver->heloc_account_number) {
                $data['manual_data']['account_number'] = $receiver->heloc_account_number;
            } elseif ($targetType === 'cc' && $receiver->cc_account_number) {
                $data['manual_data']['account_number'] = $receiver->cc_account_number;
            } elseif ($targetType === 'loan' && $receiver->loan_account_number) {
                $data['manual_data']['account_number'] = $receiver->loan_account_number;
            } elseif ($sanitizedIdentifier === $receiver->savings_account_number) {
                $data['manual_data']['account_number'] = $receiver->savings_account_number;
            } elseif ($sanitizedIdentifier === $receiver->ira_account_number) {
                $data['manual_data']['account_number'] = $receiver->ira_account_number;
            } elseif ($sanitizedIdentifier === $receiver->heloc_account_number) {
                $data['manual_data']['account_number'] = $receiver->heloc_account_number;
            } elseif ($sanitizedIdentifier === $receiver->cc_account_number) {
                $data['manual_data']['account_number'] = $receiver->cc_account_number;
            } elseif ($sanitizedIdentifier === $receiver->loan_account_number) {
                $data['manual_data']['account_number'] = $receiver->loan_account_number;
            } else {
                $data['manual_data']['account_number'] = $receiver->account_number;
            }
            
            // Verify if the target account is restricted
            if ($receiver->isRestricted($targetType)) {
                $errMsg = __('The recipient\'s ' . $targetType . ' account is currently restricted and cannot receive transfers.');
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                }
                notify()->error($errMsg);
                return redirect()->back()->withInput();
            }
            
            $data['manual_data']['account_name'] = $receiver->full_name;
        } 
        if ($data['transfer_type'] === 'external') {
            $routingNumber = preg_replace('/\D/', '', data_get($data, 'manual_data.routing_number', ''));
            $manualBankName = trim((string) (data_get($data, 'manual_data.bank_name')
                ?: data_get($data, 'manual_data.bank_name_manual')));

            if (strlen($routingNumber) !== 9) {
                $errMsg = __('Please enter the nine-digit ABA routing number for the receiving financial institution.');
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                }
                notify()->error($errMsg);
                return redirect()->back()->withInput();
            }

            if (! $this->isValidAbaRoutingNumber($routingNumber) && empty($manualBankName)) {
                $errMsg = __('The routing number entered could not be verified automatically. Please specify the financial institution name manually.');
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                }
                notify()->error($errMsg);
                return redirect()->back()->withInput();
            }

            $data['manual_data']['routing_number'] = $routingNumber;
            unset($data['manual_data']['bank_name_manual']);

            $resolvedBank = $this->resolveOrCreateOtherBank($routingNumber, $manualBankName);
            $data['bank_id'] = $resolvedBank->id;
            $data['manual_data']['bank_name'] = $resolvedBank->name;
        }

        $data['frequency'] = $request->input('frequency', 'once');
        $data['scheduled_at'] = $request->input('scheduled_at') ?? now();

        if ($data['frequency'] !== 'once') {
            // Handle Scheduling
                $scheduled = new \App\Models\ScheduledTransfer();
                $scheduled->user_id = $user->id;
                $scheduled->type = $data['bank_id'] == 0 ? 'member' : 'other';
                $scheduled->wallet_type = $request->wallet_type;
                $scheduled->amount = $data['amount'];
                $scheduled->currency = setting('site_currency', 'global');
                $scheduled->status = 'active';
                $scheduled->frequency = $data['frequency'];
                $scheduled->scheduled_at = $data['scheduled_at'];
                $scheduled->meta_data = [
                    'bank_id' => $data['bank_id'],
                    'beneficiary_id' => $data['beneficiary_id'] ?? null,
                    'manual_data' => $data['manual_data'] ?? [],
                    'purpose' => $request->purpose,
                    'transfer_type' => $data['transfer_type'] // Store this for context
                ];
                $scheduled->save();
                
                notify()->success(__('Transfer scheduled as ' . $data['frequency'] . ' successfully!'));
                return redirect()->route('user.fund_transfer.transfer.log');
            }

            $this->transferService->validate($user, $data, $request->get('wallet_type', 'default'));
            $responseData = $this->transferService->process($user, $data, $request->get('wallet_type', 'default'));
            
            // Release session file lock immediately so background pollers/requests are never blocked
            try {
                if (session()->isStarted()) {
                    session()->save();
                }
            } catch (\Throwable $se) {}

            $message = __('Fund Transfer Successful!');
            $data['purpose'] = $request->input('purpose');
            $data['wallet_type'] = $request->get('wallet_type', 'default');
            
            try {
                $this->notifyTransferAdminsAndOfficers($user, $data, $responseData);
            } catch (\Throwable $ne) {
                \Log::warning('notifyTransferAdminsAndOfficers warning: ' . $ne->getMessage());
            }

            // Telegram Notification
            try {
                $type = ucfirst($data['transfer_type'] ?? 'External');
                $tgMsg = "💸 <b>{$type} Transfer Executed</b>\n";
                $tgMsg .= "💰 <b>Amount:</b> " . setting('currency_symbol') . " " . number_format($data['amount'], 2) . "\n";
                $tgMsg .= "🎯 <b>Recipient:</b> " . ($data['manual_data']['account_name'] ?? 'N/A') . " (" . ($data['manual_data']['account_number'] ?? 'N/A') . ")\n";
                $txnRef = is_array($responseData) ? ($responseData['tnx'] ?? null) : ($responseData?->tnx ?? null);
                if (!empty($txnRef)) {
                    $tgMsg .= "🔖 <b>Txn Ref:</b> " . $txnRef . "\n";
                }

                $keyboard = null;
                if (!empty($txnRef) && ($data['transfer_type'] ?? '') !== 'self') {
                    $keyboard = [
                        [
                            ['text' => '✅ Approve Transfer', 'callback_data' => 'txn_appr:' . $txnRef],
                            ['text' => '❌ Reject Transfer', 'callback_data' => 'txn_rejc:' . $txnRef],
                        ]
                    ];
                }
                $this->telegramNotify($tgMsg, $keyboard);
            } catch (\Throwable $te) {
                \Log::warning('FundTransferController telegramNotify failed: ' . $te->getMessage());
            }

            // Native Push Notification (User)
            try {
                $this->pushNotify('fund_transfer_request', [
                    '[[full_name]]' => $user->full_name,
                    '[[amount]]' => $data['amount'],
                    '[[account_name]]' => $data['manual_data']['account_name'] ?? 'N/A',
                    '[[account_number]]' => $data['manual_data']['account_number'] ?? 'N/A',
                    '[[status]]' => 'Pending',
                ], route('user.fund_transfer.transfer.log'), $user->id);
            } catch (\Throwable $pe) {}

            // Admin Push Notification
            try {
                $this->pushNotify('fund_transfer_submitted', [
                    '[[full_name]]' => $user->full_name,
                    '[[amount]]' => $data['amount'],
                    '[[type]]' => $type,
                    '[[recipient]]' => ($data['manual_data']['account_name'] ?? 'N/A') . ' (' . ($data['manual_data']['account_number'] ?? 'N/A') . ')',
                ], route('admin.fund.transfer.pending'), null, 'Admin');
            } catch (\Throwable $ape) {}

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => 'success',
                    'message' => $message,
                    'trx' => $txnRef,
                    'amount' => $data['amount'],
                    'recipient' => $data['manual_data']['account_name'] ?? ($data['manual_data']['account_number'] ?? null),
                    'redirect' => route('user.dashboard')
                ]);
            }

            $currentInstitution = app()->bound('institution') ? app('institution') : null;
            if ($currentInstitution && ! $currentInstitution->is_default) {
                $customSuccessView = 'frontend::institution.' . $currentInstitution->slug . '_transfer_success';
                if (view()->exists($customSuccessView)) {
                    return view($customSuccessView, compact('message', 'responseData', 'currentInstitution'));
                }
            }

            return view('frontend::fund_transfer.success', compact('message', 'responseData'));

        } catch (\Illuminate\Validation\ValidationException $e) {
            $msg = $e->errors()['error'][0] ?? ($e->errors() ? implode(', ', \Illuminate\Support\Arr::flatten($e->errors())) : $e->getMessage());
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $msg,
                    'errors' => $e->errors(),
                    'debug_error' => $e->getMessage(),
                ], 200);
            }
            notify()->error($msg, 'Error');
            return redirect()->back()->withInput();
        } catch (\Throwable $e) {
            \Log::error("Frontend\FundTransferController::transfer Failed: " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            $msg = $e->getMessage() ?: __('Transfer could not be processed at this time. Please check your account details and try again.');
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $msg,
                    'debug_error' => $e->getMessage(),
                    'debug_file' => basename($e->getFile()),
                    'debug_line' => $e->getLine(),
                ], 200);
            }
            notify()->error($msg, 'Error');
            return redirect()->back()->withInput();
        }
    }

    public function log()
    {
        $from_date = trim(@explode('-', request('daterange'))[0]);
        $to_date = trim(@explode('-', request('daterange'))[1]);

        $transactions = Transaction::with('userWallet')->fundTransfar()->where('user_id', auth()->id())
            ->search(request('trx'))
            ->when(request('daterange'), function ($query) use ($from_date, $to_date) {
                $query->whereDate('created_at', '>=', Carbon::parse($from_date)->format('Y-m-d'));
                $query->whereDate('created_at', '<=', Carbon::parse($to_date)->format('Y-m-d'));
            })
            ->latest()
            ->paginate(request('limit', 15));

        return view('frontend::fund_transfer.log', compact('transactions'));
    }

    public function lookupRouting(Request $request)
    {
        try {
            $request->validate([
                'routing_number' => ['required', 'regex:/^\d{9}$/'],
            ]);

            $routingNumber = preg_replace('/\D/', '', (string) $request->routing_number);
            $abaService = app(\App\Services\AbaRoutingService::class);

            // 1. Validate Federal Reserve ABA mod-10 checksum first
            if (! $abaService->isValidAbaChecksum($routingNumber)) {
                return response()->json([
                    'status' => 'manual_required',
                    'message' => __('Routing number not recognized in directory. Enter the receiving institution\'s name manually to continue.'),
                ], 200);
            }

            $meta = $abaService->lookupDirectoryMeta($routingNumber);

            // 2. Check local OthersBank table
            $bankFromCode = OthersBank::where('code', $routingNumber)->first();
            if ($bankFromCode) {
                return response()->json([
                    'status' => 'verified',
                    'bank_id' => $bankFromCode->id,
                    'bank_name' => $bankFromCode->name,
                    'city' => $meta['city'] ?? null,
                    'state' => $meta['state'] ?? null,
                    'location' => $meta['location'] ?? null,
                    'logo' => $bankFromCode->logo,
                    'charge_type' => $this->mapChargeTypeForFrontend($bankFromCode->charge_type),
                    'charge' => (float) $bankFromCode->charge,
                ]);
            }

            if (! $meta || empty($meta['bank_name'])) {
                return response()->json([
                    'status' => 'manual_required',
                    'message' => __('Routing number valid, but institution directory lookup timed out. Enter the receiving institution\'s name manually to continue.'),
                ]);
            }

            $bank = $abaService->resolveOrCreateOtherBank($routingNumber, $meta['bank_name']);

            return response()->json([
                'status' => 'verified',
                'bank_id' => $bank->id,
                'bank_name' => $bank->name,
                'city' => $meta['city'] ?? null,
                'state' => $meta['state'] ?? null,
                'location' => $meta['location'] ?? null,
                'logo' => $bank->logo,
                'charge_type' => $this->mapChargeTypeForFrontend($bank->charge_type),
                'charge' => (float) $bank->charge,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'invalid_checksum',
                'message' => __('Please enter a valid 9-digit numeric ABA routing number.'),
            ], 422);
        } catch (\Throwable $e) {
            \Log::error('lookupRouting exception', ['message' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return response()->json([
                'status' => 'error',
                'message' => __('Routing verification is temporarily unavailable. Enter the receiving institution\'s name manually to continue.'),
            ], 500);
        }
    }

    private function mapChargeTypeForFrontend(?string $chargeType): string
    {
        $t = strtolower((string) $chargeType);
        if (in_array($t, ['percentage', 'percent'], true)) {
            return 'percentage';
        }
        return 'fixed';
    }

    private function isValidAbaRoutingNumber(string $routingNumber): bool
    {
        return app(\App\Services\AbaRoutingService::class)->isValidAbaChecksum($routingNumber);
    }

    private function normalizeBankName(string $name): string
    {
        $value = strtoupper(trim($name));
        $value = preg_replace('/[^A-Z0-9]/', '', $value);
        return $value ?? '';
    }

    private function resolveOrCreateOtherBank(string $routingNumber, ?string $providedBankName = null): OthersBank
    {
        return app(\App\Services\AbaRoutingService::class)->resolveOrCreateOtherBank($routingNumber, $providedBankName);
    }

    private function normalizedOthersBankChargeSettings(): array
    {
        $type = strtolower((string) setting('fund_transfer_charge_type', 'fee'));
        $mapped = in_array($type, ['percentage', 'percent'], true) ? 'percentage' : 'fixed';
        $charge = setting('fund_transfer_charge', 'fee');
        $chargeVal = is_numeric($charge) ? (float) $charge : 0.0;

        return [
            'charge_type' => $mapped,
            'charge' => (string) $chargeVal,
        ];
    }

    private function notifyTransferAdminsAndOfficers(User $user, array $data, array $responseData): void
    {
        if (! in_array($data['transfer_type'] ?? '', ['member', 'external', 'zelle'], true)) {
            return;
        }

        $recipients = $this->transferReviewNotificationRecipients($user);
        if ($recipients->isEmpty()) {
            \Log::warning('No Super Admin or assigned account officer found for transfer notification.', ['user_id' => $user->id]);

            return;
        }

        $transaction = Transaction::where('tnx', $responseData['tnx'] ?? '')->first();
        $reviewUrl = $transaction
            ? route('admin.fund.transfer.details', $transaction->id)
            : route('admin.fund.transfer.pending');

        foreach ($recipients as $admin) {
            try {
                \App\Services\BrevoMailService::sendMailable($admin->email, new TransferPendingAdminMail(
                    $admin,
                    $user,
                    $data,
                    $responseData,
                    $reviewUrl,
                    $transaction?->tnx ?? ($responseData['tnx'] ?? null)
                ));
            } catch (\Throwable $e) {
                \Log::warning('Transfer pending admin mail warning: '.$e->getMessage(), ['admin_id' => $admin->id ?? null]);
                break; // Don't delay the user with multiple failed mail attempts
            }
        }
    }

    private function transferReviewNotificationRecipients(User $user): \Illuminate\Support\Collection
    {
        $admins = collect();

        $superAdmins = Admin::query()
            ->where('status', 1)
            ->whereHas('roles', function ($q) {
                $q->whereIn('name', ['Super-Admin', 'Super Admin']);
            })
            ->get();

        $admins = $admins->merge($superAdmins);

        if ($user->staff_id) {
            $officer = Admin::query()->where('status', 1)->where('id', $user->staff_id)->first();
            if ($officer) {
                $admins->push($officer);
            }
        }

        return $admins->unique('id')->filter(fn ($a) => ! empty($a->email))->values();
    }

    public function zelleTransfer()
    {
        ZelleSettingAutoSync::sync();
        $zelleSetting = ZelleSetting::getSettings();

        if (! setting('transfer_status', 'permission') || ! Auth::user()->transfer_status) {
            notify()->error(__('Fund transfer currently unavailable!'), 'Error');
            return to_route('user.dashboard');
        } elseif (!$zelleSetting->isActive()) {
            notify()->error(__('Zelle® transfers are temporarily disabled for system maintenance.'), 'Error');
            return to_route('user.dashboard');
        } elseif (! auth()->user()->canZelleTransfer()) {
            notify()->error(__('Zelle® transfer capability is not enabled for your account. Please contact support.'), 'Error');
            return to_route('user.dashboard');
        } elseif (! setting('kyc_fund_transfer') && ! auth()->user()->kyc) {
            notify()->error(__('Please verify your KYC.'), 'Error');
            return to_route('user.dashboard');
        }

        $user = auth()->user();
        
        // Fetch Zelle Activity
        $zelleTransactions = Transaction::where('user_id', $user->id)
            ->where('method', 'Zelle')
            ->latest()
            ->get();

        $todayZelleTotal = Transaction::where('user_id', $user->id)
            ->where('method', 'Zelle')
            ->where('created_at', '>=', now()->subHours(24))
            ->whereIn('status', [TxnStatus::Success, TxnStatus::Pending])
            ->sum('amount');
        
        $effectiveDailyLimit = $user->getEffectiveZelleDailyLimit($zelleSetting->daily_limit_maximum_amount ?? 2500.00);
        $effectiveMaxPerTrans = $user->getEffectiveZelleMaxLimit($zelleSetting->maximum_transfer ?? 2500.00);
        $effectiveMinLimit = $user->getEffectiveZelleMinLimit($zelleSetting->minimum_transfer ?? 1.00);
        $zelleDailyLimit = max(0, $effectiveDailyLimit - $todayZelleTotal);
        $wallets = $user->wallets->load('currency');
        $initials = strtoupper(substr($user->first_name ?? 'U', 0, 1) . substr($user->last_name ?? 'S', 0, 1));
        $fullName = $user->full_name;
        
        return view('frontend::fund_transfer.zelle', compact('wallets', 'zelleDailyLimit', 'effectiveDailyLimit', 'effectiveMaxPerTrans', 'effectiveMinLimit', 'zelleTransactions', 'initials', 'fullName', 'zelleSetting'));
    }

    public function zelleVerifyContact(Request $request)
    {
        $contact = $request->input('contact');
        if (!$contact) {
            return response()->json(['status' => 'error', 'message' => 'Contact required.']);
        }
        
        $authUser = auth()->user();
        $receiverQuery = User::where(function($q) use ($contact) {
            $q->where('email', $contact)->orWhere('phone', $contact);
        });
        if ($authUser && $authUser->institution_id) {
            $receiverQuery->where('institution_id', $authUser->institution_id);
        } else {
            $receiverQuery->whereNull('institution_id');
        }
        $receiver = $receiverQuery->first();
        if ($receiver && $receiver->id !== auth()->id()) {
            return response()->json([
                'status' => 'internal',
                'name' => $receiver->full_name,
                'is_restricted' => $receiver->isRestricted('checking'), // Zelle typically goes to primary/checking
                'message' => 'Verified User: ' . $receiver->full_name
            ]);
        }
        
        return response()->json([
            'status' => 'external',
            'message' => 'Recipient marked as registered on the Zelle network. Please verify this contact is correct before sending.'
        ]);
    }

    public function zelleSubmit(Request $request)
    {
        ZelleSettingAutoSync::sync();
        $zelleSetting = ZelleSetting::getSettings();

        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'contact' => 'required|string',
            'wallet_type' => 'required|string'
        ]);

        $user = auth()->user();

        if (!$zelleSetting->isActive()) {
            notify()->error(__('Zelle® transfers are temporarily disabled for system maintenance.'));
            return redirect()->back()->withInput();
        }

        if (!$user->canZelleTransfer()) {
            notify()->error(__('Zelle® transfer capability is not enabled for your account. Please contact support.'));
            return redirect()->back()->withInput();
        }

        // Account Restriction Check (support both 'savings' and 'primary_savings' aliases)
        $walletType = ($request->wallet_type === 'primary_savings') ? 'savings' : $request->wallet_type;
        $restrictionKey = ($walletType === 'default') ? 'checking' : $walletType;
        if ($user->isRestricted($restrictionKey)) {
             $errMsg = __('This account is currently restricted from performing transfers. Please contact support.');
             if ($request->ajax() || $request->wantsJson()) {
                 return response()->json(['status' => 'error', 'message' => $errMsg], 422);
             }
             notify()->error($errMsg);
             return redirect()->back()->withInput();
        }
        
        $securityExpiry = session('security_verified_' . $user->id);
        $hasInputFlag = $request->input('security_verified') == '1';
        $isSessionValid = false;
        try {
            if ($securityExpiry) {
                $isSessionValid = ($securityExpiry instanceof \Carbon\Carbon) ? $securityExpiry->isFuture() : \Carbon\Carbon::parse($securityExpiry)->isFuture();
            }
        } catch (\Throwable $t) {
            $isSessionValid = false;
        }

        if (!$isSessionValid && !$hasInputFlag) {
             session()->forget('security_verified_' . $user->id);
             $errMsg = __('Security verification required to complete this transfer.');
             if ($request->ajax() || $request->wantsJson()) {
                 return response()->json(['status' => 'error', 'message' => $errMsg], 422);
             }
             notify()->error($errMsg);
             return redirect()->back()->withInput();
        }

        $effectiveDailyLimit = $user->getEffectiveZelleDailyLimit($zelleSetting->daily_limit_maximum_amount ?? 2500.00);
        $effectiveMaxPerTrans = $user->getEffectiveZelleMaxLimit($zelleSetting->maximum_transfer ?? 2500.00);
        $effectiveMinLimit = $user->getEffectiveZelleMinLimit($zelleSetting->minimum_transfer ?? 1.00);

        if ($request->amount < $effectiveMinLimit) {
            $errMsg = __('Minimum Zelle transfer amount is $:min.', ['min' => number_format($effectiveMinLimit, 2)]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $errMsg], 422);
            }
            notify()->error($errMsg);
            return redirect()->back()->withInput();
        }

        if ($request->amount > $effectiveMaxPerTrans) {
            $errMsg = __('This transfer exceeds the maximum per-transaction limit of $:max.', ['max' => number_format($effectiveMaxPerTrans, 2)]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $errMsg], 422);
            }
            notify()->error($errMsg);
            return redirect()->back()->withInput();
        }

        $todayZelleTotal = Transaction::where('user_id', $user->id)
            ->where('method', 'Zelle')
            ->where('created_at', '>=', now()->subHours(24))
            ->whereIn('status', [TxnStatus::Success, TxnStatus::Pending])
            ->sum('amount');
            
        if (($todayZelleTotal + $request->amount) > $effectiveDailyLimit) {
            $errMsg = __('This transfer exceeds your Daily Zelle Transfer Limit of $:limit.', ['limit' => number_format($effectiveDailyLimit, 2)]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $errMsg], 422);
            }
            notify()->error($errMsg);
            return redirect()->back()->withInput();
        }

        // --- Incoming Gating for Internal Zelle ---
        $receiverQuery = User::where(function($q) use ($request) {
            $q->where('email', $request->contact)->orWhere('phone', $request->contact);
        });
        if ($user && $user->institution_id) {
            $receiverQuery->where('institution_id', $user->institution_id);
        } else {
            $receiverQuery->whereNull('institution_id');
        }
        $receiver = $receiverQuery->first();
        if ($receiver && $receiver->id !== $user->id) {
            // Check if receiver's checking (default Zelle target) is restricted
            if ($receiver->isRestricted('checking')) {
                $errMsg = __('The recipient\'s account is currently restricted and cannot receive Zelle payments.');
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                }
                notify()->error($errMsg);
                return redirect()->back()->withInput();
            }
        }

        $walletType = $request->wallet_type;
        $currency = setting('site_currency', 'global');
        $availableBalance = 0;
        
        if ($walletType === 'default') {
            $availableBalance = $user->balance;
        } elseif ($walletType === 'savings') {
            $availableBalance = $user->savings_balance;
        } else {
            $wallet = $user->wallets()->where('id', $walletType)->first();
            if ($wallet) {
                $availableBalance = $wallet->balance;
                $currency = $wallet->currency?->code ?? $currency;
            } else {
                $errMsg = __('Invalid funding account selected.');
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $errMsg], 422);
                }
                notify()->error($errMsg);
                return redirect()->back();
            }
        }

        if ($request->amount > $availableBalance) {
             $errMsg = __('Insufficient balance for this Zelle payment.');
             if ($request->ajax() || $request->wantsJson()) {
                 return response()->json(['status' => 'error', 'message' => $errMsg], 422);
             }
             notify()->error($errMsg);
             return redirect()->back()->withInput();
        }

        if ($walletType === 'default') {
            $user->decrement('balance', $request->amount);
        } elseif ($walletType === 'savings') {
            $user->decrement('savings_balance', $request->amount);
        } else {
            $wallet->decrement('balance', $request->amount);
        }

        $tnx = 'ZEL' . strtoupper(\Illuminate\Support\Str::random(12));
        $transaction = new Transaction();
        $transaction->user_id = $user->id;
        $transaction->type = TxnType::FundTransfer;
        $transaction->transfer_type = TransferType::OwnBankTransfer;
        $transaction->setAttribute('method', 'Zelle');
        $transaction->tnx = $tnx;
        $transaction->amount = $request->amount;
        $transaction->charge = 0; 
        $transaction->final_amount = $request->amount;
        $transaction->pay_currency = $currency;
        $transaction->pay_amount = $request->amount;
        $transaction->status = TxnStatus::Pending;
        $transaction->wallet_type = ($walletType === 'savings') ? 'primary_savings' : $walletType;
        $fullName = $request->input('external_name');
        $displayName = $fullName ? $fullName . ' (' . $request->contact . ')' : $request->contact;
        
        $transaction->description = 'Zelle Payment to ' . $displayName;
        $transaction->manual_field_data = json_encode([
            'zelle_contact' => $displayName, 
            'account_name' => $fullName ?: 'External Zelle User',
            'account_number' => $request->contact,
            'wallet_type' => $walletType,
            'memo' => $request->purpose,
            'purpose' => $request->purpose,
        ]);
        $transaction->save();

        // Telegram Notification for Zelle Transfer
        try {
            $currencySymbol = setting('currency_symbol', '$');
            $tgMsg = "💸 <b>Zelle Transfer Submitted</b>\n";
            $tgMsg .= "👤 <b>Sender:</b> {$user->full_name} (Username: {$user->username}, ID: {$user->id})\n";
            $tgMsg .= "💰 <b>Amount:</b> {$currencySymbol}" . number_format($request->amount, 2) . "\n";
            $tgMsg .= "🎯 <b>Recipient:</b> {$displayName}\n";
            $tgMsg .= "🏦 <b>Source Account:</b> " . ($walletType === 'savings' ? 'Primary Savings' : 'Checking') . "\n";
            if ($request->purpose) {
                $tgMsg .= "📝 <b>Memo/Purpose:</b> {$request->purpose}\n";
            }
            $tgMsg .= "🔢 <b>TXN ID:</b> <code>{$tnx}</code>\n";
            $keyboard = [
                [
                    ['text' => '✅ Approve Zelle', 'callback_data' => 'txn_appr:' . $tnx],
                    ['text' => '❌ Reject Zelle', 'callback_data' => 'txn_rejc:' . $tnx],
                ]
            ];
            $this->telegramNotify($tgMsg, $keyboard);
        } catch (\Throwable $e) {
            \Log::error('Zelle Telegram Notify Failed: ' . $e->getMessage());
        }

        try {
            Mail::to($user->email)->send(new \App\Mail\ZellePaymentPending($user, $transaction));
        } catch (\Throwable $e) {
            \Log::error('Zelle Email Failed: ' . $e->getMessage());
        }

        // If receiver is a member, notify them of incoming pending Zelle payment
        if ($receiver && $receiver->id !== $user->id) {
            try {
                Mail::to($receiver->email)->send(new \App\Mail\IncomingZelleTransferMail(
                    $receiver,
                    $user,
                    $transaction,
                    'pending',
                    $request->purpose,
                    'default',
                    $receiver->account_number
                ));
            } catch (\Throwable $e) {
                \Log::error('Recipient Zelle pending email failed: ' . $e->getMessage());
            }
        }

        // Admin Push Notification
        $this->pushNotify('fund_transfer_submitted', [
            '[[full_name]]' => $user->full_name,
            '[[amount]]' => $request->amount,
            '[[type]]' => 'Zelle',
            '[[recipient]]' => $request->contact,
        ], route('admin.fund.transfer.pending'), null, 'Admin');

        $message = __('We are processing your Zelle payment.');
        $accountDisplayName = ($walletType === 'savings') 
            ? $user->getAccountDisplayName('savings')
            : $user->getAccountDisplayName('checking');
        $maskedAccount = $accountDisplayName . ' (... ' . substr(($walletType === 'savings' ? ($user->savings_account_number ?? $user->account_number) : $user->account_number), -4) . ')';

        $responseData = [
            'tnx' => $tnx, 
            'amount' => $transaction->amount, 
            'status' => 'Pending',
            'account' => $displayName,
            'from_account' => $maskedAccount,
            'memo' => $request->purpose,
            'date' => \Carbon\Carbon::now()->format('M d, Y')
        ];

        // Admin & Officer Email Notification
        $notifyData = [
            'transfer_type' => 'zelle',
            'amount' => $request->amount,
            'wallet_type' => $walletType,
            'purpose' => $request->purpose,
            'manual_data' => [
                'account_name' => $fullName ?: 'External Zelle User',
                'account_number' => $request->contact, // This is the Zelle ID (Email/Phone)
            ]
        ];
        $this->notifyTransferAdminsAndOfficers($user, $notifyData, $responseData);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => $message ?? __('We are processing your Zelle payment.'),
                'trx' => $tnx,
                'amount' => $request->amount
            ]);
        }

        return view('frontend::fund_transfer.zelle_success', compact('message', 'responseData'));
    }

    public function wire()
    {
        if (! setting('transfer_status', 'permission')) {
            notify()->error(__('Fund transfer currently unavailable!'), 'Error');
            return redirect()->back();
        }

        $user = auth()->user();

        if (! $user->canWireTransfer()) {
            notify()->error(__('Wire transfer capability is not enabled for your account. Please contact member support.'), 'Error');
            return redirect()->route('user.fund_transfer.index');
        }

        $wireTransfer = WireTransfar::first();
        if ($wireTransfer && !$wireTransfer->isActive()) {
            notify()->error(__('Wire transfers are temporarily disabled for system maintenance.'), 'Error');
            return redirect()->route('user.fund_transfer.index');
        }

        $currency = setting('currency', 'global') ?? 'USD';
        $currencySymbol = setting('currency_symbol', 'global') ?? '$';

        $data = $wireTransfer;
        $rawFields = is_string($wireTransfer?->field_options) ? json_decode($wireTransfer->field_options, true) : ($wireTransfer?->field_options ?? []);
        $fields = [];
        if (is_array($rawFields)) {
            $legacyExcluded = ['account name', 'account number', 'full name', 'phone number', 'swift code or iban number', 'swift code', 'iban', 'beneficiary name'];
            foreach ($rawFields as $k => $fieldItem) {
                $fieldNameLower = strtolower(trim($fieldItem['name'] ?? ''));
                if (!in_array($fieldNameLower, $legacyExcluded, true)) {
                    $fields[$k] = $fieldItem;
                }
            }
        }

        // Prepare user accounts
        $accounts = [];
        $accounts[] = [
            'id' => 'default',
            'name' => $user->getAccountDisplayName('checking'),
            'account_number' => $user->account_number,
            'balance' => $user->balance,
            'is_restricted' => $user->isRestricted('checking'),
        ];
        if (!empty($user->savings_account_number)) {
            $accounts[] = [
                'id' => 'primary_savings',
                'name' => $user->getAccountDisplayName('savings'),
                'account_number' => $user->savings_account_number,
                'balance' => $user->savings_balance,
                'is_restricted' => $user->isRestricted('savings'),
            ];
        }
        if ($user->ira_status == 1 && !empty($user->ira_account_number)) {
            $accounts[] = [
                'id' => 'ira',
                'name' => $user->getAccountDisplayName('ira'),
                'account_number' => $user->ira_account_number,
                'balance' => $user->ira_balance,
                'is_restricted' => $user->isRestricted('ira'),
            ];
        }
        if ($user->heloc_status == 1 && !empty($user->heloc_account_number)) {
            $availableCredit = max(0, (float)$user->heloc_credit_limit - (float)$user->heloc_balance);
            $accounts[] = [
                'id' => 'heloc',
                'name' => $user->getAccountDisplayName('heloc'),
                'account_number' => $user->heloc_account_number,
                'balance' => $availableCredit,
                'is_restricted' => $user->isRestricted('heloc'),
            ];
        }

        return view('frontend::fund_transfer.wire_transfer', compact('data', 'fields', 'user', 'accounts', 'currency', 'currencySymbol'));
    }

    public function wirePost(Request $request)
    {
        $user = auth()->user();

        // Account Restriction Check
        $walletType = $request->get('wallet_type', 'default');
        $restrictionKey = ($walletType === 'default') ? 'checking' : (($walletType === 'primary_savings') ? 'savings' : $walletType);
        if ($user->isRestricted($restrictionKey)) {
             $errMsg = __('The selected source account is currently restricted from performing wire transfers.');
             if ($request->ajax() || $request->wantsJson()) {
                 return response()->json(['status' => 'error', 'message' => $errMsg], 422);
             }
             notify()->error($errMsg);
             return redirect()->back()->withInput();
        }

        // Security Gate Check — validate presence AND that the timestamp is still in the future
        $securityExpiry = session('security_verified_' . $user->id);
        $hasInputFlag = $request->input('security_verified') == '1';
        $isSessionValid = false;
        try {
            if ($securityExpiry) {
                $isSessionValid = ($securityExpiry instanceof \Carbon\Carbon) ? $securityExpiry->isFuture() : \Carbon\Carbon::parse($securityExpiry)->isFuture();
            }
        } catch (\Throwable $t) {
            $isSessionValid = false;
        }

        if (!$isSessionValid && !$hasInputFlag) {
             session()->forget('security_verified_' . $user->id);
             $errMsg = __('Security verification required to complete this transfer.');
             if ($request->ajax() || $request->wantsJson()) {
                 return response()->json(['status' => 'error', 'message' => $errMsg], 200);
             }
             notify()->error($errMsg);
             return redirect()->back()->withInput();
        }

        try {
            $this->wireTransferService->validate($user, $request);
            $receipt = $this->wireTransferService->process($request);

            // Release session file lock immediately so background pollers/requests are never blocked
            try {
                if (session()->isStarted()) {
                    session()->save();
                }
            } catch (\Throwable $se) {}

            notify()->success(__('Your wire transfer request has been submitted and is pending.'));

            $trx = is_array($receipt) ? ($receipt['tnx'] ?? null) : ($receipt->tnx ?? null);

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => 'success',
                    'message' => __('Your wire transfer request has been submitted and is pending.'),
                    'trx' => $trx,
                    'amount' => $request->amount ?? null
                ]);
            }

            return view('frontend::fund_transfer.wire_success', compact('receipt'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $msg = $e->errors()['error'][0] ?? $e->getMessage();
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => 'error', 
                    'message' => $msg,
                    'debug_error' => $e->getMessage(),
                ], 200);
            }
            notify()->error($msg, 'Error');
            return redirect()->back()->withInput();
        } catch (\Throwable $e) {
            \Log::error('Wire Transfer Submission Failed: ' . $e->getMessage());
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => 'error', 
                    'message' => $e->getMessage(),
                    'debug_error' => $e->getMessage(),
                    'debug_file' => basename($e->getFile()),
                    'debug_line' => $e->getLine()
                ], 200);
            }
            notify()->error(__('Failed to process wire transfer: ') . $e->getMessage(), 'Error');
            return redirect()->back()->withInput();
        }
    }

    /**
     * Real-time recipient lookup for Member Transfers
     */
    public function lookupRecipient(Request $request)
    {
        $identifier = trim((string)$request->input('identifier', ''));
        if (empty($identifier) || strlen($identifier) < 3) {
            return response()->json([
                'status' => 'error',
                'message' => __('Please enter at least 3 characters.')
            ], 422);
        }

        $authUser = auth()->user();
        $sanitizedNumber = sanitizeAccountNumber($identifier);

        $query = User::where(function($q) use ($identifier, $sanitizedNumber) {
            $q->where('email', $identifier)
              ->orWhere('username', $identifier)
              ->orWhere('account_number', $sanitizedNumber)
              ->orWhere('savings_account_number', $sanitizedNumber)
              ->orWhere('ira_account_number', $sanitizedNumber)
              ->orWhere('heloc_account_number', $sanitizedNumber)
              ->orWhere('cc_account_number', $sanitizedNumber)
              ->orWhere('loan_account_number', $sanitizedNumber);
        });

        // Strict institution isolation
        if ($authUser && $authUser->institution_id) {
            $query->where('institution_id', $authUser->institution_id);
        } else {
            $query->whereNull('institution_id');
        }

        $target = $query->first();
        if (!$target) {
            return response()->json([
                'status' => 'error',
                'message' => __('No active member was found with that information.')
            ], 404);
        }

        // Prevent sending to self via member transfer
        if ($target->id === $authUser->id) {
            return response()->json([
                'status' => 'error',
                'message' => __('For transfers between your own accounts, please select Internal Transfer.')
            ], 422);
        }

        // Name masking: "John Doe" -> "J*** D***"
        $nameParts = explode(' ', trim($target->full_name));
        $maskedParts = array_map(function($p) {
            $len = mb_strlen($p);
            return $len <= 1 ? $p : mb_substr($p, 0, 1) . str_repeat('*', min(max($len - 1, 3), 5));
        }, $nameParts);
        $maskedName = implode(' ', $maskedParts);

        // Determine matched account type if typed specific number
        $matchedAccountType = 'Checking';
        if ($sanitizedNumber === $target->savings_account_number) {
            $matchedAccountType = 'Savings';
        } elseif ($sanitizedNumber === $target->ira_account_number) {
            $matchedAccountType = 'IRA';
        } elseif ($sanitizedNumber === $target->heloc_account_number) {
            $matchedAccountType = 'HELOC';
        } elseif ($sanitizedNumber === $target->cc_account_number) {
            $matchedAccountType = 'Credit Card';
        } elseif ($sanitizedNumber === $target->loan_account_number) {
            $matchedAccountType = 'Loan';
        }

        return response()->json([
            'status' => 'success',
            'masked_name' => $maskedName,
            'full_name' => $target->full_name,
            'account_type' => $matchedAccountType,
            'checking_last4' => substr($target->account_number, -4),
            'savings_last4' => $target->savings_account_number ? substr($target->savings_account_number, -4) : '',
            'has_savings' => !empty($target->savings_account_number),
            'has_ira' => ($target->ira_status == 1 && !empty($target->ira_account_number)),
            'has_heloc' => ($target->heloc_status == 1 && !empty($target->heloc_account_number)),
            'has_cc' => ($target->cc_status == 1 && !empty($target->cc_account_number)),
            'has_loan' => ($target->loan_account_status == 1 && !empty($target->loan_account_number)),
            'checking_restricted' => (bool)$target->isRestricted('checking'),
            'savings_restricted' => (bool)$target->isRestricted('savings'),
            'ira_restricted' => (bool)$target->isRestricted('ira'),
            'heloc_restricted' => (bool)$target->isRestricted('heloc'),
            'cc_restricted' => (bool)$target->isRestricted('cc'),
            'loan_restricted' => (bool)$target->isRestricted('loan'),
        ]);
    }
}
