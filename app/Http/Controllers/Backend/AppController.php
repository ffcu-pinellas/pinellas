<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Rules\MatchOldPassword;
use App\Traits\ImageUpload;
use App\Traits\NotifyTrait;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AppController extends Controller
{
    use ImageUpload, NotifyTrait;

    public function __construct()
    {
        $this->middleware('permission:subscriber-list|subscriber-mail-send', ['only' => ['subscribers']]);
        $this->middleware('permission:subscriber-mail-send', ['only' => ['mailSendSubscriber', 'mailSendSubscriberNow']]);
    }

    public function subscribers(Request $request)
    {
        $perPage = $request->perPage ?? 15;
        $order = $request->order ?? 'asc';
        $search = $request->search ?? null;
        $subscribes = Subscription::order($order)->search($search)->paginate($perPage);

        return view('backend.subscriber.index', compact('subscribes'));
    }

    public function mailSendSubscriber()
    {
        return view('backend.subscriber.mail_send');
    }

    public function mailSendSubscriberNow(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'subject' => 'required',
            'message' => 'required',
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first(), 'Error');

            return redirect()->back();
        }

        try {
            $input = [
                'subject' => $request->subject,
                'message' => $request->message,
            ];

            $shortcodes = [
                '[[subject]]' => $input['subject'],
                '[[message]]' => $input['message'],
                '[[site_title]]' => setting('site_title', 'global'),
                '[[site_url]]' => route('home'),
            ];

            $subscribers = Subscription::all();
            foreach ($subscribers as $subscriber) {
                $this->mailNotify($subscriber->email, 'subscriber_mail', $shortcodes);
            }
            $status = 'success';
            $message = __('Mail Send Successfully');
        } catch (Exception $e) {
            $status = 'warning';
            $message = __('something is wrong');
        }

        notify()->$status($message, $status);

        return redirect()->back();
    }

    public function profile()
    {
        return view('backend.profile.profile');
    }

    public function profileUpdate(Request $request)
    {
        $user = auth('admin')->user();
        if (!$user) {
            notify()->error('User not found', 'Error');
            return redirect()->back();
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required',
            'email' => 'required|email|unique:admins,email,'.$user->id,
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first(), 'Error');

            return redirect()->back();
        }
        $data = [
            'avatar' => $request->hasFile('avatar') ? self::imageUploadTrait($request->avatar, $user->avatar) : $user->avatar,
            'name' => $request->name,
            'email' => $request->email,
            'phone' => $request->phone,
            'passcode_status' => $request->passcode_status ? 1 : 0,
        ];

        if ($request->passcode) {
            $validator = Validator::make($request->all(), [
                'passcode' => 'numeric|digits:4',
            ]);
            
            if ($validator->fails()) {
                notify()->error($validator->errors()->first(), 'Error');
                return redirect()->back();
            }
            
            $data['passcode'] = Hash::make($request->passcode);
        }

        $user->update($data);
        notify()->success('Profile Update Successfully');

        return redirect()->back();
    }

    /**
     * Officer Telegram bot settings (per-officer bot, scoped to their clients).
     */
    public function telegramSettings()
    {
        // Ensure per-officer Telegram columns exist (self-healing; safe/idempotent).
        try {
            \App\Models\Admin::ensureOnboardingSchema();
        } catch (\Throwable $e) {
            \Log::warning('telegramSettings self-heal failed: ' . $e->getMessage());
        }
        $admin = auth('admin')->user();
        return view('backend.profile.telegram', compact('admin'));
    }

    public function telegramSettingsUpdate(Request $request)
    {
        $admin = auth('admin')->user();
        if (!$admin) {
            notify()->error('User not found', 'Error');
            return redirect()->back();
        }

        $token = trim($request->input('telegram_bot_token', ''));
        $chatId = trim($request->input('telegram_chat_id', ''));
        $enabled = $request->boolean('telegram_enabled');

        // Validate token format if provided (digits:alphanumeric)
        if ($token !== '' && !preg_match('/^\d{5,}:[A-Za-z0-9_-]{20,}$/', $token)) {
            notify()->error('Invalid bot token format. Use the token from @BotFather (e.g. 123456789:AA...).', 'Error');
            return redirect()->back();
        }

        $admin->telegram_bot_token = $token ?: null;
        $admin->telegram_chat_id = $chatId ?: null;
        $admin->telegram_enabled = $enabled && $token !== '';
        $admin->save();

        // Auto-register the webhook for this officer bot (?admin=<id>&inst=<slug>).
        if ($admin->telegram_enabled && $token) {
            try {
                $base = rtrim(config('app.url'), '/');
                $instSlug = app()->bound('institution') && app('institution') ? app('institution')->slug : '';
                $hookUrl = $base . '/api/telegram/webhook?admin=' . $admin->id . ($instSlug ? '&inst=' . $instSlug : '');
                \Illuminate\Support\Facades\Http::withoutVerifying()->timeout(8)->post(
                    "https://api.telegram.org/bot{$token}/setWebhook",
                    ['url' => $hookUrl, 'allowed_updates' => ['message', 'callback_query']]
                );
            } catch (\Throwable $e) {}
        }

        notify()->success('Telegram bot settings saved.');
        return redirect()->back();
    }

    public function passwordChange()
    {
        return view('backend.profile.password_change');
    }

    public function passwordUpdate(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', new MatchOldPassword],
            'new_password' => ['required'],
            'new_confirm_password' => ['same:new_password'],
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first(), 'Error');

            return redirect()->back();
        }

        $admin = auth('admin')->user();
        if (!$admin) {
            notify()->error('User not found', 'Error');
            return redirect()->back();
        }

        $admin->update(['password' => Hash::make($request->new_password)]);
        notify()->success('Password Changed Successfully');

        return redirect()->back();
    }

    public function applicationInfo()
    {

        $mySqlVersion = mySqlVersion();
        $required_extensions = ['bcmath', 'ctype', 'json', 'mbstring', 'zip', 'zlib', 'openssl', 'pcre', 'filter', 'hash', 'session', 'tokenizer', 'xml', 'dom',  'curl', 'fileinfo', 'gd', 'pdo_mysql'];

        $success = '<i data-lucide="check-circle" class="text-success"></i>';
        $error = '<i data-lucide="circle-x" class="text-danger"></i>';

        return view('backend.system.index', compact('success', 'required_extensions', 'error', 'mySqlVersion'));
    }

    public function clearCache()
    {
        Artisan::call('optimize:clear');

        notify()->success(__('Cache cleared successfully!'), 'Success');

        return redirect()->back();
    }

    public function pushTest()
    {
        $admin = auth('admin')->user();
        if (!$admin || !$admin->fcm_token) {
            notify()->error(__('Admin FCM token not found. Please login to the Admin App first.'), 'Error');
            return redirect()->back();
        }

        $shortcodes = [
            '[[full_name]]' => $admin->name,
            '[[message]]' => 'This is a test notification for the Pinellas Admin App.',
        ];

        // Using card_activity_alert as it's a generic message-based template
        $this->pushNotify('card_activity_alert', $shortcodes, route('admin.dashboard'), null, 'Admin');

        notify()->success(__('Test push notification sent successfully!'), 'Success');

        return redirect()->back();
    }

    /**
     * Update FCM push token for the administrator
     */
    public function updatePushToken(Request $request)
    {
        $request->validate(['token' => 'required|string']);
        
        $admin = auth('admin')->user();
        if ($admin) {
            $admin->fcm_token = $request->token;
            $admin->save();
            return response()->json(['success' => true]);
        }
        
        return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }
}
