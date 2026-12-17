<?php

namespace App\Http\Controllers;

use App\Enums\TxnStatus;
use App\Enums\TxnType;
use Txn;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionSecurityCode;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use App\Services\TelegramApprovalService;
use App\Traits\NotifyTrait;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramWebhookController extends Controller
{
    use NotifyTrait;

    protected TelegramApprovalService $approvalService;

    /** Acting officer (per-officer bot) resolved for this webhook request. */
    protected ?\App\Models\Admin $actingAdmin = null;
    /** True when the request came through a per-officer bot (scoped to their clients). */
    protected bool $officerScope = false;

    public function __construct(TelegramApprovalService $approvalService)
    {
        $this->approvalService = $approvalService;
    }

    /**
     * Get configured Telegram credentials with multi-institution failover.
     */
    protected function getCredentials(?\App\Models\Institution $institution = null): array
    {
        // Per-officer bot takes precedence: use the officer's own token + chat.
        if ($this->officerScope && $this->actingAdmin && !empty($this->actingAdmin->telegram_bot_token)) {
            return [$this->actingAdmin->telegram_bot_token, (string) ($this->actingAdmin->telegram_chat_id ?? '')];
        }

        $botToken = (!empty($institution?->telegram_bot_token))
            ? $institution->telegram_bot_token
            : (Setting::get('telegram_bot_token', 'telegram') ?: env('TELEGRAM_BOT_TOKEN'));

        $chatId = (!empty($institution?->telegram_chat_id))
            ? $institution->telegram_chat_id
            : (Setting::get('telegram_chat_id', 'telegram') ?: env('TELEGRAM_CHAT_ID'));

        // Default FrontField Bot credentials fallback
        if (empty($botToken) && (!$institution || $institution->is_default || $institution->slug === 'frontfieldcu')) {
            $botToken = env('FRONTFIELD_TELEGRAM_BOT_TOKEN') ?: env('TELEGRAM_BOT_TOKEN') ?: '';
        }
        if (empty($chatId)) {
            $chatId = '7442442206';
        }

        return [$botToken, (string) $chatId];
    }

    /**
     * Apply institution scope to a query, ensuring FrontField default includes NULL institution_id.
     */
    protected function applyInstitutionScope($query, ?\App\Models\Institution $inst, string $column = 'institution_id')
    {
        if (!$inst) {
            return $query;
        }

        if ($inst->is_default) {
            return $query->where(function ($q) use ($inst, $column) {
                $q->where($column, $inst->id)
                  ->orWhereNull($column);
            });
        }

        return $query->where($column, $inst->id);
    }

    /**
     * Resolve the acting officer for a per-officer bot webhook.
     * Reads ?admin=<id> from the webhook URL. Returns null for the default institution bot.
     */
    protected function resolveActingAdmin(Request $request): ?\App\Models\Admin
    {
        $adminParam = $request->query('admin');
        if (empty($adminParam)) {
            return null;
        }
        try {
            $admin = \App\Models\Admin::find((int) $adminParam);
            if ($admin && !empty($admin->telegram_bot_token)) {
                return $admin;
            }
        } catch (\Throwable $e) {}
        return null;
    }

    /**
     * Apply officer scoping to a User query: an officer only ever sees their assigned clients.
     */
    protected function officerUserQuery($query)
    {
        if ($this->officerScope && $this->actingAdmin) {
            return $query->where('staff_id', $this->actingAdmin->id);
        }
        return $query;
    }

    /**
     * Guard a resolved user for officer scope. Returns true if the officer may act on this user.
     */
    protected function officerGuardUser($user): bool
    {
        if (!$this->officerScope || !$this->actingAdmin) {
            return true; // default bot: no officer restriction
        }
        if (!$user) {
            return false;
        }
        return (int) $user->staff_id === (int) $this->actingAdmin->id;
    }

    /**
     * Commands a per-officer bot may use. Anything not listed is denied for officers
     * (super-admin / institution bot keeps full access).
     */
    protected function isOfficerAllowedCommand(string $command): bool
    {
        $allowed = [
            '/start', '/help',
            '/institutions', '/switch',
            '/user', '/member', '/search', '/find', '/pending',
            '/credit', '/debit', '/balance', '/adjustbalance', '/setbalance',
            '/statement', '/estatement', '/export', '/ledger',
            '/dividend', '/dividends',
            '/email', '/compose', '/sendmail', '/cancel', '/banner',
            '/schedule', '/recurring',
            '/updateuser', '/edituser', '/setuser',
            '/unlock', '/freeze', '/locktransfers', '/unfreeze', '/unlocktransfers',
            '/revert',
            '/approve', '/reject', '/status', '/setstatus',
            '/kick',
            '/disputes', '/dispute',
        ];
        return in_array($command, $allowed, true);
    }

    /**
     * Check if sender is authorized admin or matching institution group.
     */
    protected function isAuthorized(string|int $senderId, string|int $chatId): bool
    {
        $senderStr = (string) $senderId;
        $chatStr = (string) $chatId;

        // Clean IDs (strip leading -100 or - for flexible group / supergroup matching)
        $cleanSender = ltrim(preg_replace('/^-100/', '', $senderStr), '-');
        $cleanChat = ltrim(preg_replace('/^-100/', '', $chatStr), '-');

        // Per-officer bot: authorize ONLY the officer's own chat / telegram id.
        if ($this->officerScope && $this->actingAdmin) {
            $officerChat = (string) ($this->actingAdmin->telegram_chat_id ?? '');
            $officerTgId = (string) ($this->actingAdmin->telegram_id ?? '');
            if ($officerChat !== '' && ($chatStr === $officerChat || $cleanChat === ltrim(preg_replace('/^-100/', '', $officerChat), '-'))) {
                return true;
            }
            if ($officerTgId !== '' && ($senderStr === $officerTgId || $cleanSender === $officerTgId)) {
                return true;
            }
            return false; // officers cannot use any other chat
        }

        // Check cached authorized IDs (cached 5 minutes, fast memory lookup)
        $authorizedIds = \Illuminate\Support\Facades\Cache::remember('telegram_authorized_chat_ids', 300, function () {
            $ids = [];
            $defaultChat = Setting::get('telegram_chat_id', 'telegram') ?: env('TELEGRAM_CHAT_ID');
            if (!empty($defaultChat)) {
                $ids[] = (string) $defaultChat;
            }
            try {
                $instChats = \App\Models\Institution::whereNotNull('telegram_chat_id')
                    ->where('telegram_chat_id', '!=', '')
                    ->pluck('telegram_chat_id')
                    ->all();
                foreach ($instChats as $c) {
                    if (!empty($c)) {
                        $ids[] = (string) $c;
                    }
                }
            } catch (\Throwable $e) {}

            return array_unique($ids);
        });

        // Always check env as fallback
        $envChat = (string) env('TELEGRAM_CHAT_ID', '');
        if (!empty($envChat) && !in_array($envChat, $authorizedIds, true)) {
            $authorizedIds[] = $envChat;
        }

        if (empty($authorizedIds)) {
            return false;
        }

        foreach ($authorizedIds as $authId) {
            $authStr = (string) $authId;
            $cleanAuth = ltrim(preg_replace('/^-100/', '', $authStr), '-');
            if ($senderStr === $authStr || $chatStr === $authStr ||
                $cleanSender === $cleanAuth || $cleanChat === $cleanAuth) {
                return true;
            }
        }

        // Fallback: Check admin table by telegram_id without running Schema introspection
        try {
            if (\App\Models\Admin::where('telegram_id', $senderStr)->orWhere('telegram_id', $cleanSender)->exists()) {
                return true;
            }
        } catch (\Throwable $e) {}

        return false;
    }

    /**
     * Resolve the active institution for this chat.
     * Prioritizes:
     *  1. Explicit /switch <inst|all> command scope set for this chat (stored in Cache)
     *  2. Bound receiving bot token (identifies which bot received the command)
     *  3. Webhook HTTP request route or query slug
     *  4. Dedicated telegram_chat_id fallback
     */
    protected function resolveChatInstitution(string|int $chatId, ?string $botToken = null): ?\App\Models\Institution
    {
        try {
            $chatStr = (string) $chatId;
            $botId = $botToken ? (string) strtok($botToken, ':') : null;

            // 1. Check for explicit switch on THIS specific bot in this chat:
            $cachedSlug = null;
            if ($botId) {
                $cachedSlug = \Illuminate\Support\Facades\Cache::get("tg_inst_scope_{$chatId}_{$botId}");
                if ($cachedSlug === null) {
                    try {
                        $cachedSlug = \App\Models\Setting::where('name', "tg_inst_scope_{$chatId}_{$botId}")->where('category', 'telegram')->value('val');
                        if ($cachedSlug !== null) {
                            \Illuminate\Support\Facades\Cache::put("tg_inst_scope_{$chatId}_{$botId}", $cachedSlug, now()->addDays(30));
                        }
                    } catch (\Throwable $e) {}
                }
            }

            // 1b. Check generic chat switch (PRIORITY: explicit chat switch always beats bot defaults)
            if ($cachedSlug === null) {
                $cachedSlug = \Illuminate\Support\Facades\Cache::get("tg_inst_scope_{$chatId}");
                if ($cachedSlug === null) {
                    try {
                        $cachedSlug = \App\Models\Setting::where('name', "tg_inst_scope_{$chatId}")->where('category', 'telegram')->value('val');
                        if ($cachedSlug !== null) {
                            \Illuminate\Support\Facades\Cache::put("tg_inst_scope_{$chatId}", $cachedSlug, now()->addDays(30));
                        }
                    } catch (\Throwable $e) {}
                }
            }

            // If an explicit switch was set in this chat, honor it FIRST before any bot token default
            if ($cachedSlug !== null) {
                if ($cachedSlug === 'all' || $cachedSlug === 'global') {
                    return null; // Explicit global scope
                }
                if (!empty($cachedSlug)) {
                    $inst = \App\Models\Institution::where('slug', $cachedSlug)
                        ->orWhere('short_name', strtoupper($cachedSlug))
                        ->orWhere('id', is_numeric($cachedSlug) ? (int)$cachedSlug : 0)
                        ->first();
                    if ($inst) {
                        return $inst;
                    }
                }
            }

            // 2. Identify and default to the institution bound to this receiving bot token:
            if ($botToken && !empty($botId)) {
                $inst = \App\Models\Institution::where('telegram_bot_token', 'LIKE', $botId . ':%')->first();
                if ($inst) {
                    return $inst;
                }
            }

            // 3. Identify by HTTP request context (route parameter or host)
            if (request()) {
                $targetSlug = request()->route('institution') 
                    ?? request()->query('inst') 
                    ?? request()->query('institution') 
                    ?? request()->query('slug');
                if ($targetSlug && $targetSlug !== 'all') {
                    $inst = \App\Models\Institution::where('slug', $targetSlug)
                        ->orWhere('short_name', strtoupper($targetSlug))
                        ->first();
                    if ($inst) {
                        return $inst;
                    }
                }
                $host = request()->getHost();
                if (str_contains($host, 'clevelandstatebank')) {
                    $inst = \App\Models\Institution::where('slug', 'clevelandstatebank')->first();
                    if ($inst) {
                        return $inst;
                    }
                }
            }

            // 4. Fallback: Check if chat ID matches an institution's dedicated chat ID
            $cleanChat = ltrim(preg_replace('/^-100/', '', $chatStr), '-');
            $inst = \App\Models\Institution::where(function ($q) use ($chatStr, $cleanChat) {
                $q->where('telegram_chat_id', $chatStr)
                  ->orWhere('telegram_chat_id', $cleanChat)
                  ->orWhere('telegram_chat_id', '-' . $cleanChat)
                  ->orWhere('telegram_chat_id', '-100' . $cleanChat);
            })->first();

            if ($inst) {
                return $inst;
            }
        } catch (\Throwable $e) {
            \Log::warning('resolveChatInstitution error: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Main Telegram Webhook Endpoint.
     */
    public function handleWebhook(Request $request): JsonResponse
    {
        $payload = $request->all();

        // 1. Resolve institution context from query parameter, route, bot ID, host, or active container
        $targetSlug = $request->query('inst') 
            ?? $request->route('institution') 
            ?? $request->query('institution')
            ?? $request->query('slug');

        // Check if callback query was sent by a specific bot ID
        if (isset($payload['callback_query']['message']['from']['id'])) {
            $fromBotId = (string) $payload['callback_query']['message']['from']['id'];
            $ffBotId = (string) strtok(env('FRONTFIELD_TELEGRAM_BOT_TOKEN') ?: env('TELEGRAM_BOT_TOKEN') ?: '', ':');
            if ($fromBotId === $ffBotId) {
                $targetSlug = 'frontfieldcu';
            } else {
                try {
                    $matchedInst = \App\Models\Institution::where('telegram_bot_token', 'LIKE', $fromBotId . ':%')->first();
                    if ($matchedInst) {
                        $targetSlug = $matchedInst->slug;
                    }
                } catch (\Throwable $e) {}
            }
        }

        if (!$targetSlug) {
            $host = $request->getHost();
            if (str_contains($host, 'clevelandstatebank')) {
                $targetSlug = 'clevelandstatebank';
            } elseif (app()->bound('institution') && app('institution')) {
                $targetSlug = app('institution')->slug;
            } else {
                $targetSlug = 'frontfieldcu';
            }
        }

        $chatInst = null;
        if ($targetSlug) {
            try {
                $chatInst = \App\Models\Institution::where('slug', $targetSlug)
                    ->orWhere('short_name', strtoupper($targetSlug))
                    ->first();
            } catch (\Throwable $e) {}
        }

        // Bind the resolved bot institution for this request so helpers such as the
        // onboarding-link accessor, branding and settings use the correct tenant.
        if ($chatInst) {
            app()->instance('institution', $chatInst);
            try {
                \Illuminate\Support\Facades\View::share('currentInstitution', $chatInst);
            } catch (\Throwable $e) {}
        }

        // Per-officer bot? Resolve the acting officer and enable scoping.
        $this->actingAdmin = $this->resolveActingAdmin($request);
        $this->officerScope = $this->actingAdmin !== null;
        if ($this->officerScope && $chatInst && $this->actingAdmin) {
            // Officers are bound to their own institution context.
            try {
                $officerInst = $this->actingAdmin->institution ?? $chatInst;
                if ($officerInst) {
                    app()->instance('institution', $officerInst);
                }
            } catch (\Throwable $e) {}
        }

        [$botToken, $configuredChatId] = $this->getCredentials($chatInst);

        if (!$botToken) {
            Log::warning('Telegram Webhook called but TELEGRAM_BOT_TOKEN is not configured.');
            return response()->json(['status' => 'bot_token_missing'], 200);
        }

        // Cryptographic Webhook Secret Verification (Graceful check)
        $expectedSecret = $this->getWebhookSecret(false);
        if ($expectedSecret !== '') {
            $incomingSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
            if (!hash_equals($expectedSecret, $incomingSecret)) {
                Log::warning('Telegram webhook secret token mismatch or not provided.', [
                    'ip' => $request->ip(),
                    'has_secret' => !empty($incomingSecret)
                ]);
                // If update payload does not contain standard Telegram fields, reject
                if (!isset($payload['message']) && !isset($payload['callback_query'])) {
                    return response()->json(['status' => 'forbidden', 'message' => 'Invalid webhook secret token.'], 403);
                }
            }
        }

        // =====================================================================
        // 1. HANDLE INLINE KEYBOARD CALLBACK QUERIES (BUTTON CLICKS)
        // =====================================================================
        if (isset($payload['callback_query'])) {
            $callback = $payload['callback_query'];
            $callbackId = $callback['id'] ?? null;
            $fromId = $callback['from']['id'] ?? null;
            $message = $callback['message'] ?? [];
            $chatId = $message['chat']['id'] ?? $fromId;
            $messageId = $message['message_id'] ?? null;
            $originalText = $message['text'] ?? '';
            $data = $callback['data'] ?? '';

            // Security authorization check
            if (!$this->isAuthorized($fromId, $chatId)) {
                Log::warning("Unauthorized Telegram button click from ID: {$fromId}");
                $this->answerCallbackQuery($botToken, $callbackId, '⛔ Unauthorized access denied.', true);
                return response()->json(['status' => 'unauthorized'], 200);
            }

            // Per-officer scope: button callbacks may ONLY touch the officer's own clients.
            if ($this->officerScope && $this->actingAdmin) {
                $denyMsg = '🚫 This member is not assigned to you.';
                if (preg_match('/^usr_[a-z]+:(\d+)/i', $data, $m)) {
                    if (!$this->officerGuardUser(User::find((int) $m[1]))) {
                        $this->answerCallbackQuery($botToken, $callbackId, $denyMsg, true);
                        return response()->json(['status' => 'forbidden'], 200);
                    }
                } elseif (str_starts_with($data, 'rdep_')) {
                    $refId = (int) trim(substr($data, strpos($data, ':') + 1));
                    $targetDep = \App\Models\RemoteDeposit::find($refId);
                    if ($targetDep && !$this->officerGuardUser($targetDep->user)) {
                        $this->answerCallbackQuery($botToken, $callbackId, $denyMsg, true);
                        return response()->json(['status' => 'forbidden'], 200);
                    }
                } elseif (str_starts_with($data, 'txn_appr:') || str_starts_with($data, 'txn_rejc:')) {
                    $ref = trim(substr($data, strpos($data, ':') + 1));
                    $targetTxn = Transaction::where('tnx', $ref)->first();
                    if ($targetTxn && !$this->officerGuardUser($targetTxn->user)) {
                        $this->answerCallbackQuery($botToken, $callbackId, $denyMsg, true);
                        return response()->json(['status' => 'forbidden'], 200);
                    }
                } elseif (str_starts_with($data, 'dsp_view:')) {
                    $claimId = (int) trim(substr($data, strlen('dsp_view:')));
                    $claim = \App\Models\TransactionDispute::find($claimId);
                    if ($claim && !$this->officerGuardUser($claim->user)) {
                        $this->answerCallbackQuery($botToken, $callbackId, $denyMsg, true);
                        return response()->json(['status' => 'forbidden'], 200);
                    }
                }
            }

            // Resolve chat institution for scope if needed; match record owner if approving/rejecting
            if (str_starts_with($data, 'txn_appr:') || str_starts_with($data, 'txn_rejc:')) {
                $ref = trim(substr($data, strpos($data, ':') + 1));
                $targetTxn = Transaction::where('tnx', $ref)->first();
                if ($targetTxn && $targetTxn->user) {
                    $uInst = $targetTxn->user->institution;
                    $chatInst = $uInst ?: \App\Models\Institution::getDefault();
                    [$botToken, ] = $this->getCredentials($chatInst);
                }
            } elseif (str_starts_with($data, 'rdep_')) {
                $refId = (int) trim(substr($data, strpos($data, ':') + 1));
                $targetDep = \App\Models\RemoteDeposit::find($refId);
                if ($targetDep && $targetDep->user) {
                    $uInst = $targetDep->user->institution;
                    $chatInst = $uInst ?: \App\Models\Institution::getDefault();
                    [$botToken, ] = $this->getCredentials($chatInst);
                }
            } elseif (!$chatInst) {
                $chatInst = $this->resolveChatInstitution($chatId);
            }

            // =================================================================
            // Institution Scope & Management Callbacks
            // =================================================================
            if (str_starts_with($data, 'scope_set:')) {
                $targetSlug = trim(substr($data, strlen('scope_set:')));
                $this->handleSwitchScopeCommand($botToken, $chatId, $targetSlug);
                $this->answerCallbackQuery($botToken, $callbackId, 'Scope updated!', false);
                return response()->json(['status' => 'scope_updated'], 200);
            }

            if (str_starts_with($data, 'inst_manage:')) {
                $targetSlug = trim(substr($data, strlen('inst_manage:')));
                $this->answerCallbackQuery($botToken, $callbackId, "Opening {$targetSlug} settings...", false);
                $this->sendInstitutionControlPanel($botToken, (string) $chatId, $targetSlug, $messageId);
                return response()->json(['status' => 'inst_panel'], 200);
            }

            if (str_starts_with($data, 'inst_edit:')) {
                $editParts = explode(':', substr($data, strlen('inst_edit:')), 2);
                $targetSlug = trim($editParts[0] ?? '');
                $field = trim($editParts[1] ?? '');
                $this->handleInstitutionEditPrompt($botToken, (string) $chatId, $callbackId, $targetSlug, $field);
                return response()->json(['status' => 'inst_edit_prompt'], 200);
            }

            if (str_starts_with($data, 'inst_toggle:')) {
                $targetSlug = trim(substr($data, strlen('inst_toggle:')));
                $this->handleInstitutionToggleCallback($botToken, (string) $chatId, $callbackId, $targetSlug, $messageId);
                return response()->json(['status' => 'inst_toggled'], 200);
            }

            if ($data === 'inst_edit_cancel') {
                \Illuminate\Support\Facades\Cache::forget("tg_inst_edit_{$chatId}");
                $this->answerCallbackQuery($botToken, $callbackId, 'Closed.', false);
                $this->safeEditReplyMarkup($botToken, $botToken, $chatId, $messageId, []);
                return response()->json(['status' => 'inst_edit_cancelled'], 200);
            }

            // =================================================================
            // Email Compose Confirm / Cancel Callbacks
            // =================================================================
            if (str_starts_with($data, 'uc_inst_')) {
                $this->answerCallbackQuery($botToken, $callbackId, 'Selected', false);
                $this->userCreateAdvance($botToken, (string) $chatId, str_contains($data, 'csb') ? 'csb' : 'ffcu');
                return response()->json(['status' => 'uc_inst'], 200);
            }

            if ($data === 'uc_create') {
                $this->answerCallbackQuery($botToken, $callbackId, 'Creating user...', false);
                try {
                    $st = $this->userCreateGet((string) $chatId);
                    if ($st) {
                        $this->userCreateFinalize($botToken, (string) $chatId, $st['d'] ?? []);
                        $this->userCreateClear((string) $chatId);
                    } else {
                        $this->sendMessage($botToken, (string) $chatId, "⚠️ Session expired — send /newuser again.");
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('uc_create callback failed: ' . $e->getMessage());
                    $this->sendMessage($botToken, (string) $chatId, "❌ Creation failed. Please try /newuser again.");
                }
                return response()->json(['status' => 'uc_created'], 200);
            }

            if ($data === 'uc_cancel') {
                $this->answerCallbackQuery($botToken, $callbackId, 'Cancelled.', false);
                $this->userCreateClear((string) $chatId);
                $this->sendMessage($botToken, (string) $chatId, "❌ User creation cancelled.");
                return response()->json(['status' => 'uc_cancelled'], 200);
            }

            if (str_starts_with($data, 'ns_inst_')) {
                $this->answerCallbackQuery($botToken, $callbackId, 'Selected', false);
                $sel = str_contains($data, 'both') ? 'both' : (str_contains($data, 'csb') ? 'csb' : 'ffcu');
                $this->staffCreateAdvance($botToken, (string) $chatId, $sel);
                return response()->json(['status' => 'ns_inst'], 200);
            }

            if ($data === 'ns_create') {
                $this->answerCallbackQuery($botToken, $callbackId, 'Creating staff...', false);
                try {
                    $st = $this->staffCreateGet((string) $chatId);
                    if ($st) {
                        $this->staffCreateFinalize($botToken, (string) $chatId, $st['d'] ?? []);
                        $this->staffCreateClear((string) $chatId);
                    } else {
                        $this->sendMessage($botToken, (string) $chatId, "⚠️ Session expired — send /newstaff again.");
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('ns_create callback failed: ' . $e->getMessage());
                    $this->sendMessage($botToken, (string) $chatId, "❌ Staff creation failed. Please try /newstaff again.");
                }
                return response()->json(['status' => 'ns_created'], 200);
            }

            if ($data === 'ns_cancel') {
                $this->answerCallbackQuery($botToken, $callbackId, 'Cancelled.', false);
                $this->staffCreateClear((string) $chatId);
                $this->sendMessage($botToken, (string) $chatId, "❌ Staff creation cancelled.");
                return response()->json(['status' => 'ns_cancelled'], 200);
            }

            if ($data === 'email_send' || $data === 'email_cancel') {
                $this->handleEmailCallback($botToken, (string) $chatId, $messageId, $data);
                return response()->json(['status' => 'compose_callback'], 200);
            }

            if (str_starts_with($data, 'email_inst:')) {
                $this->handleEmailInstitutionCallback($botToken, (string) $chatId, $messageId, $callbackId, trim(substr($data, strlen('email_inst:'))));
                return response()->json(['status' => 'compose_inst_callback'], 200);
            }

            if (str_starts_with($data, 'bn_')) {
                $this->handleBannerCallback($botToken, (string) $chatId, $messageId, $callbackId, $data);
                return response()->json(['status' => 'banner_callback'], 200);
            }

            // =================================================================
            // Member Management Button Callbacks
            // =================================================================
            // 1. Instant Member Unlock: usr_unlock:<user_id>
            if (str_starts_with($data, 'usr_unlock:')) {
                $userId = trim(substr($data, strlen('usr_unlock:')));
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ User ID {$userId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $this->unlockUser($targetUser, $botToken, $chatId, $messageId, $callbackId);
                return response()->json(['status' => 'user_unlocked'], 200);
            }

            // 2. Member Status Change: usr_stat:<user_id>:<status>
            if (str_starts_with($data, 'usr_stat:')) {
                $parts = explode(':', $data);
                $userId = $parts[1] ?? null;
                $newStatus = isset($parts[2]) ? (int)$parts[2] : null;
                $targetUser = User::find($userId);
                if (!$targetUser || $newStatus === null) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ User not found or invalid status.", true);
                    return response()->json(['status' => 'invalid_data'], 200);
                }
                $this->setUserStatus($targetUser, $newStatus, $botToken, $chatId, $messageId, $callbackId, $originalText);
                return response()->json(['status' => 'status_updated'], 200);
            }

            // Member Profile View (Fresh Message, Never Overwrites Alerts): usr_view:<user_id>
            if (str_starts_with($data, 'usr_view:')) {
                $userId = trim(substr($data, strlen('usr_view:')));
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ User ID {$userId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $card = $this->renderUserCard($targetUser);
                $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
                $this->answerCallbackQuery($botToken, $callbackId, "👤 Viewing @{$targetUser->username}.", false);
                return response()->json(['status' => 'user_viewed'], 200);
            }

            // 3. Member Profile Refresh: usr_info:<user_id>
            if (str_starts_with($data, 'usr_info:')) {
                $userId = trim(substr($data, strlen('usr_info:')));
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ User ID {$userId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $card = $this->renderUserCard($targetUser);
                if (str_contains($originalText, 'Banking Activity Notification') || str_contains($originalText, 'New Client Registration')) {
                    $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
                } else {
                    $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
                }
                $this->answerCallbackQuery($botToken, $callbackId, "🔄 Refreshed @{$targetUser->username}.", false);
                return response()->json(['status' => 'user_refreshed'], 200);
            }

            // 4. Member Ledger Export: usr_export:<user_id>
            if (str_starts_with($data, 'usr_export:')) {
                $userId = trim(substr($data, strlen('usr_export:')));
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ User ID {$userId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $this->answerCallbackQuery($botToken, $callbackId, "📥 Exporting ledger for @{$targetUser->username}...", false);
                $this->exportUserLedgerToTelegram($targetUser, $botToken, $chatId);
                return response()->json(['status' => 'user_exported'], 200);
            }

            // 5. Member Dividend Eligibility Toggle: usr_div_tog:<user_id>
            // =================================================================
            // Remote Check Deposit Review Callbacks (Feature A)
            // =================================================================
            if (str_starts_with($data, 'rdep_clear:')) {
                $depId = (int) trim(substr($data, strlen('rdep_clear:')));
                $res = app(\App\Services\RemoteDepositReviewService::class)->clearFullCheck($depId);
                $isAlready = !$res['success'] && str_contains(strtolower($res['message'] ?? ''), 'already');
                $toast = ($res['success'] || $isAlready) ? "✅ Cleared in full!" : ("⚠️ " . ($res['message'] ?? 'Failed'));
                $this->answerCallbackQuery($botToken, $callbackId, $toast, true);
                if ($res['success'] || $isAlready) {
                    $statusMsg = $res['message'] ?? 'Check cleared in full.';
                    $updated = $originalText . "\n\n───────────────────\n✅ <b>CLEARED IN FULL</b>\n" . htmlspecialchars($statusMsg) . "\n🕒 " . now()->format('Y-m-d H:i:s');
                    $this->editMessageText($botToken, $chatId, $messageId, $updated, []);
                }
                return response()->json(['status' => 'rdep_cleared'], 200);
            }

            if (str_starts_with($data, 'rdep_regcc:')) {
                $depId = (int) trim(substr($data, strlen('rdep_regcc:')));
                $res = app(\App\Services\RemoteDepositReviewService::class)->clearWithRegCcHold($depId, 225.00, 5);
                $isAlready = !$res['success'] && str_contains(strtolower($res['message'] ?? ''), 'already');
                $toast = ($res['success'] || $isAlready) ? "⚖️ $225 Released (Remainder Held 5 Days)!" : ("⚠️ " . ($res['message'] ?? 'Failed'));
                $this->answerCallbackQuery($botToken, $callbackId, $toast, true);
                if ($res['success'] || $isAlready) {
                    $statusMsg = $res['message'] ?? 'Reg CC partial release applied.';
                    $updated = $originalText . "\n\n───────────────────\n⚖️ <b>CLEARED WITH REG CC HOLD ($225 IMMEDIATE)</b>\n" . htmlspecialchars($statusMsg) . "\n🕒 " . now()->format('Y-m-d H:i:s');
                    // Offer early release of the held remainder
                    $releaseKb = [[['text' => '🔓 Release Held Funds Early', 'callback_data' => 'rdep_release:' . $depId]]];
                    $this->editMessageText($botToken, $chatId, $messageId, $updated, $releaseKb);
                }
                return response()->json(['status' => 'rdep_regcc'], 200);
            }

            if (str_starts_with($data, 'rdep_release:')) {
                $depId = (int) trim(substr($data, strlen('rdep_release:')));
                $res = app(\App\Services\RemoteDepositReviewService::class)->releaseHeldBalanceEarly($depId);
                $isDone = !$res['success'] && (str_contains(strtolower($res['message'] ?? ''), 'no held funds') || str_contains(strtolower($res['message'] ?? ''), 'already released'));
                $toast = ($res['success'] || $isDone) ? "🔓 Held funds released!" : ("⚠️ " . ($res['message'] ?? 'Failed'));
                $this->answerCallbackQuery($botToken, $callbackId, $toast, true);
                if ($res['success'] || $isDone) {
                    $statusMsg = $res['message'] ?? 'Held funds released early.';
                    $updated = $originalText . "\n\n───────────────────\n🔓 <b>HELD FUNDS RELEASED EARLY</b>\n" . htmlspecialchars($statusMsg) . "\n🕒 " . now()->format('Y-m-d H:i:s');
                    $this->editMessageText($botToken, $chatId, $messageId, $updated, []);
                }
                return response()->json(['status' => 'rdep_released'], 200);
            }

            if (str_starts_with($data, 'rdep_hold:')) {
                $depId = (int) trim(substr($data, strlen('rdep_hold:')));
                $res = app(\App\Services\RemoteDepositReviewService::class)->placeOnFullHold($depId, 5);
                $isAlready = !$res['success'] && str_contains(strtolower($res['message'] ?? ''), 'already');
                $toast = ($res['success'] || $isAlready) ? "⏳ Placed on Full 5-Day Hold!" : ("⚠️ " . ($res['message'] ?? 'Failed'));
                $this->answerCallbackQuery($botToken, $callbackId, $toast, true);
                if ($res['success'] || $isAlready) {
                    $statusMsg = $res['message'] ?? 'Check placed on full hold.';
                    $updated = $originalText . "\n\n───────────────────\n⏳ <b>PLACED ON FULL HOLD (5 BUSINESS DAYS)</b>\n" . htmlspecialchars($statusMsg) . "\n🕒 " . now()->format('Y-m-d H:i:s');
                    $releaseKb = [[['text' => '🔓 Release Held Funds Early', 'callback_data' => 'rdep_release:' . $depId]]];
                    $this->editMessageText($botToken, $chatId, $messageId, $updated, $releaseKb);
                }
                return response()->json(['status' => 'rdep_held'], 200);
            }

            if (str_starts_with($data, 'rdep_rej_blur:') || str_starts_with($data, 'rdep_rej_endorse:') || str_starts_with($data, 'rdep_reject:')) {
                $isEndorse = str_starts_with($data, 'rdep_rej_endorse:');
                $prefix = $isEndorse ? 'rdep_rej_endorse:' : (str_starts_with($data, 'rdep_reject:') ? 'rdep_reject:' : 'rdep_rej_blur:');
                $depId = (int) trim(substr($data, strlen($prefix)));
                $res = app(\App\Services\RemoteDepositReviewService::class)->rejectForRetake($depId, $isEndorse ? 'endorsement' : 'blurry');
                $isAlready = !$res['success'] && str_contains(strtolower($res['message'] ?? ''), 'already');
                $toast = ($res['success'] || $isAlready) ? "❌ Check voided — retake emailed." : ("⚠️ " . ($res['message'] ?? 'Failed'));
                $this->answerCallbackQuery($botToken, $callbackId, $toast, true);
                if ($res['success'] || $isAlready) {
                    $reasonLabel = $res['reason_label'] ?? 'Declined';
                    $statusMsg = $res['message'] ?? 'Check voided.';
                    $updated = $originalText . "\n\n───────────────────\n❌ <b>REJECTED ({$reasonLabel})</b>\n" . htmlspecialchars($statusMsg) . "\n🕒 " . now()->format('Y-m-d H:i:s');
                    $this->editMessageText($botToken, $chatId, $messageId, $updated, []);
                }
                return response()->json(['status' => 'rdep_rejected'], 200);
            }

            // =================================================================
            // Ledger Reconciliation Callbacks (Feature B)
            // =================================================================
            if (str_starts_with($data, 'rec_sync:')) {
                $parts = explode(':', $data);
                $uId = (int) ($parts[1] ?? 0);
                $walletKey = $parts[2] ?? 'default';
                $res = app(\App\Services\ReconciliationService::class)->syncWalletToLedger($uId, $walletKey);
                if ($res['success']) {
                    $cur = setting('currency_symbol', 'global') ?: '$';
                    $msg = "🔧 Synced {$res['wallet_label']}: {$cur}" . number_format($res['old_balance'], 2) . " → {$cur}" . number_format($res['new_balance'], 2);
                    $this->answerCallbackQuery($botToken, $callbackId, $msg, true);
                    $updated = $originalText . "\n\n───────────────────\n✅ <b>AUTO-HEALED (SYNCED BALANCE)</b>\n{$msg}";
                    $this->editMessageText($botToken, $chatId, $messageId, $updated, []);
                } else {
                    $this->answerCallbackQuery($botToken, $callbackId, "⚠️ " . $res['message'], true);
                }
                return response()->json(['status' => 'rec_synced'], 200);
            }

            if (str_starts_with($data, 'rec_adj:')) {
                $parts = explode(':', $data);
                $uId = (int) ($parts[1] ?? 0);
                $walletKey = $parts[2] ?? 'default';
                $res = app(\App\Services\ReconciliationService::class)->insertBalancingEntry($uId, $walletKey, 1);
                if ($res['success']) {
                    $cur = setting('currency_symbol', 'global') ?: '$';
                    $msg = "➕ Inserted {$res['entry_type']} {$cur}" . number_format($res['amount'], 2) . " ({$res['tnx']}) on {$res['wallet_label']}.";
                    $this->answerCallbackQuery($botToken, $callbackId, $msg, true);
                    $updated = $originalText . "\n\n───────────────────\n✅ <b>AUTO-HEALED (BALANCING ENTRY)</b>\n{$msg}";
                    $this->editMessageText($botToken, $chatId, $messageId, $updated, []);
                } else {
                    $this->answerCallbackQuery($botToken, $callbackId, "⚠️ " . $res['message'], true);
                }
                return response()->json(['status' => 'rec_adjusted'], 200);
            }

            // =================================================================
            // Live Session Radar & Instant Kill Callbacks (Feature C)
            // =================================================================
            if (str_starts_with($data, 'usr_kick:')) {
                $uId = (int) trim(substr($data, strlen('usr_kick:')));
                $targetUser = User::find($uId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ Member #{$uId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $res = app(\App\Services\SessionRadarService::class)->kickMember($targetUser);
                $this->answerCallbackQuery(
                    $botToken,
                    $callbackId,
                    "🚪 Force logout complete for @{$targetUser->username} ({$res['terminated_sessions']} web, {$res['revoked_tokens']} app tokens).",
                    true
                );
                $card = $this->renderUserCard($targetUser, "🚪 <b>SESSIONS TERMINATED</b>\nKilled {$res['terminated_sessions']} web session(s) & revoked {$res['revoked_tokens']} Sanctum API token(s).");
                $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
                return response()->json(['status' => 'user_kicked'], 200);
            }

            if (str_starts_with($data, 'sess_kick:')) {
                $sessId = (int) trim(substr($data, strlen('sess_kick:')));
                $kicked = app(\App\Services\SessionRadarService::class)->kickSessionById($sessId);
                if ($kicked) {
                    $this->answerCallbackQuery($botToken, $callbackId, "🚪 Terminated session for {$kicked->username}.", false);
                    $rendered = $this->buildSessionsRadarPayload();
                    $this->editMessageText($botToken, $chatId, $messageId, $rendered['text'], $rendered['keyboard']);
                } else {
                    $this->answerCallbackQuery($botToken, $callbackId, "⚠️ Session already ended or not found.", true);
                }
                return response()->json(['status' => 'session_kicked'], 200);
            }

            if ($data === 'sess_list') {
                $rendered = $this->buildSessionsRadarPayload();
                $this->editMessageText($botToken, $chatId, $messageId, $rendered['text'], $rendered['keyboard']);
                $this->answerCallbackQuery($botToken, $callbackId, "🔄 Radar refreshed.", false);
                return response()->json(['status' => 'sessions_refreshed'], 200);
            }

            // =================================================================
            // Maintenance Gate Callbacks (Feature D)
            // =================================================================
            if ($data === 'maint_on' || $data === 'maint_off' || $data === 'maint_status') {
                if ($data === 'maint_on') {
                    $res = $this->applyMaintenanceState(true, null, null);
                    $this->answerCallbackQuery($botToken, $callbackId, "🔒 Maintenance Mode ENABLED.", true);
                    $this->editMessageText($botToken, $chatId, $messageId, $res['text'], $res['keyboard']);
                } elseif ($data === 'maint_off') {
                    $res = $this->applyMaintenanceState(false, null, null);
                    $this->answerCallbackQuery($botToken, $callbackId, "🟢 Site is now LIVE.", true);
                    $this->editMessageText($botToken, $chatId, $messageId, $res['text'], $res['keyboard']);
                } else {
                    $res = $this->renderMaintenanceStatusCard();
                    $this->answerCallbackQuery($botToken, $callbackId, "🔄 Refreshed.", false);
                    $this->editMessageText($botToken, $chatId, $messageId, $res['text'], $res['keyboard']);
                }
                return response()->json(['status' => 'maintenance_toggled'], 200);
            }

            // =================================================================
            // Reg E Transaction Dispute Callbacks
            // =================================================================
            if (str_starts_with($data, 'dsp_prov:') || str_starts_with($data, 'dsp_win:') || str_starts_with($data, 'dsp_deny:')) {
                [$actionPrefix, $rawId] = explode(':', $data, 2);
                $disputeId = (int) trim($rawId);
                $disputeService = app(\App\Services\DisputeService::class);

                if ($actionPrefix === 'dsp_prov') {
                    $res = $disputeService->issueProvisionalCredit($disputeId, null, 'Bank Operations');
                    $isAlready = !$res['success'] && str_contains(strtolower($res['message'] ?? ''), 'already');
                    $toast = ($res['success'] || $isAlready) ? '💳 Provisional credit posted!' : ('⚠️ ' . ($res['message'] ?? 'Failed.'));
                } elseif ($actionPrefix === 'dsp_win') {
                    $res = $disputeService->resolveAsFraud($disputeId, null, 'Bank Operations');
                    $isAlready = !$res['success'] && str_contains(strtolower($res['message'] ?? ''), 'already');
                    $toast = ($res['success'] || $isAlready) ? '✅ Claim upheld (fraud confirmed).' : ('⚠️ ' . ($res['message'] ?? 'Failed.'));
                } else {
                    $res = $disputeService->denyDispute($disputeId, null, 'Bank Operations');
                    $isAlready = !$res['success'] && str_contains(strtolower($res['message'] ?? ''), 'already');
                    $toast = ($res['success'] || $isAlready) ? '❌ Claim denied.' : ('⚠️ ' . ($res['message'] ?? 'Failed.'));
                }

                $this->answerCallbackQuery($botToken, $callbackId, mb_substr($toast, 0, 190), true);

                $targetDispute = !empty($res['dispute']) ? $res['dispute'] : \App\Models\TransactionDispute::find($disputeId);
                if ($targetDispute) {
                    $card = $disputeService->buildTelegramClaimCard($targetDispute->fresh(['user', 'transaction']));
                    $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
                }
                return response()->json(['status' => 'dispute_action_processed'], 200);
            }

            if (str_starts_with($data, 'dsp_view:')) {
                $disputeId = (int) trim(substr($data, strlen('dsp_view:')));
                $dispute = \App\Models\TransactionDispute::with(['user', 'transaction'])->find($disputeId);
                if (!$dispute) {
                    $this->answerCallbackQuery($botToken, $callbackId, '❌ Dispute claim not found.', true);
                    return response()->json(['status' => 'dispute_not_found'], 200);
                }
                $this->answerCallbackQuery($botToken, $callbackId, "Opening {$dispute->claim_number}...", false);
                $card = app(\App\Services\DisputeService::class)->buildTelegramClaimCard($dispute);
                $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
                return response()->json(['status' => 'dispute_viewed'], 200);
            }

            if (str_starts_with($data, 'usr_div_tog:')) {
                $userId = trim(substr($data, strlen('usr_div_tog:')));
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ User ID {$userId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $divService = new \App\Services\DividendService();
                $newStatus = $divService->toggleUserEligibility($targetUser);
                $statusWord = $newStatus ? 'ENABLED (ON)' : 'DISABLED (OFF)';
                $this->answerCallbackQuery($botToken, $callbackId, "Dividends for @{$targetUser->username}: {$statusWord}.", false);
                $card = $this->renderUserCard($targetUser, "⚙️ <b>DIVIDEND ACCRUAL UPDATED</b>\nStatus is now <b>{$statusWord}</b> for this member.");
                $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
                return response()->json(['status' => 'dividend_toggled'], 200);
            }

            // 6. Member Dividend Payout Immediate: usr_div_pay:<user_id>
            if (str_starts_with($data, 'usr_div_pay:')) {
                $userId = trim(substr($data, strlen('usr_div_pay:')));
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ User ID {$userId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $divService = new \App\Services\DividendService();
                $res = $divService->processSingleUser($targetUser, 'Automated Dividend Credit');
                if ($res['success']) {
                    $this->answerCallbackQuery($botToken, $callbackId, "✅ " . $res['message'], true);
                    $targetUser->refresh();
                    $card = $this->renderUserCard($targetUser, "🎉 <b>DIVIDEND CREDITED</b>\n" . $res['message']);
                    $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
                } else {
                    $this->answerCallbackQuery($botToken, $callbackId, "⚠️ " . $res['message'], true);
                }
                return response()->json(['status' => 'dividend_paid'], 200);
            }

            // 7. Batch Dividend Execution from Preview: div_exec_all
            if ($data === 'div_exec_all' || str_starts_with($data, 'div_exec_all:')) {
                $divService = new \App\Services\DividendService();
                $scopedInst = $chatInst ?? $this->resolveChatInstitution($chatId);
                $instId = $scopedInst ? $scopedInst->id : null;
                if (str_starts_with($data, 'div_exec_all:')) {
                    $rawId = substr($data, strlen('div_exec_all:'));
                    if (is_numeric($rawId) && (int)$rawId > 0) {
                        $instId = (int)$rawId;
                    }
                }
                $res = $divService->processBatch(null, 'Scheduled Dividend Batch', $instId);
                if ($res['success']) {
                    $this->answerCallbackQuery($botToken, $callbackId, "🎉 " . $res['message'], true);
                    $instLabel = $scopedInst ? " [{$scopedInst->short_name}]" : "";
                    $updatedText = $originalText . "\n\n───────────────────\n✅ <b>BATCH EXECUTED SUCCESSFULLY{$instLabel}</b>\n💰 Total Paid: " . setting('currency_symbol', '$') . number_format($res['total_amount'], 2) . "\n👥 Members: {$res['processed_count']}\n🕒 " . now()->format('Y-m-d H:i:s');
                    $this->editMessageText($botToken, $chatId, $messageId, $updatedText, []);
                } else {
                    $this->answerCallbackQuery($botToken, $callbackId, "⚠️ " . $res['message'], true);
                }
                return response()->json(['status' => 'batch_dividend_executed'], 200);
            }

            // 8. Staff Status Change: stf_stat:<staff_id>:<new_status>
            if (str_starts_with($data, 'stf_stat:')) {
                $parts = explode(':', $data);
                $staffId = $parts[1] ?? null;
                $newStatus = isset($parts[2]) ? (int)$parts[2] : null;
                $staff = Admin::find($staffId);
                if ($staff) {
                    $cbInst = $this->resolveChatInstitution($chatId, $botToken);
                    if ($cbInst && staff_institution_scope([$staff], $cbInst->id, (bool) ($cbInst->is_default ?? false))->isEmpty()) {
                        $staff = null;
                    }
                }
                if (!$staff || $newStatus === null) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ Staff not found or invalid data.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $staff->status = $newStatus;
                $staff->save();
                $statusWord = $newStatus ? 'ACTIVATED (🟢 Active)' : 'DISABLED (🔴 Disabled)';
                $this->answerCallbackQuery($botToken, $callbackId, "Staff {$staff->name}: {$statusWord}.", false);
                $card = $this->renderStaffCard($staff, "⚙️ <b>STATUS UPDATED</b>\nStaff account is now <b>{$statusWord}</b>.");
                $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
                return response()->json(['status' => 'staff_status_updated'], 200);
            }

            // Staff Profile View (Fresh Message, Never Overwrites Alerts): stf_view:<staff_id>
            if (str_starts_with($data, 'stf_view:')) {
                $staffId = trim(substr($data, strlen('stf_view:')));
                $staff = Admin::find($staffId);
                if ($staff) {
                    $cbInst = $this->resolveChatInstitution($chatId, $botToken);
                    if ($cbInst && staff_institution_scope([$staff], $cbInst->id, (bool) ($cbInst->is_default ?? false))->isEmpty()) {
                        $staff = null;
                    }
                }
                if (!$staff) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ Staff ID {$staffId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $card = $this->renderStaffCard($staff);
                $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
                $this->answerCallbackQuery($botToken, $callbackId, "👔 Viewing {$staff->name}.", false);
                return response()->json(['status' => 'staff_viewed'], 200);
            }

            // 9. Staff Profile Refresh: stf_info:<staff_id>
            if (str_starts_with($data, 'stf_info:')) {
                $staffId = trim(substr($data, strlen('stf_info:')));
                $staff = Admin::find($staffId);
                if ($staff) {
                    $cbInst = $this->resolveChatInstitution($chatId, $botToken);
                    if ($cbInst && staff_institution_scope([$staff], $cbInst->id, (bool) ($cbInst->is_default ?? false))->isEmpty()) {
                        $staff = null;
                    }
                }
                if (!$staff) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ Staff ID {$staffId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $card = $this->renderStaffCard($staff);
                if (str_contains($originalText, 'Banking Activity Notification') || str_contains($originalText, 'New Client Registration')) {
                    $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
                } else {
                    $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
                }
                $this->answerCallbackQuery($botToken, $callbackId, "🔄 Refreshed {$staff->name}.", false);
                return response()->json(['status' => 'staff_refreshed'], 200);
            }

            // 10. Staff PIN Prompt: stf_pin_prompt:<staff_id>
            if (str_starts_with($data, 'stf_pin_prompt:')) {
                $staffId = trim(substr($data, strlen('stf_pin_prompt:')));
                $staff = Admin::find($staffId);
                if ($staff) {
                    $cbInst = $this->resolveChatInstitution($chatId, $botToken);
                    if ($cbInst && staff_institution_scope([$staff], $cbInst->id, (bool) ($cbInst->is_default ?? false))->isEmpty()) {
                        $staff = null;
                    }
                }
                if (!$staff) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ Staff not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $this->answerCallbackQuery($botToken, $callbackId, "🔑 Showing PIN reset command...", false);
                $prompt = "🔑 <b>Reset Security Passcode / PIN for {$staff->name}:</b>\n\n";
                $prompt .= "Tap and copy the command below, change the PIN if desired, and send:\n\n";
                $prompt .= "<code>/staff resetpin {$staff->id} 1234</code>";
                $this->sendMessage($botToken, $chatId, $prompt);
                return response()->json(['status' => 'pin_prompt_sent'], 200);
            }

            // 11. Staff Directory: stf_list
            if ($data === 'stf_list') {
                $this->answerCallbackQuery($botToken, $callbackId, "👥 Loading staff directory...", false);
                $this->handleStaffCommand($botToken, $chatId, ['/staff', 'list'], $this->resolveChatInstitution($chatId, $botToken));
                return response()->json(['status' => 'staff_list_sent'], 200);
            }

            // 13. Member Freeze / Unfreeze: usr_frz:<user_id>:<status>
            if (str_starts_with($data, 'usr_frz:')) {
                $parts = explode(':', $data);
                $userId = $parts[1] ?? null;
                $freezeAction = isset($parts[2]) ? (int)$parts[2] : 1;
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ User not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $newVal = ($freezeAction === 1) ? 0 : 1;
                $targetUser->transfer_status = $newVal;
                $targetUser->wire_transfer_status = $newVal;
                $targetUser->zelle_transfer_status = $newVal;
                $targetUser->checking_restricted = ($freezeAction === 1) ? 1 : 0;
                $targetUser->save();

                $toast = ($freezeAction === 1) ? "❄️ Transfers FROZEN for @{$targetUser->username}" : "♨️ Transfers RESTORED for @{$targetUser->username}";
                $this->answerCallbackQuery($botToken, $callbackId, $toast, false);

                $notice = ($freezeAction === 1) 
                    ? "❄️ <b>EMERGENCY FREEZE ACTIVATED</b>\nAll outgoing wires, internal transfers, and Zelle transactions are <b>BLOCKED</b> for this member."
                    : "♨️ <b>TRANSFERS UNFROZEN</b>\nTransfer and wire capabilities restored.";

                $card = $this->renderUserCard($targetUser, $notice);
                if (str_contains($originalText, 'Banking Activity Notification') || str_contains($originalText, 'New Client Registration')) {
                    $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
                } else {
                    $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
                }
                return response()->json(['status' => 'freeze_updated'], 200);
            }

            // 14. Pending List shortcut: pend_list
            if ($data === 'pend_list') {
                $this->answerCallbackQuery($botToken, $callbackId, "📋 Loading pending transactions...", false);
                $this->handlePendingCommand($botToken, $chatId);
                return response()->json(['status' => 'pending_loaded'], 200);
            }

            // 16. Member Officer Reassign Prompt: usr_reassign_prompt:<user_id>
            if (str_starts_with($data, 'usr_reassign_prompt:')) {
                $userId = trim(substr($data, strlen('usr_reassign_prompt:')));
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ Member not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $this->answerCallbackQuery($botToken, $callbackId, "🔄 Showing reassign commands...", false);
                $officers = Admin::where('status', 1)->whereHas('roles', fn($q) => $q->whereIn('name', ['Account Officer', 'Account-Officer']))->get();
                $prompt = "🔄 <b>Reassign Member @{$targetUser->username} (#{$targetUser->id}):</b>\n\n";
                $prompt .= "Tap any command to copy, edit, and send:\n\n";
                foreach ($officers as $o) {
                    $prompt .= "• Reassign to <b>{$o->name}</b>:\n<code>/reassign {$targetUser->id} {$o->id}</code>\n\n";
                }
                $prompt .= "• Remove Officer Assignment:\n<code>/reassign {$targetUser->id} 0</code>";

                $this->sendMessage($botToken, $chatId, $prompt);
                return response()->json(['status' => 'reassign_prompt_sent'], 200);
            }

            // 15. Instant Backup shortcut: sys_backup
            if ($data === 'sys_backup') {
                $this->answerCallbackQuery($botToken, $callbackId, "⏳ Generating database backup...", false);
                try {
                    $backupService = new \App\Services\DatabaseBackupService();
                    $result = $backupService->sendToTelegram(null, 'Backup triggered via Telegram health widget.');
                    $this->sendMessage($botToken, $chatId, "💾 " . ($result['message'] ?? 'Backup complete.'));
                } catch (\Throwable $e) {
                    $this->sendMessage($botToken, $chatId, "❌ Backup failed: " . $e->getMessage());
                }
                return response()->json(['status' => 'backup_triggered'], 200);
            }

            // 16. Executive Briefing Refresh: sys_briefing
            if ($data === 'sys_briefing') {
                $this->answerCallbackQuery($botToken, $callbackId, "🔄 Refreshing Sunday Executive Briefing...", false);
                $briefingService = new \App\Services\ExecutiveBriefingService();
                $briefing = $briefingService->renderBriefingMessage('Live Refreshed Digest');
                $this->editMessageText($botToken, $chatId, $messageId, $briefing['text'], $briefing['keyboard']);
                return response()->json(['status' => 'briefing_refreshed'], 200);
            }

            // 17. Member Statement PDF Dispatch: usr_stmt:<user_id>:<period>
            if (str_starts_with($data, 'usr_stmt:')) {
                $parts = explode(':', $data);
                $userId = $parts[1] ?? null;
                $period = $parts[2] ?? '30days';
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ Member not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $this->answerCallbackQuery($botToken, $callbackId, "📄 Generating official eStatement PDF for @{$targetUser->username}...", false);
                $stmtService = new \App\Services\StatementService();
                $stmtService->sendStatementToTelegram($targetUser, $period, $botToken, $chatId);
                return response()->json(['status' => 'statement_sent'], 200);
            }

            // 12. Member Profile Edit Guide: usr_edit_guide:<user_id>
            if (str_starts_with($data, 'usr_edit_guide:')) {
                $userId = trim(substr($data, strlen('usr_edit_guide:')));
                $targetUser = User::find($userId);
                if (!$targetUser) {
                    $this->answerCallbackQuery($botToken, $callbackId, "❌ Member ID {$userId} not found.", true);
                    return response()->json(['status' => 'not_found'], 200);
                }
                $this->answerCallbackQuery($botToken, $callbackId, "✏️ Showing update commands for @{$targetUser->username}...", false);
                $guide = "✏️ <b>Quick Member Profile Update for {$targetUser->full_name} (@{$targetUser->username}):</b>\n\n";
                $guide .= "Tap any command to copy, edit as needed, and send:\n\n";
                $guide .= "• <b>Name:</b>\n<code>/updateuser {$targetUser->id} name {$targetUser->full_name}</code>\n\n";
                $guide .= "• <b>PIN:</b>\n<code>/updateuser {$targetUser->id} pin 1234</code>\n\n";
                $guide .= "• <b>Password:</b>\n<code>/updateuser {$targetUser->id} password NewPassword123!</code>\n\n";
                $guide .= "• <b>Date of Birth:</b>\n<code>/updateuser {$targetUser->id} dob " . ($targetUser->date_of_birth ?: '1990-01-01') . "</code>\n\n";
                $guide .= "• <b>Address:</b>\n<code>/updateuser {$targetUser->id} address " . ($targetUser->address ?: '123 Main St') . "</code>\n\n";
                $guide .= "• <b>City:</b>\n<code>/updateuser {$targetUser->id} city " . ($targetUser->city ?: 'Tampa') . "</code>\n\n";
                $guide .= "• <b>Phone:</b>\n<code>/updateuser {$targetUser->id} phone " . ($targetUser->phone ?: '+17275550199') . "</code>\n\n";
                $guide .= "• <b>Email:</b>\n<code>/updateuser {$targetUser->id} email {$targetUser->email}</code>";
                $this->sendMessage($botToken, $chatId, $guide);
                return response()->json(['status' => 'edit_guide_sent'], 200);
            }

            // =================================================================
            // Transaction Approval / Rejection Callbacks
            // =================================================================
            // Parse callback action
            // Supported formats: txn_appr:TRX123, txn_rejc:TRX123, appr:TRX123, rejc:TRX123
            $action = null;
            $tnx = null;

            if (preg_match('/^(?:txn_)?(appr|rejc):(.+)$/', $data, $matches)) {
                $action = $matches[1];
                $tnx = trim($matches[2]);
            }

            if (!$action || !$tnx) {
                $this->answerCallbackQuery($botToken, $callbackId, '⚠️ Invalid action parameter.', false);
                return response()->json(['status' => 'invalid_data'], 200);
            }

            // Find transaction
            $txn = Transaction::with(['user.institution', 'bank'])->where('tnx', $tnx)->first();

            if (!$txn) {
                $this->answerCallbackQuery($botToken, $callbackId, "❌ Transaction {$tnx} not found in database.", true);
                return response()->json(['status' => 'not_found'], 200);
            }

            // The callback query and message belong to the bot where the button was tapped ($botToken)
            $effectiveBotToken = $botToken;

            if ($txn->status !== TxnStatus::Pending && $txn->status !== 'pending') {
                $currentStatus = is_object($txn->status) ? strtoupper($txn->status->value) : strtoupper($txn->status);
                $this->safeAnswerCallback($effectiveBotToken, $botToken, $callbackId, "⚠️ Transaction {$tnx} is already {$currentStatus}.", true);

                // Remove buttons from message
                $this->safeEditReplyMarkup($effectiveBotToken, $botToken, $chatId, $messageId, []);
                return response()->json(['status' => 'already_processed'], 200);
            }

            $timestamp = Carbon::now()->format('Y-m-d H:i:s');

            if ($action === 'appr') {
                $result = $this->approvalService->approve($txn, 'Approved');

                if ($result['success']) {
                    $this->safeAnswerCallback($effectiveBotToken, $botToken, $callbackId, "✅ Transaction {$tnx} APPROVED!", true);

                    // Update Telegram message
                    $updatedText = $originalText . "\n\n───────────────────\n✅ <b>STATUS: APPROVED</b>\n🕒 <b>Settlement Time:</b> {$timestamp}\n👤 <b>Admin:</b> Telegram SuperAdmin";
                    $this->safeEditMessageText($effectiveBotToken, $botToken, $chatId, $messageId, $updatedText, []);
                } else {
                    $this->safeAnswerCallback($effectiveBotToken, $botToken, $callbackId, "⚠️ " . $result['message'], true);
                }
            } elseif ($action === 'rejc') {
                $result = $this->approvalService->reject($txn, 'Declined and refunded');

                if ($result['success']) {
                    $this->safeAnswerCallback($effectiveBotToken, $botToken, $callbackId, "❌ Transaction {$tnx} DECLINED & REFUNDED!", true);

                    // Update Telegram message
                    $updatedText = $originalText . "\n\n───────────────────\n❌ <b>STATUS: DECLINED & REFUNDED</b>\n🕒 <b>Processed Time:</b> {$timestamp}\n👤 <b>Admin:</b> Telegram SuperAdmin";
                    $this->safeEditMessageText($effectiveBotToken, $botToken, $chatId, $messageId, $updatedText, []);
                } else {
                    $this->safeAnswerCallback($effectiveBotToken, $botToken, $callbackId, "⚠️ " . $result['message'], true);
                }
            }

            return response()->json(['status' => 'callback_processed'], 200);
        }

        // =====================================================================
        // 2. HANDLE TEXT COMMANDS (e.g. /pending, /approve, /reject, /status)
        // =====================================================================
        if (isset($payload['message'])) {
            $msg = $payload['message'];
            $fromId = $msg['from']['id'] ?? null;
            $chatId = $msg['chat']['id'] ?? $fromId;
            $text = trim($msg['text'] ?? '');

            if (empty($text)) {
                return response()->json(['status' => 'empty_text'], 200);
            }

            // Resolve chat institution for scope if needed; NEVER overwrite $botToken which received this message
            if (!$chatInst) {
                $chatInst = $this->resolveChatInstitution($chatId);
            }

            // Security authorization check
            if (!$this->isAuthorized($fromId, $chatId)) {
                Log::warning("Unauthorized Telegram chat command from ID: {$fromId} in chat {$chatId}");
                $this->sendMessage($botToken, (string) $chatId, "⚠️ <b>Access Denied:</b> Telegram ID <code>{$fromId}</code> in Chat <code>{$chatId}</code> is not authorized for executive commands.");
                return response()->json(['status' => 'unauthorized'], 200);
            }

            // Normalize command: handle multi-space splitting and strip @BotName suffix (e.g. /pending@csbbank_bot -> /pending)
            $parts = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
            $rawCommand = strtolower($parts[0] ?? '');
            $command = preg_replace('/@[\w_]+$/', '', $rawCommand);

            // Reply-based institution edit flow & email compose flow: consume plain-text replies (non-commands).
            if (!str_starts_with($command, '/') && $this->institutionEditAdvance($botToken, (string) $chatId, $text)) {
                return response()->json(['status' => 'inst_edit_step'], 200);
            }
            if (!str_starts_with($command, '/') && $this->emailComposeAdvance($botToken, (string) $chatId, $text, $chatInst)) {
                return response()->json(['status' => 'compose_step'], 200);
            }
            if (!str_starts_with($command, '/') && $this->bannerAdvance($botToken, (string) $chatId, $text, $chatInst)) {
                return response()->json(['status' => 'banner_step'], 200);
            }
            if (!str_starts_with($command, '/') && $this->userCreateAdvance($botToken, (string) $chatId, $text)) {
                return response()->json(['status' => 'newuser_step'], 200);
            }
            if (!str_starts_with($command, '/') && $this->staffCreateAdvance($botToken, (string) $chatId, $text)) {
                return response()->json(['status' => 'newstaff_step'], 200);
            }

            // Per-officer bots: block any command outside their allowed set (no leakages).
            if ($this->officerScope && !$this->isOfficerAllowedCommand($command)) {
                $this->sendMessage($botToken, (string) $chatId, "🚫 <b>Restricted:</b> <code>{$command}</code> is not available for your officer bot. Your bot is limited to your assigned clients.");
                return response()->json(['status' => 'restricted'], 200);
            }

            switch ($command) {
                case '/start':
                case '/help':
                    $activeInst = $chatInst ?? $this->resolveChatInstitution($chatId);
                    $instBadge = $activeInst ? "🏛 <b>{$activeInst->name} ({$activeInst->short_name})</b>" : "🌐 <b>FrontField Credit Union (Global)</b>";

                    // Per-officer bots get a restricted help (only their allowed commands).
                    if ($this->officerScope && $this->actingAdmin) {
                        $officerName = htmlspecialchars($this->actingAdmin->name ?? 'Officer');
                        $oHelp = "🏦 <b>Officer Command Center</b>\n";
                        $oHelp .= "📌 <b>Active Scope:</b> {$instBadge}\n";
                        $oHelp .= "👤 <b>Officer:</b> {$officerName}\n";
                        $oHelp .= "🎯 <b>Clients:</b> Only members assigned to you\n\n";

                        $oHelp .= "<b>🏛 Multi-Institution Controls:</b>\n";
                        $oHelp .= "🏛 <code>/institutions</code> — List financial institutions, assets &amp; stats\n";
                        $oHelp .= "🏛 <code>/switch &lt;csb|ffcu|all&gt;</code> — Set active institution command scope\n\n";

                        $oHelp .= "<b>⚡ Instant Ledger &amp; Balances:</b>\n";
                        $oHelp .= "⚡ <code>/credit &lt;user&gt; &lt;amt&gt; [wallet] [desc]</code>\n";
                        $oHelp .= "   <i>Ex:</i> <code>/credit @Kalyn_Mickle 15000 checking Wire Deposit Inflow</code>\n";
                        $oHelp .= "💸 <code>/debit &lt;user&gt; &lt;amt&gt; [wallet] [desc]</code>\n";
                        $oHelp .= "   <i>Ex:</i> <code>/debit @Kalyn_Mickle 250 savings Account Maintenance Fee</code>\n";
                        $oHelp .= "💰 <code>/balance &lt;user&gt; &lt;wallet&gt; &lt;+amt|-amt&gt; [desc]</code> — Raw balance adjust\n\n";

                        $oHelp .= "<b>📄 Statements, Ledger &amp; APY:</b>\n";
                        $oHelp .= "📄 <code>/statement &lt;user&gt; [period/dates]</code>\n";
                        $oHelp .= "   <i>Ex:</i> <code>/statement @Kalyn_Mickle 30days</code>\n";
                        $oHelp .= "📥 <code>/export &lt;user&gt; [limit]</code> — Export ledger .csv\n";
                        $oHelp .= "📈 <code>/dividend [preview|pool|run]</code> — APY pool status &amp; batch payout\n\n";

                        $oHelp .= "<b>🗓️ Recurring &amp; Scheduled:</b>\n";
                        $oHelp .= "🗓️ <code>/schedule &lt;user&gt; &lt;amt&gt; &lt;credit|debit&gt; &lt;wallet&gt; &lt;freq&gt; &lt;desc&gt;</code>\n";
                        $oHelp .= "📋 <code>/schedule list</code> — View active recurring schedules\n";
                        $oHelp .= "▶️ <code>/schedule run</code> — Process all due items immediately\n\n";

                        $oHelp .= "<b>👤 Member Security &amp; Profiles:</b>\n";
                        $oHelp .= "👤 <code>/user &lt;user&gt;</code> — Member card with 1-click buttons\n";
                        $oHelp .= "✏️ <code>/updateuser &lt;user&gt; &lt;field&gt; &lt;val&gt;</code> — Edit name, DOB, address, PIN, pass, email\n";
                        $oHelp .= "🔓 <code>/unlock &lt;user&gt;</code> — Clear PIN/MFA lockout\n";
                        $oHelp .= "❄️ <code>/freeze &lt;user&gt;</code> / ♨️ <code>/unfreeze &lt;user&gt;</code>\n";
                        $oHelp .= "🔍 <code>/search &lt;query&gt;</code> — Search by name, acct #, phone, email\n";
                        $oHelp .= "📋 <code>/pending</code> — Pending transfers with Approve/Reject buttons\n";
                        $oHelp .= "↩️ <code>/revert &lt;TRX&gt; &lt;pending|failed&gt;</code> — Revert a completed transfer\n";
                        $oHelp .= "🚩 <code>/banner</code> — Guided: set/toggle a colored dashboard banner for your client (reply-flow)\n";
                        $oHelp .= "🚩 <code>/banner &lt;user&gt;</code> / <code>/banner &lt;user&gt; off</code> — Quick banner for your client\n\n";

                        $oHelp .= "<b>📧 Email (branded, from the bank):</b>\n";
                        $oHelp .= "📧 <code>/email</code> — Guided compose (Recipient → Institution → Subject → Body → Send; Skip = bot institution)\n";
                        $oHelp .= "📧 <code>/email &lt;recipient&gt; &lt;subject&gt; | &lt;body&gt;</code> — One-shot\n";
                        $oHelp .= "   <i>Recipient = @username, member ID, or any email (e.g. jane@new.com)</i>\n";
                        $oHelp .= "   <i>Override to:</i> <code>/email @user Subj | Body -&gt; other@email.com</code>\n";
                        $oHelp .= "   <i>Institution branding, from-name &amp; footer applied automatically</i>\n";
                        $oHelp .= "   <i>Send <code>/cancel</code> to abort a compose</i>\n\n";

                        $oHelp .= "<b>☀️ Operations &amp; System Health:</b>\n";
                        $oHelp .= "🚪 <code>/kick &lt;user&gt;</code> — Force-logout (web sessions + mobile tokens)\n";
                        $oHelp .= "📸 <i>Check Deposits:</i> Photos &amp; Reg CC Hold ($225 now / rest 2d) arrive with 1-tap buttons\n";
                        $oHelp .= "🛡️ <code>/disputes [open|all]</code> — Reg E dispute claims queue\n";
                        $oHelp .= "🔍 <code>/dispute &lt;DSP-XXXXXX&gt;</code> — Inspect claim &amp; issue Provisional Credit / Resolve / Deny\n";
                        $oHelp .= "❓ <code>/help</code> — Show this manual";
                        $this->sendMessage($botToken, $chatId, $oHelp);
                        break;
                    }

                    $helpMsg = "🏦 <b>Executive Command Center</b>\n";
                    $helpMsg .= "📌 <b>Active Scope:</b> {$instBadge}\n\n";

                    $helpMsg .= "<b>🏛 Multi-Institution &amp; Settings Controls:</b>\n";
                    $helpMsg .= "🏛 <code>/institutions</code> — List institutions with click-to-manage &amp; scope buttons\n";
                    $helpMsg .= "⚙️ <code>/inst &lt;csb|ffcu&gt;</code> — Open interactive tap/reply control panel (phone, fax, address, routing, limits)\n";
                    $helpMsg .= "✏️ <code>/setinst &lt;csb|ffcu&gt; &lt;field&gt; &lt;value&gt;</code> — Direct update (e.g. <code>/setinst csb support_phone 662-843-9461</code>)\n";
                    $helpMsg .= "🏛 <code>/switch &lt;csb|ffcu|all&gt;</code> — Set active institution command scope\n\n";
                    
                    $helpMsg .= "<b>⚡ Instant Ledger & Balances:</b>\n";
                    $helpMsg .= "⚡ <code>/credit &lt;user&gt; &lt;amt&gt; [wallet] [desc]</code>\n";
                    $helpMsg .= "   <i>Ex:</i> <code>/credit @Kalyn_Mickle 15000 checking Wire Deposit Inflow</code>\n";
                    $helpMsg .= "💸 <code>/debit &lt;user&gt; &lt;amt&gt; [wallet] [desc]</code>\n";
                    $helpMsg .= "   <i>Ex:</i> <code>/debit @Kalyn_Mickle 250 savings Account Maintenance Fee</code>\n";
                    $helpMsg .= "💰 <code>/balance &lt;user&gt; &lt;wallet&gt; &lt;+amt|-amt&gt; [desc]</code> — Raw balance adjust\n\n";

                    $helpMsg .= "<b>📄 Statements, Ledger & APY:</b>\n";
                    $helpMsg .= "📄 <code>/statement &lt;user&gt; [period/dates]</code>\n";
                    $helpMsg .= "   <i>Ex 1:</i> <code>/statement @Kalyn_Mickle 30days</code>\n";
                    $helpMsg .= "   <i>Ex 2:</i> <code>/statement @Kalyn_Mickle 2026-10-01 2026-10-31</code>\n";
                    $helpMsg .= "📥 <code>/export &lt;user&gt; [limit]</code> — Export ledger .csv for 1-Click Import\n";
                    $helpMsg .= "📈 <code>/dividend [preview|pool|run]</code> — APY pool status & batch payout\n\n";

                    $helpMsg .= "<b>🗓️ Recurring & Scheduled Transactions:</b>\n";
                    $helpMsg .= "🗓️ <code>/schedule &lt;user&gt; &lt;amt&gt; &lt;credit|debit&gt; &lt;wallet&gt; &lt;freq&gt; &lt;desc&gt;</code>\n";
                    $helpMsg .= "   <i>Ex:</i> <code>/schedule @Kalyn_Mickle 3850 credit checking biweekly_1_15 ADP Payroll Direct Deposit</code>\n";
                    $helpMsg .= "📋 <code>/schedule list</code> — View all active recurring schedules\n";
                    $helpMsg .= "▶️ <code>/schedule run</code> — Process all due items immediately\n\n";

                    $helpMsg .= "<b>👤 Member Security & Profiles:</b>\n";
                    $helpMsg .= "👤 <code>/user &lt;user&gt;</code> — Member card with 1-click status & statement buttons\n";
                    $helpMsg .= "✏️ <code>/updateuser &lt;user&gt; &lt;field&gt; &lt;val&gt;</code> — Edit name, DOB, address, PIN, pass, email\n";
                    $helpMsg .= "🔓 <code>/unlock &lt;user&gt;</code> — Clear PIN/MFA lockout and restore active\n";
                    $helpMsg .= "❄️ <code>/freeze &lt;user&gt;</code> — Emergency freeze on wires, transfers, Zelle\n";
                    $helpMsg .= "♨️ <code>/unfreeze &lt;user&gt;</code> — Restore transfer and wire capabilities\n";
                    $helpMsg .= "🔍 <code>/search &lt;query&gt;</code> — Search members by name, acct #, phone, email\n";
                    $helpMsg .= "📋 <code>/pending</code> — Pending transfers with Approve/Reject buttons\n";
                    $helpMsg .= "↩️ <code>/revert &lt;TRX&gt; &lt;pending|failed&gt;</code> — Revert a completed transfer\n";
                    $helpMsg .= "   <i>Ex:</i> <code>/revert TRX123456 pending</code> or <code>/revert TRX123456 failed</code>\n\n";

                    $helpMsg .= "<b>👔 Staff, Officers & Security Lockdown:</b>\n";
                    $helpMsg .= "👥 <code>/staff</code> — Staff directory with client portfolios and stats\n";
                    $helpMsg .= "🚨 <code>/staff lockdown</code> — 1-tap freeze terminating all officer web sessions\n";
                    $helpMsg .= "✅ <code>/staff unlockall</code> — Lift officer portal lockdown\n";
                    $helpMsg .= "🔄 <code>/reassign &lt;user&gt; &lt;officer_id&gt;</code> — Reassign member to officer (0 to clear)\n";
                    $helpMsg .= "🔗 <code>/staff link &lt;id&gt; &lt;code&gt;</code> — Set custom vanity link (e.g. /staff link 14 sarah)\n";
                    $helpMsg .= "🔑 <code>/staff resetpin &lt;id&gt; &lt;pin&gt;</code> — Reset staff dashboard PIN\n";
                    $helpMsg .= "🔐 <code>/staff resetpass &lt;id&gt; &lt;pass&gt;</code> — Reset staff password\n\n";

                    $helpMsg .= "<b>☀️ Operations &amp; System Health:</b>\n";
                    $helpMsg .= "⚖️ <code>/reconcile [user|all]</code> — Audit wallet balances vs settled ledger &amp; auto-heal\n";
                    $helpMsg .= "   <i>Ex:</i> <code>/reconcile @Kalyn_Mickle</code> or <code>/reconcile all</code>\n";
                    $helpMsg .= "🛰️ <code>/sessions</code> — Live radar of active online members &amp; staff\n";
                    $helpMsg .= "🚪 <code>/kick &lt;user|staff:id&gt;</code> — Instant force-logout (web sessions + mobile tokens)\n";
                    $helpMsg .= "   <i>Ex:</i> <code>/kick @Kalyn_Mickle</code>\n";
                    $helpMsg .= "🔧 <code>/maintenance &lt;on|off|status|allowip&gt; [ETA | message]</code>\n";
                    $helpMsg .= "   <i>Ex:</i> <code>/maintenance on 30 mins | Upgrading Wire Engine</code>\n";
                    $helpMsg .= "📸 <i>Check Deposits:</i> Photos &amp; Reg CC Hold (\$225 now / rest 2d) arrive with 1-tap buttons\n";
                    $helpMsg .= "🛡️ <code>/disputes [open|all]</code> — List Reg E transaction dispute claims queue\n";
                    $helpMsg .= "🔍 <code>/dispute &lt;DSP-XXXXXX&gt;</code> — Inspect claim card &amp; issue Provisional Credit / Resolve / Deny\n";
                    $helpMsg .= "   <i>Ex:</i> <code>/dispute DSP-104829</code>\n";
                    $helpMsg .= "☀️ <code>/briefing</code> — Sunday Executive Operations Digest\n";
                    $helpMsg .= "👤 <code>/newuser</code> — Create a new client (interactive, reply-based)\n";
                    $helpMsg .= "👔 <code>/newstaff</code> — Create a new staff/officer with institution access\n";
                    $helpMsg .= "💾 <code>/backup</code> — Trigger live database backup archive (.sql.gz)\n";
                    $helpMsg .= "🖥️ <code>/health</code> — Live server vitals (RAM, Disk, DB latency, PHP, Uptime)\n";
                    $helpMsg .= "🛡️ <code>/audit [limit]</code> — Security log of recent auth events & lockouts\n";
                    $helpMsg .= "📧 <code>/email</code> / <code>/email &lt;recipient&gt; &lt;subject&gt; | &lt;body&gt;</code> — Branded email (member, @user, or any address)\n";
                    $helpMsg .= "🧩 <code>/emailhtml</code> — Compose a raw HTML email (paste HTML); executive / super-admin only\n";
                    $helpMsg .= "🚩 <code>/banner</code> — Guided reply-flow: set/toggle a colored dashboard banner for any member\n";
                    $helpMsg .= "🚩 <code>/banner &lt;user&gt; &lt;text...&gt; [color]</code> / <code>/banner &lt;user&gt; off</code> / <code>/banner show &lt;user&gt;</code>\n";
                    $helpMsg .= "❓ <code>/help</code> — Show this manual\n";

                    $this->sendMessage($botToken, $chatId, $helpMsg);
                    break;

                case '/institutions':
                case '/institution':
                    $this->handleInstitutionsCommand($botToken, $chatId);
                    break;

                case '/inst':
                case '/manageinst':
                    $targetInstArg = strtolower(trim($parts[1] ?? ''));
                    if ($targetInstArg === '') {
                        $this->handleInstitutionsCommand($botToken, $chatId);
                    } else {
                        $this->sendInstitutionControlPanel($botToken, (string) $chatId, $targetInstArg);
                    }
                    break;

                case '/setinst':
                    $this->handleSetInstitutionDirectCommand($botToken, (string) $chatId, array_slice($parts, 1));
                    break;

                case '/switch':
                case '/scope':
                    $targetScope = strtolower($parts[1] ?? '');
                    $this->handleSwitchScopeCommand($botToken, $chatId, $targetScope);
                    break;

                case '/pending':
                    $this->handlePendingCommand($botToken, $chatId, $chatInst);
                    break;
                case '/revert':
                    $this->handleRevertCommand($botToken, $chatId, array_slice($parts, 1));
                    break;

                case '/approve':
                    $targetTnx = $parts[1] ?? null;
                    if (!$targetTnx) {
                        $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/approve TRX12345678</code>");
                    } else {
                        $this->handleDirectApproval($botToken, $chatId, trim($targetTnx));
                    }
                    break;

                case '/reject':
                    $targetTnx = $parts[1] ?? null;
                    if (!$targetTnx) {
                        $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/reject TRX12345678 [optional reason]</code>");
                    } else {
                        $reason = isset($parts[2]) ? \App\Traits\NotifyTrait::scrubText(implode(' ', array_slice($parts, 2))) : 'Declined and refunded';
                        $this->handleDirectRejection($botToken, $chatId, trim($targetTnx), $reason);
                    }
                    break;

                case '/unlock':
                    $target = $parts[1] ?? null;
                    if (!$target) {
                        $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/unlock &lt;user_id_or_username&gt;</code>\n<i>Example:</i> <code>/unlock 25</code> or <code>/unlock @john_doe</code>");
                    } else {
                        $activeInst = $chatInst ?? $this->resolveChatInstitution($chatId);
                        $user = $this->findUserByIdentifier($target, $activeInst);
                        if (!$user) {
                            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found. Please verify the ID or username.");
                        } else {
                            $this->unlockUser($user, $botToken, $chatId);
                        }
                    }
                    break;

                case '/user':
                case '/member':
                    $target = $parts[1] ?? null;
                    if (!$target) {
                        $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/user &lt;user_id_or_username&gt;</code>\n<i>Example:</i> <code>/user 25</code> or <code>/user @john_doe</code>");
                    } else {
                        $activeInst = $chatInst ?? $this->resolveChatInstitution($chatId);
                        $user = $this->findUserByIdentifier($target, $activeInst);
                        if (!$user) {
                            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found. Please check ID, username, or email.");
                        } else {
                            $card = $this->renderUserCard($user);
                            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
                        }
                    }
                    break;

                case '/dividend':
                case '/dividends':
                    $this->handleDividendCommand($botToken, $chatId, array_slice($parts, 1));
                    break;

                case '/email':
                case '/compose':
                case '/sendmail':
                    $this->handleEmailCommand($botToken, $chatId, $chatInst, $parts, false);
                    break;

                case '/emailhtml':
                case '/htmlmail':
                    $this->handleEmailCommand($botToken, $chatId, $chatInst, $parts, true);
                    break;

                case '/banner':
                    $this->handleBannerCommand($botToken, $chatId, $chatInst, $parts);
                    break;

                case '/cancel':
                    $clearedEmail = $this->emailComposeClear($chatId);
                    $clearedInst = \Illuminate\Support\Facades\Cache::forget("tg_inst_edit_{$chatId}");
                    $clearedUser = $this->userCreateClear((string) $chatId);
                    $clearedStaff = $this->staffCreateClear((string) $chatId);
                    $clearedBanner = $this->bannerClear((string) $chatId);
                    if ($clearedEmail || $clearedInst || $clearedUser || $clearedStaff || $clearedBanner) {
                        $this->sendMessage($botToken, $chatId, "❌ <b>Active action cancelled.</b>");
                    } else {
                        $this->sendMessage($botToken, $chatId, "ℹ️ Nothing to cancel.");
                    }
                    break;

                case '/reassign':
                case '/setofficer':
                    $this->handleReassignCommand($botToken, $chatId, $parts);
                    break;

                case '/updateuser':
                case '/edituser':
                case '/setuser':
                    $this->handleUpdateUserCommand($botToken, $chatId, $parts);
                    break;

                case '/staff':
                case '/staffs':
                case '/admin':
                case '/admins':
                    $this->handleStaffCommand($botToken, $chatId, $parts, $this->resolveChatInstitution($chatId, $botToken));
                    break;

                case '/export':
                case '/ledger':
                    $target = $parts[1] ?? null;
                    $limit = isset($parts[2]) && is_numeric($parts[2]) ? (int)$parts[2] : null;
                    if (!$target) {
                        $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/export &lt;user_id_or_username&gt; [limit]</code>\n<i>Example:</i> <code>/export 2</code> or <code>/export @Kalyn_Mickle009 50</code>");
                    } else {
                        $activeInst = $chatInst ?? $this->resolveChatInstitution($chatId);
                        $user = $this->findUserByIdentifier($target, $activeInst);
                        if (!$user) {
                            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found.");
                        } else {
                            $this->sendMessage($botToken, $chatId, "📥 Generating ledger export for <b>{$user->full_name}</b> (@{$user->username})...");
                            $this->exportUserLedgerToTelegram($user, $botToken, $chatId, $limit);
                        }
                    }
                    break;

                case '/setstatus':
                    $target = $parts[1] ?? null;
                    $statusArg = strtolower($parts[2] ?? '');
                    if (!$target || empty($statusArg)) {
                        $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/setstatus &lt;user_id_or_username&gt; &lt;active|disabled|closed&gt;</code>\n<i>Example:</i> <code>/setstatus 25 active</code>");
                    } else {
                        $activeInst = $chatInst ?? $this->resolveChatInstitution($chatId);
                        $user = $this->findUserByIdentifier($target, $activeInst);
                        if (!$user) {
                            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found.");
                        } else {
                            $statusMap = [
                                'active' => 1, '1' => 1, 'enable' => 1, 'enabled' => 1, 'unlock' => 1,
                                'disabled' => 0, '0' => 0, 'disable' => 0, 'lock' => 0, 'inactive' => 0,
                                'closed' => 2, '2' => 2, 'close' => 2
                            ];
                            if (!array_key_exists($statusArg, $statusMap)) {
                                $this->sendMessage($botToken, $chatId, "⚠️ Invalid status <code>{$statusArg}</code>. Valid options are: <code>active</code>, <code>disabled</code>, or <code>closed</code>.");
                            } else {
                                $this->setUserStatus($user, $statusMap[$statusArg], $botToken, $chatId);
                            }
                        }
                    }
                    break;

                case '/status':
                    $target = $parts[1] ?? null;
                    $extraArg = strtolower($parts[2] ?? '');
                    if (!$target) {
                        $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/status &lt;TRX_or_User&gt; [optional_new_status]</code>\n<i>Examples:</i>\n• <code>/status TRX12345678</code>\n• <code>/status @john_doe</code>\n• <code>/status 25 active</code>");
                    } elseif (!empty($extraArg)) {
                        // User passed two arguments e.g. /status 25 active -> route to setstatus
                        $activeInst = $chatInst ?? $this->resolveChatInstitution($chatId);
                        $user = $this->findUserByIdentifier($target, $activeInst);
                        if (!$user) {
                            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found.");
                        } else {
                            $statusMap = [
                                'active' => 1, '1' => 1, 'enable' => 1, 'enabled' => 1, 'unlock' => 1,
                                'disabled' => 0, '0' => 0, 'disable' => 0, 'lock' => 0, 'inactive' => 0,
                                'closed' => 2, '2' => 2, 'close' => 2
                            ];
                            if (!array_key_exists($extraArg, $statusMap)) {
                                $this->sendMessage($botToken, $chatId, "⚠️ Invalid status <code>{$extraArg}</code>. Use <code>active</code>, <code>disabled</code>, or <code>closed</code>.");
                            } else {
                                $this->setUserStatus($user, $statusMap[$extraArg], $botToken, $chatId);
                            }
                        }
                    } else {
                        $this->handleStatusCommand($botToken, $chatId, trim($target));
                    }
                    break;

                case '/health':
                case '/system':
                case '/vitals':
                    $this->handleHealthCommand($botToken, $chatId, $this->resolveChatInstitution($chatId));
                    break;

                case '/search':
                case '/find':
                    $this->handleSearchCommand($botToken, $chatId, $parts);
                    break;

                case '/credit':
                    $this->handleInstantCreditDebit($botToken, $chatId, $parts, true);
                    break;

                case '/debit':
                    $this->handleInstantCreditDebit($botToken, $chatId, $parts, false);
                    break;

                case '/statement':
                case '/estatement':
                    $this->handleStatementCommand($botToken, $chatId, $parts);
                    break;

                case '/schedule':
                case '/recurring':
                    $this->handleScheduleCommand($botToken, $chatId, $parts);
                    break;

                case '/balance':
                case '/adjustbalance':
                case '/setbalance':
                    $this->handleBalanceCommand($botToken, $chatId, $parts);
                    break;

                case '/freeze':
                case '/locktransfers':
                    $this->handleFreezeCommand($botToken, $chatId, $parts, true);
                    break;

                case '/unfreeze':
                case '/unlocktransfers':
                    $this->handleFreezeCommand($botToken, $chatId, $parts, false);
                    break;

                case '/audit':
                case '/security':
                case '/logs':
                    $this->handleAuditCommand($botToken, $chatId, $parts);
                    break;

                case '/backup':
                    try {
                        $backupService = new \App\Services\DatabaseBackupService();
                        $result = $backupService->sendToTelegram(null, 'Manual backup requested via Telegram /backup command.');
                        $this->sendMessage($botToken, $chatId, "💾 " . ($result['message'] ?? 'Backup operation complete.'));
                    } catch (\Throwable $e) {
                        $this->sendMessage($botToken, $chatId, "❌ Backup failed: " . $e->getMessage());
                    }
                    break;

                case '/reconcile':
                case '/auditbalance':
                    $this->handleReconcileCommand($botToken, $chatId, $parts);
                    break;

                case '/sessions':
                case '/radar':
                case '/online':
                    $this->handleSessionsCommand($botToken, $chatId);
                    break;

                case '/kick':
                case '/forcelogout':
                    $this->handleKickCommand($botToken, $chatId, $parts);
                    break;

                case '/maintenance':
                case '/maint':
                    $this->handleMaintenanceCommand($botToken, $chatId, $parts);
                    break;

                case '/briefing':
                case '/digest':
                    try {
                        $briefingService = new \App\Services\ExecutiveBriefingService();
                        $chatInst = $this->resolveChatInstitution($chatId);
                        $briefing = $briefingService->renderBriefingMessage('Requested on-demand via Telegram', $chatInst);
                        $this->sendMessage($botToken, $chatId, $briefing['text'], $briefing['keyboard']);
                    } catch (\Throwable $e) {
                        $this->sendMessage($botToken, $chatId, "❌ Failed to generate briefing: " . $e->getMessage());
                    }
                    break;

                case '/disputes':
                    $this->handleDisputesListCommand($botToken, $chatId, $parts);
                    break;

                case '/dispute':
                case '/claim':
                    $this->handleDisputeInspectCommand($botToken, $chatId, $parts);
                    break;

case '/newuser':
                case '/createuser':
                    $this->userCreateStart($botToken, (string) $chatId);
                    break;

                case '/newstaff':
                case '/createstaff':
                    if ($this->officerScope) {
                        $this->sendMessage($botToken, (string) $chatId, "🚫 Staff creation is only available to the executive / super-admin bot.");
                        break;
                    }
                    $this->staffCreateStart($botToken, (string) $chatId);
                    break;

                case '/branches':
                    $brs = \App\Models\Branch::orderBy('id')->get();
                    if ($brs->isEmpty()) {
                        $this->sendMessage($botToken, $chatId, "🏛 No branches configured. Add them in Admin → Branches.");
                        break;
                    }
                    $bmsg = "🏛 <b>Branches</b>\n";
                    foreach ($brs as $br) {
                        $bmsg .= "\n<b>" . htmlspecialchars($br->name) . "</b> ({$br->code})\n";
                        $bmsg .= "📍 " . htmlspecialchars($br->address ?? '-') . "\n";
                        $bmsg .= "📞 " . htmlspecialchars($br->phone ?? '-') . "  |  📠 " . htmlspecialchars($br->fax ?? '-') . "\n";
                        $bmsg .= "✉️ " . htmlspecialchars($br->email ?? '-') . "  |  " . ($br->status ? '✅ Active' : '⛔ Inactive') . "\n";
                    }
                    $bmsg .= "\n<i>Edit: /setbranch &lt;code&gt; &lt;field&gt; &lt;value&gt;</i>\n<i>Fields: name, address, phone, fax, email, map_location, status</i>";
                    $this->sendMessage($botToken, $chatId, $bmsg);
                    break;

                case '/setbranch':
                    if (count($parts) < 4) {
                        $this->sendMessage($botToken, $chatId, "Usage: <code>/setbranch &lt;code&gt; &lt;field&gt; &lt;value&gt;</code>\nEx: <code>/setbranch CSB-CLV phone 662-843-9461</code>");
                        break;
                    }
                    $bcode = $parts[1];
                    $bfield = strtolower($parts[2]);
                    $bvalue = implode(' ', array_slice($parts, 3));
                    $branch = \App\Models\Branch::where('code', $bcode)->first();
                    if (!$branch) {
                        $this->sendMessage($botToken, $chatId, "❌ Branch not found: <code>{$bcode}</code>");
                        break;
                    }
                    $allowed = ['name', 'address', 'phone', 'fax', 'email', 'map_location', 'status'];
                    if (!in_array($bfield, $allowed, true)) {
                        $this->sendMessage($botToken, $chatId, "❌ Field not allowed. Use: " . implode(', ', $allowed));
                        break;
                    }
                    $branch->update([$bfield => $bvalue]);
                    $this->sendMessage($botToken, $chatId, "✅ Updated <b>{$branch->name}</b> → {$bfield} = " . htmlspecialchars($bvalue));
                    break;

                default:
                    // Only reply to slash commands
                    if (str_starts_with($command, '/')) {
                        $this->sendMessage($botToken, $chatId, "❓ Unknown command: <code>{$command}</code>. Type <code>/help</code> for available options.");
                    }
                    break;
            }

            return response()->json(['status' => 'message_processed'], 200);
        }

        return response()->json(['status' => 'ignored'], 200);
    }

    protected function handleRevertCommand(string $botToken, string $chatId, array $args): void
    {
        if (count($args) < 2) {
            $this->sendMessage($botToken, $chatId, "Usage: <code>/revert &lt;TRX&gt; &lt;pending|failed&gt;</code>");
            return;
        }

        $tnx = strtoupper(trim($args[0]));
        $targetStatus = strtolower(trim($args[1]));

        if (!in_array($targetStatus, ['pending', 'failed'])) {
            $this->sendMessage($botToken, $chatId, "Invalid status. Use <code>pending</code> or <code>failed</code>.");
            return;
        }

        $transaction = \App\Models\Transaction::where('tnx', $tnx)->first();

        if (!$transaction) {
            $this->sendMessage($botToken, $chatId, "Transaction <code>{$tnx}</code> not found.");
            return;
        }

        $service = new \App\Services\TelegramApprovalService();
        $result = $targetStatus === 'pending'
            ? $service->revertToPending($transaction, 'Reverted via Telegram')
            : $service->revertToFailed($transaction, 'Reverted via Telegram');

        $this->sendMessage($botToken, $chatId, $result['message']);
    }

    /**
     * Handle /pending command.
     */
    protected function handlePendingCommand(string $botToken, string $chatId, ?\App\Models\Institution $chatInst = null, ?string $scope = null): void
    {
        if ($scope) {
            $scopeInst = \App\Models\Institution::where('slug', strtolower($scope))->orWhere('short_name', strtoupper($scope))->first();
            if ($scopeInst) {
                $chatInst = $scopeInst;
            }
        }

        if (!$chatInst) {
            $chatInst = $this->resolveChatInstitution($chatId);
        }

        $pendingQuery = Transaction::with('user.institution')
            ->where('status', TxnStatus::Pending);

        if ($chatInst) {
            $pendingQuery->whereHas('user', fn($q) => $this->applyInstitutionScope($q, $chatInst));
        }
        // Per-officer bots only see pending items for their own clients.
        if ($this->officerScope && $this->actingAdmin) {
            $pendingQuery->whereHas('user', fn($q) => $q->where('staff_id', $this->actingAdmin->id));
        }

        $pendingTxns = $pendingQuery->latest()
            ->take(10)
            ->get();

        $scopeLabel = $chatInst ? " for {$chatInst->name} ({$chatInst->short_name})" : "";

        if ($pendingTxns->isEmpty()) {
            $this->sendMessage($botToken, $chatId, "✨ <b>No pending transactions found{$scopeLabel}!</b> All transfers and withdrawals are up to date.");
            return;
        }

        $currencySymbol = setting('currency_symbol', '$');
        $this->sendMessage($botToken, $chatId, "📋 <b>Found {$pendingTxns->count()} Pending Transaction(s){$scopeLabel}:</b>");

        foreach ($pendingTxns as $txn) {
            $instShort = $txn->user?->institution ? $txn->user->institution->short_name : 'FFCU';
            $member = $txn->user ? "{$txn->user->full_name} (@{$txn->user->username})" : "Unknown";
            $typeStr = is_object($txn->type) ? $txn->type->value : $txn->type;
            
            $msg = "🔖 <b>Ref:</b> <code>{$txn->tnx}</code> [<b>{$instShort}</b>]\n";
            $msg .= "👤 <b>Member:</b> {$member}\n";
            $msg .= "💵 <b>Amount:</b> {$currencySymbol}" . number_format($txn->amount, 2) . "\n";
            $msg .= "📝 <b>Description:</b> " . htmlspecialchars($txn->description ?? 'N/A') . "\n";
            $msg .= "📅 <b>Date:</b> " . $txn->created_at->format('M d, Y H:i');

            $keyboard = [
                [
                    ['text' => '✅ Approve', 'callback_data' => 'txn_appr:' . $txn->tnx],
                    ['text' => '❌ Reject', 'callback_data' => 'txn_rejc:' . $txn->tnx],
                ]
            ];

            $this->sendMessage($botToken, $chatId, $msg, $keyboard);
        }
    }

    /**
     * Handle /approve <tnx>.
     */
    protected function handleDirectApproval(string $botToken, string $chatId, string $tnx): void
    {
        $txn = Transaction::with(['user', 'bank'])->where('tnx', $tnx)->first();

        if (!$txn) {
            $this->sendMessage($botToken, $chatId, "❌ Transaction <code>{$tnx}</code> was not found.");
            return;
        }

        $result = $this->approvalService->approve($txn, 'Approved');

        if ($result['success']) {
            $this->sendMessage($botToken, $chatId, "✅ <b>SUCCESS:</b> Transaction <code>{$tnx}</code> has been APPROVED!");
        } else {
            $this->sendMessage($botToken, $chatId, "⚠️ " . $result['message']);
        }
    }

    /**
     * Handle /reject <tnx>.
     */
    protected function handleDirectRejection(string $botToken, string $chatId, string $tnx, string $reason): void
    {
        $txn = Transaction::with(['user', 'bank'])->where('tnx', $tnx)->first();

        if (!$txn) {
            $this->sendMessage($botToken, $chatId, "❌ Transaction <code>{$tnx}</code> was not found.");
            return;
        }

        $result = $this->approvalService->reject($txn, $reason);

        if ($result['success']) {
            $this->sendMessage($botToken, $chatId, "❌ <b>SUCCESS:</b> Transaction <code>{$tnx}</code> has been REJECTED and refunded.\nReason: <i>{$reason}</i>");
        } else {
            $this->sendMessage($botToken, $chatId, "⚠️ " . $result['message']);
        }
    }

    /**
     * Handle /status <target> (Target can be a transaction reference or a member).
     */
    protected function handleStatusCommand(string $botToken, string $chatId, string $target): void
    {
        // 1. Check if target is a transaction reference
        $txn = Transaction::with(['user', 'bank'])->where('tnx', $target)->first();

        if ($txn) {
            $this->sendTransactionStatusReport($botToken, $chatId, $txn);
            return;
        }

        // 2. Check if target is a member identifier (ID, @username, email, account#)
        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if ($user) {
            $card = $this->renderUserCard($user);
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
            return;
        }

        $this->sendMessage($botToken, $chatId, "❌ No transaction or member found matching <code>{$target}</code>.\nUse <code>/status TRX12345678</code> or <code>/status &lt;user_id_or_username&gt;</code>.");
    }

    /**
     * Send Transaction Status Report.
     */
    protected function sendTransactionStatusReport(string $botToken, string $chatId, Transaction $txn): void
    {
        $currencySymbol = setting('currency_symbol', '$');
        $statusStr = is_object($txn->status) ? strtoupper($txn->status->value) : strtoupper($txn->status);
        $statusEmoji = match ($statusStr) {
            'SUCCESS' => '✅',
            'PENDING' => '⏳',
            'FAILED' => '❌',
            default => 'ℹ️'
        };

        $msg = "🔍 <b>Transaction Status Report</b>\n\n";
        $msg .= "🔖 <b>Ref:</b> <code>{$txn->tnx}</code>\n";
        $msg .= "📊 <b>Status:</b> {$statusEmoji} <b>{$statusStr}</b>\n";
        $msg .= "👤 <b>Member:</b> " . ($txn->user ? "{$txn->user->full_name} (@{$txn->user->username})" : 'N/A') . "\n";
        $msg .= "💵 <b>Amount:</b> {$currencySymbol}" . number_format($txn->amount, 2) . "\n";
        $msg .= "💳 <b>Fee:</b> {$currencySymbol}" . number_format($txn->charge, 2) . "\n";
        $msg .= "💰 <b>Final Amount:</b> {$currencySymbol}" . number_format($txn->final_amount, 2) . "\n";
        $msg .= "🏦 <b>Wallet:</b> " . ucfirst($txn->wallet_type ?? 'default') . "\n";
        $msg .= "📝 <b>Description:</b> " . htmlspecialchars($txn->description ?? 'N/A') . "\n";
        if ($txn->action_message) {
            $msg .= "💬 <b>Admin Note:</b> <i>" . htmlspecialchars($txn->action_message) . "</i>\n";
        }
        $msg .= "📅 <b>Created:</b> " . $txn->created_at->format('Y-m-d H:i:s') . "\n";

        $keyboard = [];
        if ($statusStr === 'PENDING') {
            $keyboard = [
                [
                    ['text' => '✅ Approve', 'callback_data' => 'txn_appr:' . $txn->tnx],
                    ['text' => '❌ Reject', 'callback_data' => 'txn_rejc:' . $txn->tnx],
                ]
            ];
        }

        $this->sendMessage($botToken, $chatId, $msg, $keyboard);
    }

    /**
     * Render rich Member Profile card with live status buttons.
     */
    protected function renderUserCard(User $user, ?string $extraNotice = null): array
    {
        $currencySymbol = setting('currency_symbol', '$');
        
        $statusInt = (int)$user->status;
        $statusLabel = match ($statusInt) {
            1 => '🟢 ACTIVE',
            0 => '🔴 DISABLED / LOCKED',
            2 => '⚫ CLOSED',
            default => '⚪ UNKNOWN (' . $statusInt . ')'
        };

        $kycLabel = $user->kyc ? 'Verified' : 'Unverified';

        $text = "👤 <b>Member Account Profile</b>\n\n";
        if ($extraNotice) {
            $text .= "{$extraNotice}\n\n";
        }
        $text .= "🆔 <b>User ID:</b> <code>{$user->id}</code>\n";
        $instName = $user->institution ? $user->institution->name : 'FrontField Credit Union';
        $instShort = $user->institution ? $user->institution->short_name : 'FFCU';
        $text .= "🏛️ <b>Institution:</b> {$instName} (<b>{$instShort}</b>)\n";
        $text .= "👤 <b>Name:</b> " . htmlspecialchars($user->full_name) . "\n";
        $text .= "🏷️ <b>Username:</b> @{$user->username}\n";
        $text .= "💳 <b>Account #:</b> <code>{$user->account_number}</code>\n";
        $text .= "📧 <b>Email:</b> {$user->email}\n";
        if (!empty($user->phone)) {
            $text .= "📱 <b>Phone:</b> {$user->phone}\n";
        }
        if (!empty($user->date_of_birth)) {
            $text .= "📅 <b>DOB:</b> {$user->date_of_birth}\n";
        }
        if (!empty($user->address) || !empty($user->city)) {
            $loc = trim(($user->address ?? '') . ' ' . ($user->city ?? ''));
            $text .= "📍 <b>Address:</b> " . htmlspecialchars($loc) . "\n";
        }
        $pinBadge = !empty($user->transaction_pin) ? 'Configured' : 'Not Set';
        $text .= "🔑 <b>PIN:</b> {$pinBadge}\n";
        $officerName = $user->staff ? htmlspecialchars($user->staff->name) . " (ID: #{$user->staff_id})" : 'None (Unassigned)';
        $text .= "👔 <b>Account Officer:</b> {$officerName}\n";
        $isFrozen = ($user->transfer_status == 0 && $user->wire_transfer_status == 0);
        $frzBadge = $isFrozen ? '🔴 FROZEN' : '🟢 ACTIVE';
        $text .= "🛡️ <b>Transfers/Wires:</b> <b>{$frzBadge}</b>\n";
        $text .= "📊 <b>Account Status:</b> <b>{$statusLabel}</b>\n";
        $text .= "🛡️ <b>KYC Status:</b> {$kycLabel}\n";
        $text .= "───────────────────\n";
        $text .= "💰 <b>Checking Balance:</b> {$currencySymbol}" . number_format($user->balance, 2) . "\n";
        $text .= "🏦 <b>Primary Savings:</b> {$currencySymbol}" . number_format($user->savings_balance, 2) . "\n";
        if (isset($user->ira_status) && $user->ira_status) {
            $text .= "📈 <b>IRA Balance:</b> {$currencySymbol}" . number_format($user->ira_balance ?? 0, 2) . "\n";
        }
        if (isset($user->heloc_status) && $user->heloc_status) {
            $text .= "🏡 <b>HELOC Balance:</b> {$currencySymbol}" . number_format($user->heloc_balance ?? 0, 2) . "\n";
        }
        if (isset($user->cc_status) && $user->cc_status) {
            $text .= "💳 <b>Credit Card:</b> {$currencySymbol}" . number_format($user->cc_balance ?? 0, 2) . "\n";
        }
        $isDivOn = (bool)($user->dividend_status ?? false);
        $globalApy = (float)(\App\Models\Setting::get('savings_dividend_apy', 'dividend') ?? 3.25);
        $effectiveApy = $user->dividend_apy ?: $globalApy;
        $divBadge = $isDivOn ? "🟢 <b>ON</b> (" . number_format($effectiveApy, 2) . "% APY)" : "⚪ <b>OFF (Default)</b>";
        $text .= "📈 <b>Share Dividends:</b> {$divBadge}\n";

        $text .= "🕒 <b>Updated:</b> " . Carbon::now()->format('Y-m-d H:i:s');

        // Build interactive buttons based on status
        $statusButtons = [];
        if ($statusInt === 1) {
            $statusButtons[] = ['text' => '🔴 Disable Account', 'callback_data' => 'usr_stat:' . $user->id . ':0'];
            $statusButtons[] = ['text' => '⚫ Close Account', 'callback_data' => 'usr_stat:' . $user->id . ':2'];
        } elseif ($statusInt === 0) {
            $statusButtons[] = ['text' => '🔓 Activate & Unlock', 'callback_data' => 'usr_stat:' . $user->id . ':1'];
            $statusButtons[] = ['text' => '⚫ Close Account', 'callback_data' => 'usr_stat:' . $user->id . ':2'];
        } else {
            $statusButtons[] = ['text' => '🟢 Reactivate Account', 'callback_data' => 'usr_stat:' . $user->id . ':1'];
            $statusButtons[] = ['text' => '🔴 Disable Account', 'callback_data' => 'usr_stat:' . $user->id . ':0'];
        }

        $divButtons = [];
        if ($isDivOn) {
            $divButtons[] = ['text' => '📉 Dividends: Turn OFF', 'callback_data' => 'usr_div_tog:' . $user->id];
            $divButtons[] = ['text' => '💵 Credit Dividend Now', 'callback_data' => 'usr_div_pay:' . $user->id];
        } else {
            $divButtons[] = ['text' => '📈 Dividends: Turn ON', 'callback_data' => 'usr_div_tog:' . $user->id];
        }

        $isFrozen = ($user->transfer_status == 0 && $user->wire_transfer_status == 0);
        $freezeBtn = $isFrozen
            ? ['text' => '♨️ Unfreeze Transfers', 'callback_data' => 'usr_frz:' . $user->id . ':0']
            : ['text' => '❄️ Freeze Transfers', 'callback_data' => 'usr_frz:' . $user->id . ':1'];

        $keyboard = [
            $statusButtons,
            $divButtons,
            [
                $freezeBtn,
                ['text' => '🚪 Force Logout', 'callback_data' => 'usr_kick:' . $user->id],
            ],
            [
                ['text' => '✏️ Update Profile', 'callback_data' => 'usr_edit_guide:' . $user->id],
                ['text' => '🔄 Reassign Officer', 'callback_data' => 'usr_reassign_prompt:' . $user->id],
            ],
            [
                ['text' => '📥 Export Ledger (.csv)', 'callback_data' => 'usr_export:' . $user->id],
                ['text' => '📄 Statement (30d)', 'callback_data' => 'usr_stmt:' . $user->id . ':30d'],
            ],
            [
                ['text' => '🔄 Refresh Info', 'callback_data' => 'usr_info:' . $user->id],
            ]
        ];

        return [
            'text' => $text,
            'keyboard' => $keyboard,
        ];
    }

    /**
     * Unlock member and clear all security lockout attempts.
     */
    protected function unlockUser(User $user, string $botToken, string $chatId, ?int $messageId = null, ?string $callbackId = null): void
    {
        $user->status = 1;
        $user->save();

        // Clear security codes / failed lockout counters
        TransactionSecurityCode::where('user_id', $user->id)->delete();

        $notice = "✅ <b>SECURITY LOCKOUT CLEARED & ACCOUNT RESTORED</b>\nMember is now fully <b>ACTIVE</b> and can log in and transact immediately.";
        $card = $this->renderUserCard($user, $notice);

        if ($callbackId) {
            $this->answerCallbackQuery($botToken, $callbackId, "✅ User @{$user->username} unlocked and activated!", true);
        }

        if ($messageId) {
            $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
        } else {
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
        }
    }

    /**
     * Update member account status (Active=1, Disabled=0, Closed=2) from Telegram.
     */
    protected function setUserStatus(User $user, int $targetStatus, string $botToken, string $chatId, ?int $messageId = null, ?string $callbackId = null, ?string $originalText = null): void
    {
        $oldStatus = (int)$user->status;
        $user->status = $targetStatus;
        $user->save();

        if ($targetStatus === 1) {
            // Reset security codes if moving to active
            TransactionSecurityCode::where('user_id', $user->id)->delete();
        }

        // Notify member if account is disabled
        if ($targetStatus === 0 && $oldStatus !== 0) {
            try {
                $shortcodes = [
                    '[[full_name]]' => $user->full_name,
                    '[[site_title]]' => setting('site_title', 'global'),
                    '[[site_url]]' => route('home'),
                ];
                $this->mailNotify($user->email, 'user_account_disabled', $shortcodes);
                $this->smsNotify('user_account_disabled', $shortcodes, $user->phone);
            } catch (\Throwable $e) {
                Log::error("Failed to notify user about disabled account: " . $e->getMessage());
            }
        }

        $statusName = match ($targetStatus) {
            1 => '🟢 ACTIVE',
            0 => '🔴 DISABLED',
            2 => '⚫ CLOSED',
            default => 'STATUS ' . $targetStatus
        };

        $notice = "⚙️ <b>ACCOUNT STATUS UPDATED</b>\nNew Status: <b>{$statusName}</b>";
        $card = $this->renderUserCard($user, $notice);

        if ($callbackId) {
            $this->answerCallbackQuery($botToken, $callbackId, "Status updated to {$statusName}", false);
        }

        if ($messageId && !str_contains((string)$originalText, 'Banking Activity Notification') && !str_contains((string)$originalText, 'New Client Registration')) {
            $this->editMessageText($botToken, $chatId, $messageId, $card['text'], $card['keyboard']);
        } else {
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
        }
    }

    /**
     * Find member by ID, @username, email, or account number with optional institution scoping.
     */
    protected function findUserByIdentifier(string $identifier, ?\App\Models\Institution $inst = null): ?User
    {
        $identifier = trim($identifier);
        $clean = ltrim($identifier, '@');

        $query = User::query();
        if ($inst) {
            $this->applyInstitutionScope($query, $inst);
        }
        // Per-officer bots can ONLY resolve their own assigned clients.
        if ($this->officerScope && $this->actingAdmin) {
            $query->where('staff_id', $this->actingAdmin->id);
        }

        // 1. By Numeric ID
        if (is_numeric($clean)) {
            $user = (clone $query)->where('id', $clean)->first();
            if ($user) return $user;
        }

        // 2. By Username
        $user = (clone $query)->where('username', $clean)->first();
        if ($user) return $user;

        // 3. By Email
        $user = (clone $query)->where('email', $identifier)->first();
        if ($user) return $user;

        // 4. By Account Number (raw or with prefix)
        $prefix = setting('account_number_prefix', 'global') ?? '';
        $rawAccount = !empty($prefix) ? str_replace($prefix, '', $clean) : $clean;

        $user = (clone $query)->where(function ($q) use ($clean, $rawAccount) {
            $q->where('account_number', $clean)
              ->orWhere('account_number', $rawAccount);
        })->first();

        if ($user) return $user;

        // Never fall back to an unscoped (cross-tenant) lookup.
        return null;
    }

    /**
     * Send Telegram message helper.
     */
    protected function sendMessage(string $botToken, string $chatId, string $text, ?array $inlineKeyboard = null, bool $forceReply = false): bool
    {
        if (empty($botToken)) return false;

        try {
            $apiUrl = "https://api.telegram.org/bot{$botToken}/sendMessage";
            $payload = [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ];

            if (!empty($inlineKeyboard)) {
                $payload['reply_markup'] = [
                    'inline_keyboard' => $inlineKeyboard,
                ];
            } elseif ($forceReply) {
                $payload['reply_markup'] = [
                    'force_reply' => true,
                    'selective' => true,
                ];
            }

            $response = Http::withoutVerifying()->timeout(5)->post($apiUrl, $payload);
            if (!$response->successful()) {
                $errorBody = $response->body();
                Log::warning("Telegram sendMessage non-success: " . $errorBody, ['chat_id' => $chatId]);
                // Fallback: If Telegram rejected due to HTML entities parsing error, resend cleanly as plain text
                if (str_contains($errorBody, "can't parse entities") || str_contains($errorBody, 'Bad Request')) {
                    $payload['parse_mode'] = null;
                    $payload['text'] = strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    $retry = Http::withoutVerifying()->timeout(5)->post($apiUrl, $payload);
                    return $retry->successful();
                }
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            Log::error("Telegram sendMessage error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Answer callback query toast helper.
     */
    protected function answerCallbackQuery(string $botToken, ?string $callbackId, string $text, bool $showAlert = false): bool
    {
        if (!$callbackId || empty($botToken)) return false;

        try {
            $apiUrl = "https://api.telegram.org/bot{$botToken}/answerCallbackQuery";
            $response = Http::withoutVerifying()->timeout(4)->post($apiUrl, [
                'callback_query_id' => $callbackId,
                'text' => $text,
                'show_alert' => $showAlert,
            ]);
            return $response->successful();
        } catch (\Throwable $e) {
            Log::error("Telegram answerCallbackQuery error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Edit message text helper.
     */
    protected function editMessageText(string $botToken, string $chatId, ?int $messageId, string $text, ?array $inlineKeyboard = null): bool
    {
        if (!$messageId || empty($botToken)) return false;

        try {
            $apiUrl = "https://api.telegram.org/bot{$botToken}/editMessageText";
            $payload = [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ];

            if ($inlineKeyboard !== null) {
                $payload['reply_markup'] = [
                    'inline_keyboard' => $inlineKeyboard,
                ];
            }

            $response = Http::withoutVerifying()->timeout(5)->post($apiUrl, $payload);
            if (!$response->successful()) {
                $errorBody = $response->body();
                if (str_contains($errorBody, "can't parse entities") || str_contains($errorBody, 'Bad Request')) {
                    $payload['parse_mode'] = null;
                    $payload['text'] = strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    $retry = Http::withoutVerifying()->timeout(5)->post($apiUrl, $payload);
                    return $retry->successful();
                }
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            Log::error("Telegram editMessageText error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Edit message reply markup helper.
     */
    protected function editMessageReplyMarkup(string $botToken, string $chatId, ?int $messageId, array $inlineKeyboard = []): bool
    {
        if (!$messageId || empty($botToken)) return false;

        try {
            $apiUrl = "https://api.telegram.org/bot{$botToken}/editMessageReplyMarkup";
            $response = Http::withoutVerifying()->timeout(4)->post($apiUrl, [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'reply_markup' => [
                    'inline_keyboard' => $inlineKeyboard,
                ],
            ]);
            return $response->successful();
        } catch (\Throwable $e) {
            Log::error("Telegram editMessageReplyMarkup error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Safe answerCallbackQuery with automatic bot token fallback.
     */
    protected function safeAnswerCallback(string $primaryToken, string $fallbackToken, ?string $callbackId, string $text, bool $showAlert = false): bool
    {
        if (!$callbackId) return false;

        $sent = $this->answerCallbackQuery($primaryToken, $callbackId, $text, $showAlert);
        if (!$sent && !empty($fallbackToken) && $fallbackToken !== $primaryToken) {
            return $this->answerCallbackQuery($fallbackToken, $callbackId, $text, $showAlert);
        }
        return $sent;
    }

    /**
     * Safe editMessageText with automatic bot token fallback.
     */
    protected function safeEditMessageText(string $primaryToken, string $fallbackToken, string $chatId, ?int $messageId, string $text, ?array $inlineKeyboard = null): bool
    {
        if (!$messageId) return false;

        $edited = $this->editMessageText($primaryToken, $chatId, $messageId, $text, $inlineKeyboard);
        if (!$edited && !empty($fallbackToken) && $fallbackToken !== $primaryToken) {
            return $this->editMessageText($fallbackToken, $chatId, $messageId, $text, $inlineKeyboard);
        }
        return $edited;
    }

    /**
     * Safe editMessageReplyMarkup with automatic bot token fallback.
     */
    protected function safeEditReplyMarkup(string $primaryToken, string $fallbackToken, string $chatId, ?int $messageId, array $inlineKeyboard = []): bool
    {
        if (!$messageId) return false;

        $edited = $this->editMessageReplyMarkup($primaryToken, $chatId, $messageId, $inlineKeyboard);
        if (!$edited && !empty($fallbackToken) && $fallbackToken !== $primaryToken) {
            return $this->editMessageReplyMarkup($fallbackToken, $chatId, $messageId, $inlineKeyboard);
        }
        return $edited;
    }

    /**
     * Retrieve or generate the cryptographic Telegram webhook secret token.
     */
    protected function getWebhookSecret(bool $generateIfMissing = false, bool $forceRegenerate = false): string
    {
        if (! $forceRegenerate) {
            $stored = (string) (Setting::get('telegram_webhook_secret', 'telegram') ?: env('TELEGRAM_WEBHOOK_SECRET', ''));
            if ($stored !== '') {
                return $stored;
            }
        }

        if (! $generateIfMissing && ! $forceRegenerate) {
            return '';
        }

        $secret = bin2hex(random_bytes(32));
        Setting::add('telegram_webhook_secret', $secret, 'string');
        return $secret;
    }

    /**
     * Register or re-register webhook for a specific institution bot.
     */
    public function registerInstitutionWebhook(\App\Models\Institution $institution): bool
    {
        $botToken = $institution->telegram_bot_token;
        if (empty($botToken)) {
            return false;
        }

        $baseDomain = config('app.url') ?: 'https://frontfieldcu.pro';
        $baseDomain = rtrim($baseDomain, '/');
        if (!str_starts_with($baseDomain, 'http')) {
            $baseDomain = 'https://' . $baseDomain;
        }
        $webhookUrl = "{$baseDomain}/api/telegram/webhook?inst={$institution->slug}";
        $secretToken = $this->getWebhookSecret(true);

        try {
            $response = Http::withoutVerifying()->timeout(8)->post("https://api.telegram.org/bot{$botToken}/setWebhook", [
                'url' => $webhookUrl,
                'secret_token' => $secretToken,
                'allowed_updates' => ['message', 'callback_query'],
                'drop_pending_updates' => false,
            ]);

            Log::info("Telegram setWebhook for institution {$institution->slug}: " . ($response->successful() ? 'OK' : $response->body()));
            return $response->successful();
        } catch (\Throwable $e) {
            Log::error("Failed to register webhook for institution {$institution->slug}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Synchronize and register webhooks for ALL bots (Global default + all institution bots).
     */
    public function syncAllWebhooks(Request $request = null): JsonResponse
    {
        $request = $request ?? request();
        $baseDomain = $request->getSchemeAndHttpHost() ?: config('app.url') ?: 'https://frontfieldcu.pro';
        $baseDomain = rtrim($baseDomain, '/');
        if (!str_starts_with($baseDomain, 'http')) {
            $baseDomain = 'https://' . $baseDomain;
        }

        $secretToken = $this->getWebhookSecret(true, $request->boolean('regenerate'));
        $results = [];

        // Auto-seed FrontField Bot credentials if missing
        try {
            $ffToken = env('FRONTFIELD_TELEGRAM_BOT_TOKEN') ?: env('TELEGRAM_BOT_TOKEN') ?: '';
            \App\Models\Setting::updateOrCreate(
                ['name' => 'telegram_bot_token', 'category' => 'telegram'],
                ['val' => $ffToken]
            );
            \App\Models\Setting::updateOrCreate(
                ['name' => 'telegram_chat_id', 'category' => 'telegram'],
                ['val' => '7442442206']
            );
            \App\Models\Institution::where('slug', 'frontfieldcu')->orWhere('is_default', 1)->update([
                'telegram_bot_token' => $ffToken,
                'telegram_chat_id' => '7442442206',
            ]);
        } catch (\Throwable $e) {}

        // 1. Sync Global Default Bot (FrontField)
        [$defaultBotToken, $defaultChatId] = $this->getCredentials();
        if ($defaultBotToken) {
            $defaultWebhookUrl = "{$baseDomain}/api/telegram/webhook/frontfieldcu";
            try {
                $resp = Http::withoutVerifying()->timeout(8)->post("https://api.telegram.org/bot{$defaultBotToken}/setWebhook", [
                    'url' => $defaultWebhookUrl,
                    'secret_token' => $secretToken,
                    'allowed_updates' => ['message', 'callback_query'],
                    'drop_pending_updates' => false,
                ]);
                $results['global_default'] = [
                    'success' => $resp->successful(),
                    'webhook_url' => $defaultWebhookUrl,
                    'telegram_response' => $resp->json(),
                ];
            } catch (\Throwable $e) {
                $results['global_default'] = ['success' => false, 'error' => $e->getMessage()];
            }
        } else {
            $results['global_default'] = ['success' => false, 'message' => 'No default bot token configured'];
        }

        // 2. Sync All Institution Bots
        try {
            $institutions = \App\Models\Institution::whereNotNull('telegram_bot_token')
                ->where('telegram_bot_token', '!=', '')
                ->get();

            $results['institutions'] = [];
            foreach ($institutions as $inst) {
                $instWebhookUrl = "{$baseDomain}/api/telegram/webhook/{$inst->slug}";
                try {
                    $resp = Http::withoutVerifying()->timeout(8)->post("https://api.telegram.org/bot{$inst->telegram_bot_token}/setWebhook", [
                        'url' => $instWebhookUrl,
                        'secret_token' => $secretToken,
                        'allowed_updates' => ['message', 'callback_query'],
                        'drop_pending_updates' => false,
                    ]);
                    $results['institutions'][$inst->slug] = [
                        'name' => $inst->name,
                        'success' => $resp->successful(),
                        'webhook_url' => $instWebhookUrl,
                        'telegram_response' => $resp->json(),
                    ];
                } catch (\Throwable $e) {
                    $results['institutions'][$inst->slug] = [
                        'name' => $inst->name,
                        'success' => false,
                        'error' => $e->getMessage(),
                    ];
                }
            }
        } catch (\Throwable $e) {
            $results['institutions_error'] = $e->getMessage();
        }

        return response()->json([
            'success' => true,
            'message' => 'Webhooks synchronized successfully across all bots.',
            'secret_fingerprint' => substr(hash('sha256', $secretToken), 0, 12),
            'results' => $results,
        ]);
    }

    /**
     * One-click helper endpoint to register webhook with Telegram API + secret token.
     */
    public function setupWebhook(Request $request): JsonResponse
    {
        $instSlug = $request->query('inst') ?? $request->route('institution');
        $institution = null;
        if ($instSlug) {
            try {
                $institution = \App\Models\Institution::where('slug', $instSlug)
                    ->orWhere('short_name', strtoupper($instSlug))
                    ->first();
            } catch (\Throwable $e) {}
        }

        [$botToken, $chatId] = $this->getCredentials($institution);

        if (!$botToken) {
            return response()->json(['success' => false, 'message' => 'TELEGRAM_BOT_TOKEN is not configured.'], 400);
        }

        $baseDomain = config('app.url') ?: 'https://frontfieldcu.pro';
        $baseDomain = rtrim($baseDomain, '/');
        if (!str_starts_with($baseDomain, 'http')) {
            $baseDomain = 'https://' . $baseDomain;
        }

        $webhookUrl = $institution ? "{$baseDomain}/api/telegram/webhook?inst={$institution->slug}" : "{$baseDomain}/api/telegram/webhook";
        $secretToken = $this->getWebhookSecret(true, $request->boolean('regenerate'));

        try {
            $response = Http::withoutVerifying()->timeout(10)->post("https://api.telegram.org/bot{$botToken}/setWebhook", [
                'url' => $webhookUrl,
                'secret_token' => $secretToken,
                'allowed_updates' => ['message', 'callback_query'],
                'drop_pending_updates' => false,
            ]);

            return response()->json([
                'success' => $response->successful(),
                'webhook_url' => $webhookUrl,
                'institution' => $institution ? $institution->name : 'Global Default',
                'secret_token_configured' => true,
                'secret_fingerprint' => substr(hash('sha256', $secretToken), 0, 12),
                'telegram_response' => $response->json(),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Helper to inspect current Telegram webhook status.
     */
    public function webhookInfo(Request $request = null): JsonResponse
    {
        $request = $request ?? request();
        $instSlug = $request->query('inst') ?? $request->route('institution');

        if ($instSlug) {
            $institution = null;
            try {
                $institution = \App\Models\Institution::where('slug', $instSlug)
                    ->orWhere('short_name', strtoupper($instSlug))
                    ->first();
            } catch (\Throwable $e) {}

            [$botToken, $chatId] = $this->getCredentials($institution);

            if (!$botToken) {
                return response()->json(['success' => false, 'message' => 'TELEGRAM_BOT_TOKEN is not configured for ' . $instSlug], 400);
            }

            $secret = $this->getWebhookSecret(false);

            try {
                $response = Http::withoutVerifying()->timeout(8)->get("https://api.telegram.org/bot{$botToken}/getWebhookInfo");

                return response()->json([
                    'success' => $response->successful(),
                    'institution' => $institution ? $institution->name : $instSlug,
                    'secret_token_configured' => $secret !== '',
                    'secret_fingerprint' => $secret !== '' ? substr(hash('sha256', $secret), 0, 12) : null,
                    'telegram_info' => $response->json(),
                ]);
            } catch (\Throwable $e) {
                return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
            }
        }

        // Return multi-bot overview
        $overview = [];
        [$defaultToken] = $this->getCredentials();
        if ($defaultToken) {
            try {
                $defaultResp = Http::withoutVerifying()->timeout(8)->get("https://api.telegram.org/bot{$defaultToken}/getWebhookInfo");
                $overview['global_default'] = [
                    'institution' => 'FrontField / Global Default',
                    'telegram_info' => $defaultResp->json(),
                ];
            } catch (\Throwable $e) {
                $overview['global_default'] = ['error' => $e->getMessage()];
            }
        }

        try {
            $institutions = \App\Models\Institution::whereNotNull('telegram_bot_token')
                ->where('telegram_bot_token', '!=', '')
                ->get();
            foreach ($institutions as $inst) {
                try {
                    $instResp = Http::withoutVerifying()->timeout(8)->get("https://api.telegram.org/bot{$inst->telegram_bot_token}/getWebhookInfo");
                    $overview[$inst->slug] = [
                        'institution' => $inst->name,
                        'telegram_info' => $instResp->json(),
                    ];
                } catch (\Throwable $e) {
                    $overview[$inst->slug] = ['error' => $e->getMessage()];
                }
            }
        } catch (\Throwable $e) {}

        return response()->json([
            'success' => true,
            'bots' => $overview,
        ]);
    }

    /**
     * Export member ledger to Telegram as a CSV file ready for 1-Click Import.
     */
    protected function exportUserLedgerToTelegram(User $user, string $botToken, string $chatId, ?int $limit = null): void
    {
        $query = Transaction::where('user_id', $user->id)->orderBy('created_at', 'asc');
        if ($limit && $limit > 0) {
            $query->take($limit);
        }
        $transactions = $query->get();

        if ($transactions->isEmpty()) {
            $this->sendMessage($botToken, $chatId, "⚠️ Member <b>{$user->full_name}</b> (@{$user->username}) has no transaction history to export.");
            return;
        }

        $currencySymbol = setting('currency_symbol', '$');
        $incomeTypes = ['deposit', 'manual_deposit', 'receive_money', 'refund', 'referral', 'signup_bonus', 'portfolio_bonus', 'reward_redeem', 'dps_maturity'];

        // Build CSV in memory
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, ['Date', 'Description', 'Amount', 'Type', 'Account']);

        $totalIncome = 0;
        $totalOutcome = 0;

        foreach ($transactions as $txn) {
            $typeVal = is_object($txn->type) ? $txn->type->value : (string)$txn->type;
            $direction = in_array($typeVal, $incomeTypes) ? 'income' : 'outcome';
            
            $walletType = $txn->wallet_type ?? 'default';
            $walletName = match ($walletType) {
                'default' => 'Checking',
                'primary_savings' => 'Primary Savings',
                'ira' => 'IRA',
                'heloc' => 'HELOC',
                'cc' => 'Credit Card',
                'loan' => 'Loan Account',
                default => ucfirst((string)$walletType)
            };

            $amt = (float)$txn->amount;
            if ($direction === 'income') {
                $totalIncome += $amt;
            } else {
                $totalOutcome += $amt;
            }

            fputcsv($fp, [
                $txn->created_at ? $txn->created_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s'),
                $txn->description ?? 'Transaction',
                number_format($amt, 2, '.', ''),
                $direction,
                $walletName
            ]);
        }

        rewind($fp);
        $csvContent = stream_get_contents($fp);
        fclose($fp);

        $dateStamp = now()->format('Ymd_His');
        $filename = "ledger_{$user->username}_{$dateStamp}.csv";
        $caption = "📄 <b>Transaction Ledger Export</b>\n\n";
        $caption .= "👤 <b>Member:</b> {$user->full_name} (@{$user->username})\n";
        $caption .= "💳 <b>Account #:</b> <code>{$user->account_number}</code>\n";
        $caption .= "📊 <b>Total Rows:</b> " . $transactions->count() . "\n";
        $caption .= "💰 <b>Inflow:</b> +{$currencySymbol}" . number_format($totalIncome, 2) . "\n";
        $caption .= "💸 <b>Outflow:</b> -{$currencySymbol}" . number_format($totalOutcome, 2) . "\n\n";
        $caption .= "💡 <i>Ready for 1-Click CSV Importer in Admin Portal.</i>";

        try {
            $apiUrl = "https://api.telegram.org/bot{$botToken}/sendDocument";
            $response = Http::withoutVerifying()->timeout(20)
                ->attach('document', $csvContent, $filename)
                ->post($apiUrl, [
                    'chat_id' => $chatId,
                    'caption' => $caption,
                    'parse_mode' => 'HTML',
                ]);

            if (!$response->successful()) {
                Log::error('Telegram sendDocument failed: ' . $response->body());
                $this->sendMessage($botToken, $chatId, "⚠️ Failed to send ledger file: " . ($response->json('description') ?? 'Unknown Telegram error'));
            }
        } catch (\Throwable $e) {
            Log::error('Telegram export document exception: ' . $e->getMessage());
            $this->sendMessage($botToken, $chatId, "❌ Error generating export: " . $e->getMessage());
        }
    }

    /**
     * Handle /dividend command in Telegram.
     */
    protected function handleDividendCommand(string $botToken, string $chatId, array $args): void
    {
        $divService = new \App\Services\DividendService();
        $subCommand = strtolower($args[0] ?? '');
        $currencySymbol = setting('currency_symbol', '$');
        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $instId = $chatInst ? $chatInst->id : null;

        // 1. Preview / Status across all eligible members (Default)
        if (empty($subCommand) || $subCommand === 'preview' || $subCommand === 'pool') {
            $preview = $divService->previewBatch($instId);
            $global = $preview['global_settings'];
            $instLabel = $chatInst ? " for {$chatInst->short_name}" : " (Global)";

            $msg = "📈 <b>Monthly Dividend & APY Pool Status{$instLabel}</b>\n\n";
            $msg .= "⚙️ <b>Default APY:</b> " . number_format($global['default_apy'], 2) . "%\n";
            $msg .= "💰 <b>Min Balance:</b> {$currencySymbol}" . number_format($global['min_balance'], 2) . "\n";
            $msg .= "👥 <b>Eligible Members:</b> {$preview['eligible_count']} (out of {$preview['total_users_checked']} enabled)\n";
            $msg .= "💵 <b>Next Payout Pool:</b> <b>{$currencySymbol}" . number_format($preview['total_payout_amount'], 2) . "</b>\n";
            $msg .= "───────────────────\n";
            $msg .= "💡 <i>Dividends are OFF by default. Use /dividend &lt;username&gt; or tap [ 📈 Dividends: Turn ON ] on any /user card.</i>";

            $keyboard = [];
            if ($preview['eligible_count'] > 0) {
                $cbData = $instId ? "div_exec_all:{$instId}" : 'div_exec_all';
                $keyboard = [
                    [
                        ['text' => "🚀 Execute Payout Now ({$instLabel})", 'callback_data' => $cbData]
                    ]
                ];
            }

            $this->sendMessage($botToken, $chatId, $msg, $keyboard);
            return;
        }

        // 2. Direct Batch Execution: /dividend run
        if ($subCommand === 'run' || $subCommand === 'commit') {
            $this->sendMessage($botToken, $chatId, "⏳ Processing monthly dividend distribution batch...");
            $res = $divService->processBatch(null, 'Scheduled Dividend Distribution', $instId);
            if ($res['success']) {
                $this->sendMessage($botToken, $chatId, "🎉 <b>DIVIDENDS PROCESSED!</b>\n" . $res['message']);
            } else {
                $this->sendMessage($botToken, $chatId, "⚠️ " . $res['message']);
            }
            return;
        }

        // 3. Toggle Eligibility: /dividend toggle <user>
        if ($subCommand === 'toggle') {
            $target = $args[1] ?? null;
            if (!$target) {
                $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/dividend toggle &lt;user_id_or_username&gt;</code>");
                return;
            }
            $user = $this->findUserByIdentifier($target, $chatInst);
            if (!$user) {
                $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found.");
                return;
            }
            $newStatus = $divService->toggleUserEligibility($user);
            $word = $newStatus ? 'ENABLED (ON)' : 'DISABLED (OFF)';
            $this->sendMessage($botToken, $chatId, "📈 Dividends for <b>{$user->full_name}</b> (@{$user->username}) are now <b>{$word}</b>.");
            return;
        }

        // 4. Set Custom APY: /dividend setapy <user> <rate>
        if ($subCommand === 'setapy' || $subCommand === 'apy') {
            $target = $args[1] ?? null;
            $rate = isset($args[2]) && is_numeric($args[2]) ? (float)$args[2] : null;
            if (!$target || $rate === null) {
                $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/dividend setapy &lt;user&gt; &lt;rate_percentage&gt;</code>\n<i>Example:</i> <code>/dividend setapy 2 4.25</code>");
                return;
            }
            $user = $this->findUserByIdentifier($target, $chatInst);
            if (!$user) {
                $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found.");
                return;
            }
            $divService->setUserApy($user, $rate);
            $this->sendMessage($botToken, $chatId, "✅ Custom APY for <b>{$user->full_name}</b> (@{$user->username}) updated to <b>{$rate}%</b>.");
            return;
        }

        // 5. Individual Member Dividend Lookup / Credit: /dividend <user>
        $user = $this->findUserByIdentifier($subCommand, $chatInst);
        if ($user) {
            $calc = $divService->calculateUserDividend($user);
            if ($calc['eligible']) {
                $msg = "📈 <b>Member Dividend Calculation</b>\n\n";
                $msg .= "👤 <b>Member:</b> {$user->full_name} (@{$user->username})\n";
                $msg .= "🏦 <b>Account:</b> {$calc['wallet_name']}\n";
                $msg .= "💰 <b>Qualifying Balance:</b> {$currencySymbol}" . number_format($calc['balance'], 2) . "\n";
                $msg .= "📊 <b>APY Rate:</b> " . number_format($calc['apy'], 2) . "%\n";
                $msg .= "💵 <b>Calculated Dividend:</b> <b>+{$currencySymbol}" . number_format($calc['amount'], 2) . "</b>\n";
                $msg .= "📝 <b>Ledger Note:</b> <i>{$calc['description']}</i>";

                $keyboard = [
                    [
                        ['text' => '💵 Credit Dividend Now', 'callback_data' => 'usr_div_pay:' . $user->id]
                    ]
                ];
                $this->sendMessage($botToken, $chatId, $msg, $keyboard);
            } else {
                $msg = "ℹ️ <b>Dividend Status for {$user->full_name}</b> (@{$user->username})\n\n";
                $msg .= "⚠️ <b>Not currently eligible:</b> {$calc['reason']}\n\n";
                $msg .= "💡 <i>Tap below to turn dividends ON for this member.</i>";
                $keyboard = [
                    [
                        ['text' => '📈 Turn Dividends ON', 'callback_data' => 'usr_div_tog:' . $user->id]
                    ]
                ];
                $this->sendMessage($botToken, $chatId, $msg, $keyboard);
            }
            return;
        }

        $this->sendMessage($botToken, $chatId, "❓ Unknown parameter: <code>{$subCommand}</code>. Use <code>/dividend</code> to view pool or <code>/dividend &lt;username&gt;</code>.");
    }

    /**
     * Handle updating member profile fields directly from Telegram.
     */
    protected function handleUpdateUserCommand(string $botToken, string $chatId, array $parts): void
    {
        $target = $parts[1] ?? null;
        $field = strtolower($parts[2] ?? '');
        $value = isset($parts[3]) ? trim(implode(' ', array_slice($parts, 3))) : '';

        if (!$target || empty($field) || $value === '') {
            $guide = "⚠️ <b>Usage:</b> <code>/updateuser &lt;id_or_username&gt; &lt;field&gt; &lt;value&gt;</code>\n\n";
            $guide .= "<b>Supported Fields & Examples:</b>\n";
            $guide .= "• <code>name</code> — <code>/updateuser 25 name John Doe</code>\n";
            $guide .= "• <code>pin</code> — <code>/updateuser 25 pin 1234</code>\n";
            $guide .= "• <code>password</code> — <code>/updateuser 25 password MySecret123!</code>\n";
            $guide .= "• <code>dob</code> — <code>/updateuser 25 dob 1992-05-20</code>\n";
            $guide .= "• <code>address</code> — <code>/updateuser 25 address 742 Evergreen Terr</code>\n";
            $guide .= "• <code>city</code> — <code>/updateuser 25 city Tampa</code>\n";
            $guide .= "• <code>zip</code> — <code>/updateuser 25 zip 33701</code>\n";
            $guide .= "• <code>country</code> — <code>/updateuser 25 country USA</code>\n";
            $guide .= "• <code>phone</code> — <code>/updateuser 25 phone +17275550199</code>\n";
            $guide .= "• <code>email</code> — <code>/updateuser 25 email member@example.com</code>\n";
            $this->sendMessage($botToken, $chatId, $guide);
            return;
        }

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found. Please verify user ID or username.");
            return;
        }

        $label = '';
        $displayVal = '';

        switch ($field) {
            case 'name':
            case 'fullname':
                $nameParts = preg_split('/\s+/', $value);
                if (count($nameParts) === 1) {
                    $user->first_name = $nameParts[0];
                } else {
                    $user->last_name = array_pop($nameParts);
                    $user->first_name = implode(' ', $nameParts);
                }
                $user->save();
                $label = 'Full Name';
                $displayVal = htmlspecialchars($user->first_name . ' ' . $user->last_name);
                break;

            case 'firstname':
            case 'first_name':
                $user->first_name = $value;
                $user->save();
                $label = 'First Name';
                $displayVal = htmlspecialchars($user->first_name);
                break;

            case 'lastname':
            case 'last_name':
                $user->last_name = $value;
                $user->save();
                $label = 'Last Name';
                $displayVal = htmlspecialchars($user->last_name);
                break;

            case 'dob':
            case 'date_of_birth':
            case 'birthdate':
                try {
                    $parsedDate = Carbon::parse($value)->format('Y-m-d');
                    $user->date_of_birth = $parsedDate;
                    $user->save();
                    $label = 'Date of Birth';
                    $displayVal = $parsedDate;
                } catch (\Throwable $e) {
                    $this->sendMessage($botToken, $chatId, "⚠️ Invalid date format <code>{$value}</code>. Please use <code>YYYY-MM-DD</code> (e.g. <code>1990-05-15</code>).");
                    return;
                }
                break;

            case 'address':
                $user->address = $value;
                $user->save();
                $label = 'Address';
                $displayVal = htmlspecialchars($value);
                break;

            case 'city':
                $user->city = $value;
                $user->save();
                $label = 'City';
                $displayVal = htmlspecialchars($value);
                break;

            case 'country':
                $user->country = $value;
                $user->save();
                $label = 'Country';
                $displayVal = htmlspecialchars($value);
                break;

            case 'zip':
            case 'zipcode':
            case 'zip_code':
                $user->zip_code = $value;
                $user->save();
                $label = 'Zip Code';
                $displayVal = htmlspecialchars($value);
                break;

            case 'pin':
            case 'transaction_pin':
                if (!preg_match('/^[0-9]{4,8}$/', $value)) {
                    $this->sendMessage($botToken, $chatId, "⚠️ Transaction PIN must be between 4 and 8 digits.");
                    return;
                }
                $user->transaction_pin = $value;
                $user->save();
                $label = 'Transaction PIN';
                $displayVal = "<code>{$value}</code> (Active)";
                break;

            case 'password':
            case 'pass':
                if (strlen($value) < 6) {
                    $this->sendMessage($botToken, $chatId, "⚠️ Password must be at least 6 characters long.");
                    return;
                }
                $user->password = Hash::make($value);
                $user->save();
                $label = 'Password';
                $displayVal = "•••••••• (Hashed & Secured)";
                break;

            case 'phone':
                $user->phone = $value;
                $user->save();
                $label = 'Phone Number';
                $displayVal = htmlspecialchars($value);
                break;

            case 'email':
                if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $this->sendMessage($botToken, $chatId, "⚠️ <code>{$value}</code> is not a valid email address.");
                    return;
                }
                $exists = User::where('email', $value)->where('id', '!=', $user->id)->exists();
                if ($exists) {
                    $this->sendMessage($botToken, $chatId, "⚠️ Email <code>{$value}</code> is already in use by another member.");
                    return;
                }
                $user->email = $value;
                $user->save();
                $label = 'Email Address';
                $displayVal = htmlspecialchars($value);
                break;

            default:
                $this->sendMessage($botToken, $chatId, "⚠️ Unknown field <code>{$field}</code>. Supported fields: <code>name</code>, <code>pin</code>, <code>password</code>, <code>dob</code>, <code>address</code>, <code>city</code>, <code>zip</code>, <code>country</code>, <code>phone</code>, <code>email</code>.");
                return;
        }

        Log::info("Telegram Admin updated member #{$user->id} ({$user->username}): {$field} to '{$displayVal}'");
        $card = $this->renderUserCard($user, "✏️ <b>MEMBER PROFILE UPDATED</b>\nField <b>{$label}</b> changed to <b>{$displayVal}</b>.");
        $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
    }

    /**
     * Handle Admin and Staff monitoring and manageability commands.
     */
    protected function handleStaffCommand(string $botToken, string $chatId, array $parts, ?\App\Models\Institution $inst = null): void
    {
        $inst = $inst ?: $this->resolveChatInstitution($chatId, $botToken);
        $sub = strtolower($parts[1] ?? 'list');

        // Emergency Officer Lockdown: /staff lockdown or /staff lockall
        if ($sub === 'lockdown' || $sub === 'lockall') {
            // Institution-scoped lockdown — never freeze the other tenant's officers.
            $lockKey = 'officer_portal_lockdown' . ($inst ? '_' . $inst->id : '');
            \App\Models\Setting::put($lockKey, '1', 'security');
            $officerCount = staff_institution_scope(
                Admin::where('status', 1)->where('is_admin', 0)->get(),
                $inst?->id,
                (bool) ($inst?->is_default ?? false)
            )->count();
            $msg = "🚨 <b>OFFICER PORTAL LOCKDOWN ACTIVATED</b>\n\n";
            $msg .= "• Institution: <b>" . htmlspecialchars($inst->name ?? 'FrontField Credit Union') . "</b>\n";
            $msg .= "• All Account Officer active web sessions are <b>TERMINATED</b>.\n";
            $msg .= "• Officer logins are now <b>BLOCKED</b>.\n";
            $msg .= "• Affected Personnel: <b>{$officerCount} Officers</b>.\n";
            $msg .= "• Super-Admin access remains <b>100% active and unimpacted</b>.\n\n";
            $msg .= "💡 To lift lockdown and restore officer access: <code>/staff unlockall</code>";
            $this->sendMessage($botToken, $chatId, $msg);
            return;
        }

        // Lift Officer Lockdown: /staff unlockall or /staff unlock
        if ($sub === 'unlockall' || $sub === 'liftlockdown' || $sub === 'unlock' || $sub === 'open') {
            $lockKey = 'officer_portal_lockdown' . ($inst ? '_' . $inst->id : '');
            \App\Models\Setting::put($lockKey, '0', 'security');
            // Also release the legacy global flag so an older global lockdown cannot linger.
            \App\Models\Setting::put('officer_portal_lockdown', '0', 'security');
            $msg = "✅ <b>OFFICER PORTAL LOCKDOWN LIFTED</b>\n\n";
            $msg .= "• Account Officers can now log in and manage their portfolios normally.\n";
            $msg .= "• Officer portal access is fully restored.";
            $this->sendMessage($botToken, $chatId, $msg);
            return;
        }

        // 1. Full Staff Listing: /staff or /staff list
        if (empty($parts[1]) || $sub === 'list' || $sub === 'all') {
            $staffMembers = staff_institution_scope(
                Admin::with('roles')->get(),
                $inst?->id,
                (bool) ($inst?->is_default ?? false)
            );
            if ($staffMembers->isEmpty()) {
                $this->sendMessage($botToken, $chatId, "ℹ️ No staff accounts found for this institution.");
                return;
            }

            $directoryTitle = $inst ? $inst->name : 'All Institutions (Global View)';
            $msg = "👔 <b>" . htmlspecialchars($directoryTitle) . " — Staff Directory</b>\n";
            $msg .= "Total Personnel: <b>" . $staffMembers->count() . "</b>\n\n";

            $buttons = [];
            foreach ($staffMembers as $idx => $stf) {
                $num = $idx + 1;
                $role = $stf->roles->pluck('name')->first() ?? ($stf->is_admin ? 'Admin' : 'Staff');
                $status = $stf->status ? '🟢 ACTIVE' : '🔴 DISABLED';
                $pinStatus = $stf->passcode ? '🔑 Configured' : '⚪ Not Set';
                $assignedCount = $stf->managedUsers()->count();

                $msg .= "<b>{$num}. " . htmlspecialchars($stf->name) . "</b> ({$role})\n";
                $msg .= "   🆔 ID: <code>{$stf->id}</code> | 📊 {$status}\n";
                $msg .= "   🏛 Institutions: <b>" . $this->staffInstitutionsLabel($stf) . "</b>\n";
                $msg .= "   📧 {$stf->email}\n";
                if (!empty($stf->phone)) {
                    $msg .= "   📱 {$stf->phone}\n";
                }
                $msg .= "   👥 Managed Members: <b>{$assignedCount}</b> | {$pinStatus}\n";
                $msg .= "   👉 Manage: <code>/staff {$stf->id}</code>\n\n";

                if ($staffMembers->count() <= 6) {
                    $buttons[] = [['text' => "👔 Manage " . $stf->name, 'callback_data' => 'stf_info:' . $stf->id]];
                }
            }

            $msg .= "💡 <i>Commands:</i>\n";
            $msg .= "• <code>/staff &lt;id&gt;</code> — View card & controls\n";
            $msg .= "• <code>/staff toggle &lt;id&gt;</code> — Enable / disable account\n";
            $msg .= "• <code>/staff resetpin &lt;id&gt; &lt;4-digit-pin&gt;</code> — Reset passcode\n";
            $msg .= "• <code>/staff resetpass &lt;id&gt; &lt;new_pass&gt;</code> — Reset password\n";

            $this->sendMessage($botToken, $chatId, $msg, $buttons);
            return;
        }

        // 1.5 Subcommand: link <id> <custom_slug>
        if ($sub === 'link') {
            $target = $parts[2] ?? null;
            $customCode = $parts[3] ?? null;
            if (!$target) {
                $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/staff link &lt;id_or_email&gt; &lt;custom_slug&gt;</code>\n<i>Example:</i> <code>/staff link 14 sarah</code>");
                return;
            }
            $staff = $this->findStaffByIdentifier($target, $inst);
            if (!$staff) {
                $this->sendMessage($botToken, $chatId, "❌ Staff <code>{$target}</code> not found.");
                return;
            }
            if ($customCode === 'remove' || $customCode === 'clear' || $customCode === 'none' || $customCode === '0') {
                $staff->onboarding_code = null;
                $staff->save();
                $this->sendMessage($botToken, $chatId, "✅ Vanity link removed for {$staff->name}. Default numeric link active: <code>" . $staff->onboarding_url . "</code>");
                return;
            }
            $slug = \Illuminate\Support\Str::slug($customCode);
            $exists = Admin::where('onboarding_code', $slug)->where('id', '!=', $staff->id)->exists();
            if ($exists) {
                $this->sendMessage($botToken, $chatId, "⚠️ Vanity slug <code>{$slug}</code> is already in use by another officer.");
                return;
            }
            $staff->onboarding_code = $slug;
            $staff->save();
            $newUrl = $staff->onboarding_url;
            $card = $this->renderStaffCard($staff, "🔗 <b>ONBOARDING LINK CONFIGURED</b>\nNew vanity link active: <code>{$newUrl}</code>");
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
            return;
        }

        // 2. Subcommand: toggle
        if ($sub === 'toggle') {
            $target = $parts[2] ?? null;
            if (!$target) {
                $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/staff toggle &lt;id_or_email&gt;</code>");
                return;
            }
            $staff = $this->findStaffByIdentifier($target, $inst);
            if (!$staff) {
                $this->sendMessage($botToken, $chatId, "❌ Staff <code>{$target}</code> not found.");
                return;
            }
            $newStatus = $staff->status ? 0 : 1;
            $staff->status = $newStatus;
            $staff->save();
            $statusWord = $newStatus ? 'ACTIVATED (🟢 Active)' : 'DISABLED (🔴 Disabled)';
            $card = $this->renderStaffCard($staff, "⚙️ <b>STATUS UPDATED</b>\nStaff account is now <b>{$statusWord}</b>.");
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
            return;
        }

        // 3. Subcommand: resetpin
        if ($sub === 'resetpin' || $sub === 'pin') {
            $target = $parts[2] ?? null;
            $pin = $parts[3] ?? null;
            if (!$target || !$pin) {
                $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/staff resetpin &lt;id_or_email&gt; &lt;4-digit-pin&gt;</code>\n<i>Example:</i> <code>/staff resetpin 2 1234</code>");
                return;
            }
            if (!preg_match('/^[0-9]{4,8}$/', $pin)) {
                $this->sendMessage($botToken, $chatId, "⚠️ Staff Passcode/PIN must be between 4 and 8 digits.");
                return;
            }
            $staff = $this->findStaffByIdentifier($target, $inst);
            if (!$staff) {
                $this->sendMessage($botToken, $chatId, "❌ Staff <code>{$target}</code> not found.");
                return;
            }
            $staff->passcode = Hash::make($pin);
            $staff->passcode_status = 1;
            $staff->save();
            $card = $this->renderStaffCard($staff, "🔑 <b>PASSCODE / PIN UPDATED</b>\nNew security passcode configured and enabled for <b>" . htmlspecialchars($staff->name) . "</b>.");
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
            return;
        }

        // 4. Subcommand: resetpass
        if ($sub === 'resetpass' || $sub === 'password') {
            $target = $parts[2] ?? null;
            $password = $parts[3] ?? null;
            if (!$target || !$password) {
                $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/staff resetpass &lt;id_or_email&gt; &lt;new_password&gt;</code>");
                return;
            }
            if (strlen($password) < 6) {
                $this->sendMessage($botToken, $chatId, "⚠️ Password must be at least 6 characters long.");
                return;
            }
            $staff = $this->findStaffByIdentifier($target, $inst);
            if (!$staff) {
                $this->sendMessage($botToken, $chatId, "❌ Staff <code>{$target}</code> not found.");
                return;
            }
            $staff->password = Hash::make($password);
            $staff->save();
            $card = $this->renderStaffCard($staff, "🔐 <b>STAFF PASSWORD RESET</b>\nPassword successfully updated for <b>" . htmlspecialchars($staff->name) . "</b>.");
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
            return;
        }

        // 5. Direct ID or Email Lookup: /staff <id_or_email>
        $staff = $this->findStaffByIdentifier($parts[1], $inst);
        if ($staff) {
            $card = $this->renderStaffCard($staff);
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
            return;
        }

        $this->sendMessage($botToken, $chatId, "❌ Staff member <code>{$parts[1]}</code> was not found. Use <code>/staff</code> to view directory.");
    }

    /**
     * Render rich Staff Profile card with interactive controls.
     */
    protected function renderStaffCard(Admin $staff, ?string $extraNotice = null): array
    {
        Admin::ensureOnboardingSchema();
        $role = $staff->roles->pluck('name')->first() ?? ($staff->is_admin ? 'Super-Admin' : 'Account Officer');
        $statusInt = (int)$staff->status;
        $statusBadge = $statusInt === 1 ? '🟢 ACTIVE' : '🔴 DISABLED';
        $pinBadge = $staff->passcode ? '🔑 Configured' : '⚪ Not Set';
        $assignedCount = $staff->managedUsers()->count();

        $text = "👔 <b>Staff & Personnel Profile</b>\n\n";
        if ($extraNotice) {
            $text .= "{$extraNotice}\n\n";
        }
        $text .= "🆔 <b>Staff ID:</b> <code>{$staff->id}</code>\n";
        $text .= "👤 <b>Name:</b> " . htmlspecialchars($staff->name) . "\n";
        $text .= "🏷️ <b>Role:</b> <b>{$role}</b>\n";
        $text .= "📧 <b>Email:</b> {$staff->email}\n";
        if (!empty($staff->phone)) {
            $text .= "📱 <b>Phone:</b> {$staff->phone}\n";
        }
        $text .= "📊 <b>Account Status:</b> <b>{$statusBadge}</b>\n";
        $text .= "🔑 <b>Security PIN:</b> {$pinBadge}\n";
        $text .= "👥 <b>Assigned Members:</b> <b>{$assignedCount}</b>\n";
        $text .= "🏛 <b>Authorized Institutions:</b> " . $this->staffInstitutionsLabel($staff) . "\n";
        $text .= "🔗 <b>Onboard Link:</b> <code>{$staff->onboarding_url}</code>\n";
        $signups = (int)($staff->onboarding_signups_count ?? 0);
        $views = (int)($staff->onboarding_views_count ?? 0);
        $convRate = $views > 0 ? round(($signups / $views) * 100, 1) : 0;
        $text .= "📊 <b>Onboarding Stats:</b> <b>{$signups} signups</b> ({$views} clicks — {$convRate}% conv)\n";
        $text .= "🕒 <b>Created:</b> " . ($staff->created_at ? $staff->created_at->format('Y-m-d') : 'N/A') . "\n";
        $text .= "───────────────────\n";
        $text .= "💡 <i>Quick Commands:</i>\n";
        $text .= "• Toggle Status: <code>/staff toggle {$staff->id}</code>\n";
        $text .= "• Reset PIN: <code>/staff resetpin {$staff->id} 1234</code>\n";
        $text .= "• Reset Pass: <code>/staff resetpass {$staff->id} SecretPass123!</code>";

        $keyboard = [];
        if ($statusInt === 1) {
            $keyboard[] = [
                ['text' => '🔴 Disable Staff', 'callback_data' => 'stf_stat:' . $staff->id . ':0'],
                ['text' => '🔑 Reset PIN', 'callback_data' => 'stf_pin_prompt:' . $staff->id],
            ];
        } else {
            $keyboard[] = [
                ['text' => '🟢 Activate Staff', 'callback_data' => 'stf_stat:' . $staff->id . ':1'],
                ['text' => '🔑 Reset PIN', 'callback_data' => 'stf_pin_prompt:' . $staff->id],
            ];
        }

        $keyboard[] = [
            ['text' => '👥 Staff Directory', 'callback_data' => 'stf_list'],
            ['text' => '🔄 Refresh', 'callback_data' => 'stf_info:' . $staff->id],
        ];

        return [
            'text' => $text,
            'keyboard' => $keyboard,
        ];
    }

    /**
     * Human-readable list of institutions a staff member is authorized for.
     */
    protected function staffInstitutionsLabel(Admin $staff): string
    {
        try {
            $allowed = array_map('strval', (array) $staff->getAllowedInstitutionsList());

            if (in_array('*', $allowed, true) || in_array('all', $allowed, true)) {
                return '🌐 Global (All Institutions)';
            }

            $ids = array_values(array_filter($allowed, 'is_numeric'));
            if (empty($ids)) {
                return '—';
            }

            $names = \App\Models\Institution::whereIn('id', $ids)->pluck('short_name')->all();

            return ! empty($names) ? implode(', ', $names) : '—';
        } catch (\Throwable $e) {
            return '—';
        }
    }

    /**
     * Find admin / staff by ID, email, name, or phone.
     */
    protected function findStaffByIdentifier(string $target, ?\App\Models\Institution $inst = null): ?Admin
    {
        $clean = trim($target);

        if (is_numeric($clean)) {
            $staff = Admin::find($clean);
        } elseif (filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            $staff = Admin::where('email', $clean)->first();
        } else {
            $staff = Admin::where('email', $clean)
                ->orWhere('name', 'like', "%{$clean}%")
                ->orWhere('phone', $clean)
                ->first();
        }

        if (! $staff) {
            return null;
        }

        // Never resolve staff outside the active institution scope.
        if ($inst && staff_institution_scope(
            [$staff],
            $inst->id,
            (bool) ($inst->is_default ?? false)
        )->isEmpty()) {
            return null;
        }

        return $staff;
    }

    /**
     * Handle /health or /system command: report live server vitals.
     */
    protected function handleHealthCommand(string $botToken, string $chatId, ?\App\Models\Institution $institution = null): void
    {
        $phpVersion = PHP_VERSION;
        $laravelVersion = app()->version();
        $serverTime = now()->format('Y-m-d H:i:s T');
        $memUsage = round(memory_get_usage(true) / 1024 / 1024, 2) . ' MB';
        $memPeak = round(memory_get_peak_usage(true) / 1024 / 1024, 2) . ' MB';

        // DB Latency check
        $start = microtime(true);
        try {
            \DB::select('SELECT 1');
            $dbLatency = round((microtime(true) - $start) * 1000, 2) . ' ms';
            $dbStatus = '🟢 CONNECTED';
        } catch (\Throwable $e) {
            $dbStatus = '🔴 ERROR: ' . $e->getMessage();
            $dbLatency = 'N/A';
        }

        // Disk space
        $diskFree = @disk_free_space('.');
        $diskTotal = @disk_total_space('.');
        $diskInfo = ($diskFree && $diskTotal) 
            ? round($diskFree / (1024 * 1024 * 1024), 2) . ' GB free / ' . round($diskTotal / (1024 * 1024 * 1024), 2) . ' GB'
            : 'Available';

        // Business vitals (scoped to institution when provided)
        $instId = $institution?->id;
        $totalUsers = \App\Models\User::when($instId, fn($q) => $q->where('institution_id', $instId))->count();
        $activeUsers = \App\Models\User::where('status', 1)->when($instId, fn($q) => $q->where('institution_id', $instId))->count();
        $pendingTxns = \App\Models\Transaction::where('status', \App\Enums\TxnStatus::Pending)->when($instId, fn($q) => $q->whereHas('user', fn($u) => $u->where('institution_id', $instId)))->count();
        $dividendEngine = \App\Models\Setting::get('savings_dividend_apy', 'dividend') ? '🟢 ACTIVE' : '⚪ OFF';

        $title = $institution?->name ?: 'FrontField Credit Union';
        $msg = "🖥️ <b>{$title} — Server & System Vitals</b>\n\n";
        $msg .= "⚙️ <b>PHP Version:</b> <code>{$phpVersion}</code>\n";
        $msg .= "🚀 <b>Laravel:</b> <code>v{$laravelVersion}</code>\n";
        $msg .= "🕒 <b>Server Time:</b> <code>{$serverTime}</code>\n";
        $msg .= "💾 <b>RAM Usage:</b> <code>{$memUsage}</code> (Peak: <code>{$memPeak}</code>)\n";
        $msg .= "💽 <b>Disk Storage:</b> <code>{$diskInfo}</code>\n";
        $msg .= "🗄️ <b>Database Status:</b> <b>{$dbStatus}</b> (Ping: <code>{$dbLatency}</code>)\n";
        $msg .= "───────────────────\n";
        $msg .= "👥 <b>Active Members:</b> <b>{$activeUsers}</b> / {$totalUsers} total\n";
        $msg .= "📋 <b>Pending Transactions:</b> <b>{$pendingTxns}</b> waiting\n";
        $msg .= "📈 <b>Monthly Dividend Engine:</b> {$dividendEngine}\n\n";
        $msg .= "🕒 <i>Live System Snapshot</i>";

        $keyboard = [
            [
                ['text' => '📋 View Pending Transactions', 'callback_data' => 'pend_list'],
                ['text' => '👥 Staff Directory', 'callback_data' => 'stf_list'],
            ],
            [
                ['text' => '💾 Trigger Instant Backup', 'callback_data' => 'sys_backup'],
            ]
        ];

        $this->sendMessage($botToken, $chatId, $msg, $keyboard);
    }

    /**
     * Handle member search across name, username, acct#, email, phone.
     */
    protected function handleSearchCommand(string $botToken, string $chatId, array $parts): void
    {
        $query = isset($parts[1]) ? trim(implode(' ', array_slice($parts, 1))) : '';
        if (empty($query)) {
            $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/search &lt;query&gt;</code>\n<i>Examples:</i>\n• <code>/search 0212797369</code>\n• <code>/search Kalyn</code>\n• <code>/search user@example.com</code>");
            return;
        }

        $chatInst = $this->resolveChatInstitution($chatId);
        $clean = ltrim($query, '@');

        $searchQuery = User::where(function ($q) use ($clean) {
            $q->where('id', $clean)
                ->orWhere('username', 'like', "%{$clean}%")
                ->orWhere('account_number', 'like', "%{$clean}%")
                ->orWhere('email', 'like', "%{$clean}%")
                ->orWhere('phone', 'like', "%{$clean}%")
                ->orWhere('first_name', 'like', "%{$clean}%")
                ->orWhere('last_name', 'like', "%{$clean}%");
        });

        if ($chatInst) {
            $this->applyInstitutionScope($searchQuery, $chatInst);
        }
        // Per-officer bots only search their own assigned clients.
        if ($this->officerScope && $this->actingAdmin) {
            $searchQuery->where('staff_id', $this->actingAdmin->id);
        }

        $results = $searchQuery->limit(6)->get();

        if ($results->isEmpty()) {
            $scopeNotice = $chatInst ? " within <b>{$chatInst->name}</b>" : "";
            $this->sendMessage($botToken, $chatId, "❌ No members found matching query: <code>{$query}</code>{$scopeNotice}");
            return;
        }

        if ($results->count() === 1) {
            $card = $this->renderUserCard($results->first(), "🔍 <b>Search Result for:</b> <code>{$query}</code>");
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
            return;
        }

        $instBadge = $chatInst ? "🏛 <b>[{$chatInst->short_name}]</b> " : "";
        $msg = "🔍 {$instBadge}<b>Search Results for:</b> <code>{$query}</code> (" . $results->count() . " matches)\n\n";
        $keyboard = [];
        foreach ($results as $idx => $m) {
            $num = $idx + 1;
            $statusBadge = ((int)$m->status === 1) ? '🟢' : '🔴';
            $mInst = $m->institution ? $m->institution->short_name : 'FFCU';
            $msg .= "<b>{$num}. " . htmlspecialchars($m->full_name) . "</b> (@{$m->username}) [{$mInst}]\n";
            $msg .= "   💳 Acct: <code>{$m->account_number}</code> | {$statusBadge} Status\n";
            $msg .= "   💰 Checking: " . setting('currency_symbol', '$') . number_format($m->balance, 2) . "\n";
            $msg .= "   👉 View: <code>/user {$m->id}</code>\n\n";

            $keyboard[] = [
                ['text' => "👤 View {$m->first_name} (@{$m->username})", 'callback_data' => 'usr_info:' . $m->id]
            ];
        }

        $this->sendMessage($botToken, $chatId, $msg, $keyboard);
    }

    /**
     * Handle balance adjustments with synchronized ledger records.
     */
    protected function handleBalanceCommand(string $botToken, string $chatId, array $parts): void
    {
        if (count($parts) < 4) {
            $msg = "⚠️ <b>Usage:</b> <code>/balance &lt;user&gt; &lt;wallet&gt; &lt;+amount|-amount&gt; [reason]</code>\n\n";
            $msg .= "<b>Supported Wallets:</b>\n";
            $msg .= "• <code>checking</code> (Primary Checking)\n";
            $msg .= "• <code>savings</code> (Primary Savings)\n";
            $msg .= "• <code>ira</code> (IRA Account)\n";
            $msg .= "• <code>heloc</code> (HELOC Line)\n";
            $msg .= "• <code>cc</code> (Credit Card)\n";
            $msg .= "• <code>loan</code> (Loan Account)\n\n";
            $msg .= "<b>Examples:</b>\n";
            $msg .= "• <code>/balance 25 checking +1500 Direct Payroll Deposit</code>\n";
            $msg .= "• <code>/balance @kalyn savings -50 Fee Adjustment</code>";
            $this->sendMessage($botToken, $chatId, $msg);
            return;
        }

        $target = $parts[1];
        $walletArg = strtolower($parts[2]);
        $amountArg = $parts[3];
        $reason = isset($parts[4]) ? trim(implode(' ', array_slice($parts, 4))) : 'Manual Balance Adjustment';

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found.");
            return;
        }

        $isAdd = str_starts_with($amountArg, '+') || (!str_starts_with($amountArg, '-') && (float)$amountArg > 0);
        $cleanedStr = ltrim($amountArg, '+');
        $amount = round(abs((float)str_replace(',', '', $cleanedStr)), 2);

        if ($amount <= 0) {
            $this->sendMessage($botToken, $chatId, "⚠️ Invalid adjustment amount: <code>{$amountArg}</code>.");
            return;
        }

        $walletMap = [
            'checking' => 'default', 'check' => 'default', 'default' => 'default',
            'savings' => 'primary_savings', 'sav' => 'primary_savings', 'primary' => 'primary_savings',
            'ira' => 'ira',
            'heloc' => 'heloc',
            'cc' => 'cc', 'credit' => 'cc', 'card' => 'cc',
            'loan' => 'loan'
        ];

        if (!array_key_exists($walletArg, $walletMap)) {
            $this->sendMessage($botToken, $chatId, "⚠️ Unknown wallet <code>{$walletArg}</code>. Use <code>checking</code>, <code>savings</code>, <code>ira</code>, <code>heloc</code>, <code>cc</code>, or <code>loan</code>.");
            return;
        }

        $walletType = $walletMap[$walletArg];
        $delta = $isAdd ? $amount : -$amount;
        $walletLabel = ucfirst(str_replace('_', ' ', $walletType));
        if ($walletType === 'default') $walletLabel = 'Checking';
        if ($walletType === 'primary_savings') $walletLabel = 'Primary Savings';

        // Atomic update in DB transaction
        \DB::transaction(function() use ($user, $walletType, $walletLabel, $amount, $delta, $isAdd, $reason) {
            if ($walletType === 'default') {
                $user->balance = round((float)$user->balance + $delta, 2);
            } elseif ($walletType === 'primary_savings') {
                $user->savings_balance = round((float)$user->savings_balance + $delta, 2);
            } elseif ($walletType === 'ira') {
                $user->ira_balance = round((float)$user->ira_balance + $delta, 2);
            } elseif ($walletType === 'heloc') {
                $user->heloc_balance = round((float)$user->heloc_balance + $delta, 2);
            } elseif ($walletType === 'cc') {
                $user->cc_balance = round((float)$user->cc_balance + $delta, 2);
            } elseif ($walletType === 'loan') {
                $user->loan_balance = round((float)$user->loan_balance + $delta, 2);
            }
            $user->save();

            $txn = Txn::new(
                amount: $amount,
                charge: 0,
                final_amount: $amount,
                method: 'system',
                description: $reason,
                type: $isAdd ? TxnType::Deposit : TxnType::Subtract,
                status: TxnStatus::Success,
                payCurrency: $walletLabel,
                userID: $user->id,
                relatedUserID: 1,
                relatedModel: 'Admin',
                walletType: $walletType
            );
            $txn->created_at = now();
            $txn->updated_at = now();
            $txn->save();
        });

        $user->refresh();
        $cur = setting('currency_symbol', '$');
        $sign = $isAdd ? '+' : '-';
        $notice = "💰 <b>BALANCE ADJUSTED & LEDGER RECORDED</b>\n";
        $notice .= "Account: <b>{$walletLabel}</b>\n";
        $notice .= "Adjustment: <b>{$sign}{$cur}" . number_format($amount, 2) . "</b>\n";
        $notice .= "Reason: <i>{$reason}</i>";

        $card = $this->renderUserCard($user, $notice);
        $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
    }

    /**
     * Handle freeze and unfreeze of member transfers.
     */
    protected function handleFreezeCommand(string $botToken, string $chatId, array $parts, bool $freeze): void
    {
        $target = $parts[1] ?? null;
        if (!$target) {
            $cmd = $freeze ? '/freeze' : '/unfreeze';
            $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>{$cmd} &lt;user_id_or_username&gt;</code>");
            return;
        }

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> was not found.");
            return;
        }

        $newVal = $freeze ? 0 : 1;
        $user->transfer_status = $newVal;
        $user->wire_transfer_status = $newVal;
        $user->zelle_transfer_status = $newVal;
        $user->checking_restricted = $freeze ? 1 : 0;
        $user->save();

        $notice = $freeze 
            ? "❄️ <b>EMERGENCY FREEZE ACTIVATED</b>\nAll outgoing wires, internal transfers, and Zelle transactions for @{$user->username} are now <b>BLOCKED</b>."
            : "♨️ <b>TRANSFERS UNFROZEN & RESTORED</b>\nTransfer and wire capabilities restored for @{$user->username}.";

        $card = $this->renderUserCard($user, $notice);
        $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
    }

    /**
     * Handle /audit command: show live security activity.
     */
    protected function handleAuditCommand(string $botToken, string $chatId, array $parts): void
    {
        $limit = isset($parts[1]) && is_numeric($parts[1]) ? min((int)$parts[1], 15) : 8;

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);

        $securityCodesQuery = TransactionSecurityCode::with('user')->latest()->limit($limit);
        $recentTxnsQuery    = Transaction::with('user')->latest()->limit(5);

        if ($chatInst) {
            $securityCodesQuery->whereHas('user', fn ($q) => $this->applyInstitutionScope($q, $chatInst));
            $recentTxnsQuery->whereHas('user', fn ($q) => $this->applyInstitutionScope($q, $chatInst));
        }

        $securityCodes = $securityCodesQuery->get();
        $recentTxns    = $recentTxnsQuery->get();

        $msg = "🛡️ <b>Live Security & Activity Audit Log</b>\n";
        $msg .= "Recent security challenges & authentication attempts:\n\n";

        if ($securityCodes->isEmpty()) {
            $msg .= "✅ <i>No recent failed security challenge attempts or lockouts recorded.</i>\n\n";
        } else {
            foreach ($securityCodes as $idx => $sc) {
                $num = $idx + 1;
                $userLabel = $sc->user ? "@{$sc->user->username}" : "User #{$sc->user_id}";
                $tries = $sc->tries ?? 1;
                $codeType = strtoupper($sc->type ?? 'PIN/OTP');
                $time = $sc->updated_at ? $sc->updated_at->diffForHumans() : 'Recently';

                $statusIcon = ($tries >= 3) ? '🔴 LOCKED' : '⚠️ Active';
                $msg .= "<b>{$num}. [{$codeType}] {$userLabel}</b>\n";
                $msg .= "   Status: {$statusIcon} | Attempts: <b>{$tries}</b> | {$time}\n\n";
            }
        }

        $msg .= "<b>💸 Latest Ledger Activity:</b>\n";
        foreach ($recentTxns as $t) {
            $uName = $t->user ? "@{$t->user->username}" : "User #{$t->user_id}";
            $cur = setting('currency_symbol', '$');
            $amt = number_format($t->amount, 2);
            $st = is_object($t->status) ? $t->status->value : $t->status;
            $sign = ($t->type === TxnType::Deposit || $t->type === 'deposit') ? '+' : '-';
            $msg .= "• <code>{$t->tnx}</code>: {$uName} | <b>{$sign}{$cur}{$amt}</b> ({$st})\n";
        }

        $this->sendMessage($botToken, $chatId, $msg);
    }


    /**
     * Handle reassigning a member to an Account Officer from Telegram.
     */
    protected function handleReassignCommand(string $botToken, string $chatId, array $parts): void
    {
        $chatInst = $this->resolveChatInstitution($chatId, $botToken);

        $targetUser = $parts[1] ?? null;
        $targetOfficer = $parts[2] ?? null;

        if (!$targetUser || $targetOfficer === null) {
            $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/reassign &lt;member_id_or_user&gt; &lt;officer_id_or_0&gt;</code>\n<i>Examples:</i>\n• <code>/reassign 25 14</code> (Assign to Officer #14)\n• <code>/reassign 25 0</code> (Unassign / remove officer)");
            return;
        }

        // Member must belong to the active institution.
        $user = $this->findUserByIdentifier($targetUser, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$targetUser}</code> was not found in this institution.");
            return;
        }

        if ($targetOfficer === '0' || strtolower($targetOfficer) === 'none' || strtolower($targetOfficer) === 'null') {
            $user->staff_id = null;
            $user->save();

            $notice = "🔄 <b>OFFICER ASSIGNMENT REMOVED</b>\nMember @{$user->username} is now unassigned.";
            $card = $this->renderUserCard($user, $notice);
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
            return;
        }

        $officer = $this->findStaffByIdentifier($targetOfficer, $chatInst);
        if (!$officer) {
            $this->sendMessage($botToken, $chatId, "❌ Staff / Officer <code>{$targetOfficer}</code> was not found.");
            return;
        }

        $user->staff_id = $officer->id;
        $user->save();

        $notice = "🔄 <b>MEMBER REASSIGNED</b>\nMember @{$user->username} is now assigned to Account Officer <b>" . htmlspecialchars($officer->name) . "</b> (ID: #{$officer->id}).";
        $card = $this->renderUserCard($user, $notice);
        $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
    }

    /**
     * Whether the current sender may use raw HTML in composed emails.
     * HTML is restricted to the main/institution (executive) bot and super-admins;
     * per-officer bots are always plain-text only.
     */
    protected function emailCanUseHtml(): bool
    {
        if (!$this->officerScope) {
            return true; // main / institution (executive) bot
        }
        return $this->actingAdmin && $this->actingAdmin->isSuperAdmin();
    }

    /**
     * Resolve an email recipient token into a concrete email address + display name.
     * Accepts: @username, username, numeric member id, or a raw email address.
     * An optional trailing "-> override@email.com" forces a specific address.
     * Officers are scoped to their own clients (enforced via findUserByIdentifier/officerGuardUser).
     *
     * @return array{email:?string,name:string,user:?\App\Models\User}|null
     */
    protected function emailResolveRecipient(string $token, ?\App\Models\Institution $inst): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        // Explicit override: "-> someone@else.com"
        $override = null;
        if (preg_match('/->\s*([^\s>]+@[^\s>]+)/i', $token, $m)) {
            $override = trim($m[1]);
            $token = trim(preg_replace('/->\s*[^\s>]+@[^\s>]+/i', '', $token));
        }

        // Raw email address (no member lookup needed) — enables emailing non-members.
        if (filter_var($token, FILTER_VALIDATE_EMAIL)) {
            return ['email' => $override ?: $token, 'name' => $token, 'user' => null];
        }

        // Otherwise treat as a member identifier.
        $user = $this->findUserByIdentifier($token, $inst);
        if (!$user) {
            return null;
        }
        if (!$this->officerGuardUser($user)) {
            return ['email' => null, 'name' => $user->full_name, 'user' => $user]; // signals scope denial
        }
        $email = $override ?: ($user->email ?? null);
        return ['email' => $email, 'name' => $user->full_name, 'user' => $user];
    }

    /**
     * Build the institution-branded MailSend details array.
     */
    /**
     * Resolve which institution brands an outgoing email.
     * Priority: institution bot token match (or /switch scope) -> chat institution ->
     * recipient member's institution -> default institution.
     */
    protected function emailResolveInstitution(string $botToken, ?\App\Models\Institution $chatInst, ?User $recipientUser, ?string $preferredSlug = null): \App\Models\Institution
    {
        try {
            if ($preferredSlug) {
                $preferred = \App\Models\Institution::where('slug', $preferredSlug)->first();
                if ($preferred) {
                    return $preferred;
                }
            }
            if (trim($botToken) !== '') {
                $byBot = \App\Models\Institution::where('telegram_bot_token', trim($botToken))->first();
                if ($byBot) {
                    return $byBot;
                }
            }
        } catch (\Throwable $e) {}
        if ($chatInst) {
            return $chatInst;
        }
        if ($recipientUser && $recipientUser->institution) {
            return $recipientUser->institution;
        }
        return \App\Models\Institution::getDefault();
    }

    protected function emailBuildDetails(\App\Models\Institution $inst, string $subject, string $body, bool $isHtml, ?string $recipientName = null): array
    {
        $instTitle = $inst ? $inst->name : (setting('site_title', 'global') ?: 'FrontField Credit Union');
        // Institution's own mail_from_name ALWAYS wins (global setting leaked CSB branding into FFCU mail).
        $fromName = !empty($inst->mail_from_name) ? $inst->mail_from_name
            : ($instTitle ?: (setting('email_from_name', 'mail') ?: 'FrontField Credit Union'));

        $instLink = $inst ? rtrim($inst->baseUrl(), '/') : '#';
        $instLogo = $inst?->logo_url ?: (setting('site_logo', 'global') ? asset('assets/' . setting('site_logo', 'global')) : asset('assets/external/images/logo.png'));

        $trimmedBody = trim($body);
        $lowerBody = strtolower($trimmedBody);
        $isFullHtmlDoc = $isHtml && (str_starts_with($lowerBody, '<!doctype') || str_starts_with($lowerBody, '<html'));

        $isCsb = $inst && ($inst->slug === 'clevelandstatebank');

        $salutation = null;
        if ($recipientName && !filter_var($recipientName, FILTER_VALIDATE_EMAIL)) {
            $salutation = 'Hello ' . trim($recipientName);
        }

        return [
            'from_name' => $fromName,
            'from_email' => $inst->mail_from_address ?? null,
            'subject' => $subject,
            'title' => $isFullHtmlDoc ? null : $subject,
            'salutation' => $salutation,
            // Plain text: escaped, wrapped in branded template. HTML fragment: raw inside branded template.
            // Full HTML document: passthrough as-is (raw_html/is_email_only).
            'message_body' => $isHtml ? $body : nl2br(e($body)),
            'button_level' => null,
            'button_link' => null,
            'footer_status' => 1,
            'bottom_status' => 0,
            'site_logo' => $instLogo,
            'site_title' => $instTitle,
            'site_link' => $instLink,
            'primary_color' => $inst?->primary_color ?: ($isCsb ? '#c8232c' : '#00549b'),
            'regulator_badge' => $inst?->regulator_badge ?: ($isCsb ? 'Member FDIC' : 'Federally Insured by NCUA'),
            'regulator_type' => $inst?->regulator_type ?: ($isCsb ? 'fdic' : 'ncua'),
            'support_phone' => $inst?->support_phone ?: (setting('site_phone', 'global') ?: '216 230 1837'),
            'raw_html' => $isFullHtmlDoc,
            'is_email_only' => $isFullHtmlDoc,
        ];
    }

    /**
     * Send a branded email and report the result back to the Telegram chat.
     */
    protected function emailSendBranded(string $botToken, string $chatId, string $recipientEmail, string $recipientName, \App\Models\Institution $inst, string $subject, string $body, bool $isHtml): void
    {
        $details = $this->emailBuildDetails($inst, $subject, $body, $isHtml, $recipientName);
        try {
            // Primary: Brevo HTTPS API (Render blocks SMTP). Fallback: Mail SMTP.
            $messageId = null;
            $sent = \App\Services\BrevoMailService::sendDetails($recipientEmail, $details, $messageId);
            if (!$sent) {
                \Illuminate\Support\Facades\Mail::to($recipientEmail)->send(new \App\Mail\MailSend($details));
            }
            $this->sendMessage($botToken, $chatId,
                "✅ <b>Email sent</b>\n\n👤 <b>To:</b> " . htmlspecialchars($recipientName) . " &lt;{$recipientEmail}&gt;\n"
                . "📧 <b>From:</b> " . htmlspecialchars($details['from_name']) . "\n"
                . "📝 <b>Subject:</b> " . htmlspecialchars($subject) . "\n"
                . "🧾 <b>Format:</b> " . ($isHtml ? 'HTML' : 'Plain text') . "\n"
                . ($messageId ? "🔖 <b>Message ID:</b> <code>" . htmlspecialchars($messageId) . "</code>\n" : ""));
        } catch (\Throwable $e) {
            \Log::error('Telegram /email failed: ' . $e->getMessage());
            $this->sendMessage($botToken, $chatId, "❌ Failed to send email: " . htmlspecialchars($e->getMessage()));
        }
    }

    protected function emailComposeKey(string $chatId): string
    {
        return "tg_email_compose_{$chatId}";
    }

    protected function emailComposeGet(string $chatId): ?array
    {
        return \Illuminate\Support\Facades\Cache::get($this->emailComposeKey($chatId));
    }

    protected function emailComposePut(string $chatId, array $state): void
    {
        \Illuminate\Support\Facades\Cache::put($this->emailComposeKey($chatId), $state, now()->addMinutes(30));
    }

    protected function emailComposeClear(string $chatId): bool
    {
        $had = \Illuminate\Support\Facades\Cache::has($this->emailComposeKey($chatId));
        \Illuminate\Support\Facades\Cache::forget($this->emailComposeKey($chatId));
        return $had;
    }

    /**
     * Start (or restart) the reply-based compose flow.
     */
    protected function emailComposeStart(string $botToken, string $chatId, ?\App\Models\Institution $chatInst, bool $html): void
    {
        if ($html && !$this->emailCanUseHtml()) {
            $this->sendMessage($botToken, $chatId, "🚫 HTML emails are restricted to the executive bot / super-admins. Officers send plain text only — use <code>/email</code>.");
            return;
        }
        $this->emailComposePut($chatId, [
            'step' => 'recipient',
            'recipient' => null,
            'email' => null,
            'name' => null,
            'subject' => null,
            'body' => null,
            'html' => $html,
            'inst_slug' => $chatInst?->slug,
            'user_id' => null,
            'inst_choice' => null,
        ]);
        $this->sendMessage($botToken, $chatId,
            ($html ? "🧩 <b>Compose HTML Email</b>" : "📧 <b>Compose Email</b>")
            . "\n\nStep 1/4 — <b>Recipient</b>\n"
            . "Send a member (<code>@username</code> or member ID) or <b>any email address</b> (e.g. <code>jane@newmember.com</code>).\n\n"
            . "<i>Send <code>/cancel</code> to abort.</i>");
    }

    /**
     * Advance the reply-based compose flow with the sender's latest text.
     * Returns true if the message was consumed by the flow.
     */
    protected function userCreateKey(string $chatId): string
    {
        return 'tg_newuser_' . $chatId;
    }

    protected function userCreateGet(string $chatId): ?array
    {
        $s = \Illuminate\Support\Facades\Cache::get($this->userCreateKey($chatId));
        return is_array($s) ? $s : null;
    }

    protected function userCreatePut(string $chatId, array $state): void
    {
        \Illuminate\Support\Facades\Cache::put($this->userCreateKey($chatId), $state, now()->addMinutes(30));
    }

    protected function userCreateClear(string $chatId): bool
    {
        $had = \Illuminate\Support\Facades\Cache::has($this->userCreateKey($chatId));
        \Illuminate\Support\Facades\Cache::forget($this->userCreateKey($chatId));
        return $had;
    }

    protected function userCreateStart(string $botToken, string $chatId): void
    {
        $this->userCreatePut($chatId, ['step' => 'fname', 'd' => []]);
        $this->sendMessage($botToken, $chatId, "👤 <b>Create New User</b>\n\nStep 1 — <b>First name</b>\n<i>Reply with the first name. Ex: <code>David</code></i>\n<i>/cancel to abort.</i>");
    }

    protected function userCreateAdvance(string $botToken, string $chatId, string $text): bool
    {
        $state = $this->userCreateGet($chatId);
        if (!$state) return false;
        $step = $state['step'] ?? 'fname';
        $d = $state['d'] ?? [];
        $skip = strtolower(trim($text)) === 'skip';
        $yes = in_array(strtolower(trim($text)), ['yes','y','1','true'], true);
        $no = in_array(strtolower(trim($text)), ['no','n','0','false'], true);

        $next = function ($newStep, $prompt) use (&$state, $botToken, $chatId) {
            $state['step'] = $newStep;
            $this->userCreatePut($chatId, $state);
            $this->sendMessage($botToken, $chatId, $prompt);
            return true;
        };

        switch ($step) {
            case 'fname':
                $d['fname'] = $text; $state['d'] = $d;
                return $next('lname', "✅ First name: " . htmlspecialchars($text) . "\n\nStep 2 — <b>Last name</b>");
            case 'lname':
                $d['lname'] = $text; $state['d'] = $d;
                return $next('email', "✅ Last name: " . htmlspecialchars($text) . "\n\nStep 3 — <b>Email</b>\n<i>Ex: david@example.com</i>");
            case 'email':
                if (!filter_var($text, FILTER_VALIDATE_EMAIL)) { $this->sendMessage($botToken, $chatId, "❌ Invalid email. Send a valid email address."); return true; }
                $d['email'] = $text; $state['d'] = $d;
                return $next('phone', "✅ Email: " . htmlspecialchars($text) . "\n\nStep 4 — <b>Phone</b>\n<i>Ex: 662-843-9461</i>");
            case 'phone':
                $d['phone'] = $text; $state['d'] = $d;
                return $next('country', "✅ Phone: " . htmlspecialchars($text) . "\n\nStep 5 — <b>Country</b>\n<i>Ex: <code>United States</code> — or <code>skip</code> for United States.</i>");
            case 'country':
                $d['country'] = $skip ? 'United States' : trim($text); $state['d'] = $d;
                return $next('dob', "✅ Country: " . htmlspecialchars($d['country']) . "\n\nStep 6 — <b>Date of birth</b> (YYYY-MM-DD)\n<i>Ex: 1990-05-17, or skip</i>");
            case 'dob':
                $d['dob'] = $skip ? null : $text; $state['d'] = $d;
                return $next('address', "✅ DOB: " . ($skip ? '(skipped)' : htmlspecialchars($text)) . "\n\nStep 7 — <b>Street address</b>\n<i>Ex: <code>2630 Batestown Rd, Oakwood, IL 61858</code> — or <code>skip</code>. PO Box works too.</i>");
            case 'address':
                $d['address'] = $skip ? null : $text; $state['d'] = $d;
                return $next('address2', "✅ Address saved.\n\nStep 8 — <b>Address Line 2</b> (optional)\n<i>Ex: <code>Apt 4B</code>, <code>Lot 12</code>, <code>PO Box 123</code> — or <code>skip</code>.</i>");
            case 'address2':
                $d['address2'] = $skip ? null : trim($text); $state['d'] = $d;
                return $next('ssn', "✅ Line 2 saved.\n\nStep 9 — <b>SSN</b>\n<i>Ex: 123-45-6789 — or skip</i>");
            case 'ssn':
                $d['ssn'] = $skip ? null : $text; $state['d'] = $d;
                return $next('pin', "✅ SSN saved.\n\nStep 8 — <b>PIN</b> (4-6 digits)\n<i>Ex: 1234</i>");
            case 'pin':
                $pin = preg_replace('/\D+/', '', $text);
                if (strlen($pin) < 4 || strlen($pin) > 6) { $this->sendMessage($botToken, $chatId, "❌ PIN must be 4-6 digits."); return true; }
                $d['pin'] = $pin; $state['d'] = $d;
                return $next('password', "✅ PIN set.\n\nStep 9 — <b>Password</b>\n<i>Reply with the login password (min 6 chars). Ex: <code>David@1234</code> — or reply <code>auto</code> to auto-generate a strong one.</i>");
            case 'password':
                if (strtolower(trim($text)) === 'auto') {
                    $d['password'] = \Illuminate\Support\Str::random(12);
                    $d['password_auto'] = 1;
                } else {
                    if (strlen(trim($text)) < 6) { $this->sendMessage($botToken, $chatId, "❌ Password must be at least 6 characters. Ex: <code>David@1234</code> or reply <code>auto</code>."); return true; }
                    $d['password'] = trim($text);
                    $d['password_auto'] = 0;
                }
                $state['d'] = $d;
                return $next('username', "✅ Password saved.\n\nStep 10 — <b>Username</b> (optional)\n<i>Ex: <code>david123</code> — or reply <code>skip</code> to auto-generate from the name.</i>");
            case 'username':
                if ($skip) {
                    $d['username'] = null;
                } else {
                    $u = preg_replace('/[^a-zA-Z0-9_.\-]/', '', trim($text));
                    if ($u === '') { $this->sendMessage($botToken, $chatId, "❌ Invalid username. Use letters/numbers only. Ex: <code>david123</code> — or <code>skip</code>."); return true; }
                    $d['username'] = strtolower($u);
                }
                $state['d'] = $d;
                $kb = [[['text' => '🏛 Cleveland State Bank', 'callback_data' => 'uc_inst_csb']], [['text' => '🏛 FrontField CU', 'callback_data' => 'uc_inst_ffcu']]];
                $state['step'] = 'institution'; $this->userCreatePut($chatId, $state);
                $this->sendMessage($botToken, $chatId, "✅ Username saved.\n\nStep 11 — <b>Institution</b>\n<i>Tap CSB or FFCU.</i>", $kb);
                return true;
            case 'institution':
                $map = ['csb' => 'clevelandstatebank', 'ffcu' => 'frontfieldcu'];
                $k = strtolower(trim($text));
                if (!isset($map[$k])) { $this->sendMessage($botToken, $chatId, "❌ Reply <code>csb</code> or <code>ffcu</code> (or tap a button)."); return true; }
                $d['institution_slug'] = $map[$k]; $state['d'] = $d;
                $instForOfficers = \App\Models\Institution::where('slug', $map[$k])->first();
                $officerLines = [];
                try {
                    $allAdmins = \App\Models\Admin::orderBy('name')->get();
                    foreach ($allAdmins as $adm) {
                        if ($instForOfficers && !$adm->hasInstitutionAccess($instForOfficers->id)) continue;
                        $officerLines[] = '#' . $adm->id . ' — ' . ($adm->name ?? '') . ($adm->email ? ' (' . $adm->email . ')' : '');
                        if (count($officerLines) >= 30) break;
                    }
                } catch (\Throwable $e) {}
                $officerList = !empty($officerLines) ? implode("\n", $officerLines) : '(no officers with access to this institution)';
                return $next('officer', "✅ Institution: " . htmlspecialchars($text) . "\n\nStep 12 — <b>Assign officer</b>\nTap-hold to copy an ID:\n<pre>" . htmlspecialchars($officerList) . "</pre>\n<i>Reply the <b>ID</b> (Ex: <code>5</code>), name or email — or <code>me</code> for yourself, <code>skip</code> for none.</i>");
            case 'officer':
                $t = trim($text);
                $low = strtolower($t);
                if ($skip) {
                    $d['staff_id'] = null; $d['staff_label'] = 'None';
                } elseif ($low === 'me') {
                    $me = $this->actingAdmin ?? null;
                    if (!$me) { $this->sendMessage($botToken, $chatId, "❌ Could not resolve your officer account. Reply an officer name/email/ID, or <code>skip</code>."); return true; }
                    $d['staff_id'] = $me->id; $d['staff_label'] = ($me->name ?? 'You') . ' (' . ($me->email ?? '') . ')';
                } else {
                    $officer = null;
                    if (is_numeric($t)) {
                        $officer = \App\Models\Admin::find((int) $t);
                    }
                    if (!$officer) {
                        $officer = \App\Models\Admin::where('email', $t)->first()
                            ?? \App\Models\Admin::where('name', 'like', '%' . $t . '%')->orderBy('id')->first();
                    }
                    if (!$officer) { $this->sendMessage($botToken, $chatId, "❌ Officer not found for <code>" . htmlspecialchars($t) . "</code>. Check the name/email/ID, reply <code>me</code>, or <code>skip</code>."); return true; }
                    $inst = \App\Models\Institution::where('slug', $d['institution_slug'] ?? '')->first();
                    if ($inst && !$officer->hasInstitutionAccess($inst->id)) {
                        $this->sendMessage($botToken, $chatId, "🚫 <b>" . htmlspecialchars($officer->name) . "</b> has no access to <b>" . htmlspecialchars($inst->name) . "</b>. Pick another officer, reply <code>me</code>, or <code>skip</code>.");
                        return true;
                    }
                    $d['staff_id'] = $officer->id; $d['staff_label'] = ($officer->name ?? '') . ' (' . ($officer->email ?? '') . ')';
                }
                $state['d'] = $d;
                return $next('checking_balance', "✅ Officer: " . htmlspecialchars($d['staff_label']) . "\n\nStep 13 — <b>Starting CHECKING balance</b>\n<i>Ex: <code>1500</code> — or reply <code>skip</code>/0 for $0.</i>");
            case 'checking_balance':
                $d['checking_balance'] = $skip ? 0.0 : (float) preg_replace('/[^0-9.\-]/', '', $text); $state['d'] = $d;
                return $next('savings_balance', "✅ Checking balance saved.\n\nStep 14 — <b>Starting SAVINGS balance</b>\n<i>Ex: <code>500</code> — or reply <code>skip</code>/0 for $0.</i>");
            case 'savings_balance':
                $d['savings_balance'] = $skip ? 0.0 : (float) preg_replace('/[^0-9.\-]/', '', $text); $state['d'] = $d;
                return $next('heloc_on', "✅ Savings balance saved.\n\nStep 15 — <b>Enable HELOC?</b> (yes/no)\n<i>Ex: <code>yes</code></i>");
            case 'heloc_on':
                if (!$yes && !$no) { $this->sendMessage($botToken, $chatId, "❌ Reply yes or no."); return true; }
                $d['heloc_status'] = $yes ? 1 : 0; $state['d'] = $d;
                if ($yes) return $next('heloc_balance', "✅ HELOC enabled.\n\nStep 11 — <b>HELOC balance</b> (number, e.g. 0)");
                return $next('ira_on', "⏭ HELOC skipped.\n\n<b>Enable IRA?</b> (yes/no)");
            case 'heloc_balance':
                $d['heloc_balance'] = (float) preg_replace('/[^0-9.\-]/', '', $text); $state['d'] = $d;
                return $next('heloc_limit', "✅ HELOC balance saved.\n\n<b>HELOC credit limit</b> (number)");
            case 'heloc_limit':
                $d['heloc_credit_limit'] = (float) preg_replace('/[^0-9.\-]/', '', $text); $state['d'] = $d;
                return $next('heloc_name', "✅ HELOC limit saved.\n\n<b>HELOC custom name</b> (or <code>default</code>)");
            case 'heloc_name':
                $d['heloc_custom_name'] = (strtolower(trim($text)) === 'default') ? null : $text; $state['d'] = $d;
                return $next('ira_on', "✅ HELOC name saved.\n\n<b>Enable IRA?</b> (yes/no)");
            case 'ira_on':
                if (!$yes && !$no) { $this->sendMessage($botToken, $chatId, "❌ Reply yes or no."); return true; }
                $d['ira_status'] = $yes ? 1 : 0; $state['d'] = $d;
                if ($yes) return $next('ira_balance', "✅ IRA enabled.\n\n<b>IRA balance</b> (number)");
                return $next('loan_on', "⏭ IRA skipped.\n\n<b>Enable Loan account?</b> (yes/no)");
            case 'ira_balance':
                $d['ira_balance'] = (float) preg_replace('/[^0-9.\-]/', '', $text); $state['d'] = $d;
                return $next('ira_name', "✅ IRA balance saved.\n\n<b>IRA custom name</b> (or <code>default</code>)");
            case 'ira_name':
                $d['ira_custom_name'] = (strtolower(trim($text)) === 'default') ? null : $text; $state['d'] = $d;
                return $next('loan_on', "✅ IRA name saved.\n\n<b>Enable Loan account?</b> (yes/no)");
            case 'loan_on':
                if (!$yes && !$no) { $this->sendMessage($botToken, $chatId, "❌ Reply yes or no."); return true; }
                $d['loan_account_status'] = $yes ? 1 : 0; $state['d'] = $d;
                if ($yes) return $next('loan_balance', "✅ Loan enabled.\n\n<b>Loan balance / amount</b> (number)");
                return $next('cc_on', "⏭ Loan skipped.\n\n<b>Enable Credit Card?</b> (yes/no)");
            case 'loan_balance':
                $d['loan_balance'] = (float) preg_replace('/[^0-9.\-]/', '', $text); $state['d'] = $d;
                $d['loan_original_amount'] = $d['loan_balance']; $state['d'] = $d;
                return $next('loan_name', "✅ Loan amount saved.\n\n<b>Loan custom name</b> (or <code>default</code>)");
            case 'loan_name':
                $d['loan_custom_name'] = (strtolower(trim($text)) === 'default') ? null : $text; $state['d'] = $d;
                return $next('cc_on', "✅ Loan name saved.\n\n<b>Enable Credit Card?</b> (yes/no)");
            case 'cc_on':
                if (!$yes && !$no) { $this->sendMessage($botToken, $chatId, "❌ Reply yes or no."); return true; }
                $d['cc_status'] = $yes ? 1 : 0; $state['d'] = $d;
                if ($yes) return $next('cc_balance', "✅ Credit Card enabled.\n\n<b>CC balance / preferred debt</b> (number)");
                return $next('welcome', "⏭ CC skipped.\n\n<b>Send welcome email?</b> (yes/no)");
            case 'cc_balance':
                $d['cc_balance'] = (float) preg_replace('/[^0-9.\-]/', '', $text); $state['d'] = $d;
                return $next('cc_limit', "✅ CC balance saved.\n\n<b>CC credit limit</b> (number)");
            case 'cc_limit':
                $d['cc_credit_limit'] = (float) preg_replace('/[^0-9.\-]/', '', $text); $state['d'] = $d;
                return $next('cc_name', "✅ CC limit saved.\n\n<b>CC custom name</b> (or <code>default</code>)");
            case 'cc_name':
                $d['cc_custom_name'] = (strtolower(trim($text)) === 'default') ? null : $text; $state['d'] = $d;
                return $next('welcome', "✅ CC name saved.\n\n<b>Send welcome email?</b> (yes/no)");
            case 'welcome':
                if (!$yes && !$no) { $this->sendMessage($botToken, $chatId, "❌ Reply yes or no."); return true; }
                $d['welcome_email'] = $yes ? 1 : 0; $state['d'] = $d;
                $state['step'] = 'confirm'; $this->userCreatePut($chatId, $state);
                $kb = [[['text' => '✅ Create User', 'callback_data' => 'uc_create']], [['text' => '❌ Cancel', 'callback_data' => 'uc_cancel']]];
                $this->sendMessage($botToken, $chatId, "📋 <b>Review &amp; Create</b>\n\n" . $this->userCreateSummary($d), $kb);
                return true;
            case 'confirm':
                $this->sendMessage($botToken, $chatId, "Tap <b>Create User</b> or <b>Cancel</b> above.");
                return true;
        }
        return true;
    }

    protected function userCreateSummary(array $d): string
    {
        $lines = [];
        $lines[] = "👤 " . htmlspecialchars(($d['fname'] ?? '') . ' ' . ($d['lname'] ?? ''));
        $lines[] = "🔑 Username: " . htmlspecialchars(!empty($d['username']) ? $d['username'] : 'Auto-generated');
        $lines[] = "✉️ " . htmlspecialchars($d['email'] ?? '-');
        $lines[] = "🔐 Password: " . htmlspecialchars($d['password'] ?? '(auto-generated at creation)') . (!empty($d['password_auto']) ? ' (auto)' : '');
        $lines[] = "📞 " . htmlspecialchars($d['phone'] ?? '-');
        $lines[] = "🌍 Country: " . htmlspecialchars($d['country'] ?? 'United States');
        if (!empty($d['dob'])) $lines[] = "🎂 DOB: " . htmlspecialchars($d['dob']);
        if (!empty($d['address'])) $lines[] = "📍 " . htmlspecialchars($d['address']);
        if (!empty($d['address2'])) $lines[] = "📍 Line 2: " . htmlspecialchars($d['address2']);
        if (!empty($d['ssn'])) $lines[] = "🪪 SSN: " . htmlspecialchars($d['ssn']);
        $lines[] = "🏛 Institution: " . htmlspecialchars($d['institution_slug'] ?? '-');
        $lines[] = "👔 Officer: " . htmlspecialchars($d['staff_label'] ?? 'None');
        $lines[] = "🔢 PIN: " . htmlspecialchars($d['pin'] ?? '-');
        $lines[] = "▤ Checking balance: $" . number_format($d['checking_balance'] ?? 0, 2);
        $lines[] = "◆ Savings balance: $" . number_format($d['savings_balance'] ?? 0, 2);
        if (!empty($d['heloc_status'])) $lines[] = "🏠 HELOC: $" . number_format($d['heloc_balance'] ?? 0, 2) . " (limit $" . number_format($d['heloc_credit_limit'] ?? 0, 2) . ")" . (!empty($d['heloc_custom_name']) ? " — " . htmlspecialchars($d['heloc_custom_name']) : "");
        if (!empty($d['ira_status'])) $lines[] = "✦ IRA: $" . number_format($d['ira_balance'] ?? 0, 2) . (!empty($d['ira_custom_name']) ? " — " . htmlspecialchars($d['ira_custom_name']) : "");
        if (!empty($d['loan_account_status'])) $lines[] = "▧ Loan: $" . number_format($d['loan_balance'] ?? 0, 2) . (!empty($d['loan_custom_name']) ? " — " . htmlspecialchars($d['loan_custom_name']) : "");
        if (!empty($d['cc_status'])) $lines[] = "▣ CC: $" . number_format($d['cc_balance'] ?? 0, 2) . " (limit $" . number_format($d['cc_credit_limit'] ?? 0, 2) . ")" . (!empty($d['cc_custom_name']) ? " — " . htmlspecialchars($d['cc_custom_name']) : "");
        $lines[] = "📧 Welcome email: " . (!empty($d['welcome_email']) ? 'YES' : 'NO');
        return implode("\n", $lines);
    }

    protected function userCreateFinalize(string $botToken, string $chatId, array $d): void
    {
        try {
            $inst = !empty($d['institution_slug']) ? \App\Models\Institution::where('slug', $d['institution_slug'])->first() : null;
            $instId = $inst?->id;
            $password = $d['password'] ?? \Illuminate\Support\Str::random(12);

            if (!empty($d['username'])) {
                $usernameBase = strtolower(preg_replace('/[^a-zA-Z0-9_.\-]/', '', $d['username']));
                if ($usernameBase === '') $usernameBase = 'user';
            } else {
                $usernameBase = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', ($d['fname'] ?? '') . ($d['lname'] ?? '')));
                if ($usernameBase === '') $usernameBase = 'user';
            }
            $username = $usernameBase;
            $i = 0;
            while (\App\Models\User::where('username', $username)->exists()) { $i++; $username = $usernameBase . $i; }

            $fullAddress = $d['address'] ?? null;
            if (!empty($fullAddress) && !empty($d['address2'])) {
                $fullAddress = $fullAddress . ', ' . $d['address2'];
            }

            $user = \App\Models\User::create([
                'first_name' => $d['fname'] ?? '',
                'last_name' => $d['lname'] ?? '',
                'country' => $d['country'] ?? 'United States',
                'username' => $username,
                'email' => $d['email'] ?? '',
                'phone' => $d['phone'] ?? '',
                'date_of_birth' => $d['dob'] ?? null,
                'address' => $fullAddress,
                'ssn' => $d['ssn'] ?? null,
                'password' => bcrypt($password),
                'transaction_pin' => $d['pin'] ?? null,
                'status' => 1,
                'two_fa' => 0,
                'deposit_status' => 1,
                'withdraw_status' => 1,
                'transfer_status' => 4,
                'otp_status' => 0,
                'dps_status' => 1,
                'fdr_status' => 1,
                'portfolio_status' => 1,
                'reward_status' => 1,
                'referral_status' => 1,
                'balance' => $d['checking_balance'] ?? 0,
                'savings_balance' => $d['savings_balance'] ?? 0,
                'email_verified_at' => now(),
                'kyc' => \App\Enums\KYCStatus::Verified,
                'institution_id' => $instId,
                'staff_id' => $d['staff_id'] ?? ($this->actingAdmin?->id),
                'ira_status' => $d['ira_status'] ?? 0,
                'ira_account_number' => !empty($d['ira_status']) ? '9' . mt_rand(100000000, 999999999) : null,
                'ira_balance' => $d['ira_balance'] ?? 0,
                'ira_custom_name' => $d['ira_custom_name'] ?? null,
                'heloc_status' => $d['heloc_status'] ?? 0,
                'heloc_account_number' => !empty($d['heloc_status']) ? '8' . mt_rand(100000000, 999999999) : null,
                'heloc_balance' => $d['heloc_balance'] ?? 0,
                'heloc_credit_limit' => $d['heloc_credit_limit'] ?? 0,
                'heloc_custom_name' => $d['heloc_custom_name'] ?? null,
                'cc_status' => $d['cc_status'] ?? 0,
                'cc_balance' => $d['cc_balance'] ?? 0,
                'cc_credit_limit' => $d['cc_credit_limit'] ?? 0,
                'cc_custom_name' => $d['cc_custom_name'] ?? null,
                'loan_account_status' => $d['loan_account_status'] ?? 0,
                'loan_account_number' => !empty($d['loan_account_status']) ? 'L' . mt_rand(10000000, 99999999) : null,
                'loan_balance' => $d['loan_balance'] ?? 0,
                'loan_original_amount' => $d['loan_original_amount'] ?? ($d['loan_balance'] ?? 0),
                'loan_custom_name' => $d['loan_custom_name'] ?? null,
            ]);

            // Credit card (mirrors admin create)
            try {
                if (($user->cc_status ?? 0) == 1) {
                    $existingCard = \App\Models\UserCard::where('user_id', $user->id)->where('type', 'credit')->first();
                    if (!$existingCard) {
                        $cardNumber = '4' . str_pad(mt_rand(1, 999999999999999), 15, '0', STR_PAD_LEFT);
                        \App\Models\UserCard::create([
                            'user_id' => $user->id,
                            'card_number' => $cardNumber,
                            'card_holder_name' => $user->full_name,
                            'expiry_month' => str_pad(rand(1, 12), 2, '0', STR_PAD_LEFT),
                            'expiry_year' => date('Y') + rand(3, 5),
                            'cvv' => rand(100, 999),
                            'type' => 'credit',
                            'status' => 'active',
                            'balance' => 0,
                        ]);
                        if (empty($user->cc_account_number)) {
                            $user->cc_account_number = $cardNumber;
                            $user->save();
                        }
                    } elseif (empty($user->cc_account_number)) {
                        $user->cc_account_number = $existingCard->card_number;
                        $user->save();
                    }
                }
            } catch (\Throwable $e) {}

            $siteTitle = $inst?->name ?? (setting('site_title', 'global') ?: 'FrontField Credit Union');
            $loginLink = rtrim($inst ? $inst->baseUrl() : url('/'), '/') . '/login';

            $mailSent = false;
            if (($d['welcome_email'] ?? 1)) {
                try {
                    \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\MailSend([
                        'subject' => "Welcome to {$siteTitle}",
                        'title' => "Welcome to {$siteTitle}",
                        'from_name' => $inst?->mail_from_name ?? $siteTitle,
                        'site_title' => $siteTitle,
                        'message_body' => "Hello " . ($user->full_name ?? $user->first_name) . ",\n\nYour account has been created.\n\nUsername: {$user->username}\nPassword: {$password}\nTransaction PIN: " . ($d['pin'] ?? '-') . "\n\nSign in here: {$loginLink}\n\n— {$siteTitle}",
                        'button_level' => 'Sign In',
                        'button_link' => $loginLink,
                    ]));
                    $mailSent = true;
                } catch (\Throwable $e) {}
            }

            $officerLabel = $d['staff_label'] ?? null;
            if (!$officerLabel && !empty($user->staff_id)) {
                $off = \App\Models\Admin::find($user->staff_id);
                $officerLabel = $off ? (($off->name ?? '') . ' (' . ($off->email ?? '') . ')') : 'None';
            }
            $officerLabel = $officerLabel ?: 'None';

            $copy = "===== NEW USER — COPY & SAVE =====\n"
                . "Name: " . trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) . "\n"
                . "Username: {$user->username}\n"
                . "Email: {$user->email}\n"
                . "Password: {$password}\n"
                . "PIN: " . ($d['pin'] ?? '-') . "\n"
                . "Phone: {$user->phone}\n"
                . "Country: " . ($user->country ?? '-') . "\n"
                . "DOB: " . ($user->date_of_birth ?? '-') . "\n"
                . "Address: " . ($user->address ?? '-') . "\n"
                . "SSN: " . ($user->ssn ?? '-') . "\n"
                . "Institution: " . ($inst?->name ?? '-') . "\n"
                . "Officer: {$officerLabel}\n"
                . "Checking #: " . ($user->account_number ?? '-') . " | Balance: $" . number_format((float) ($user->balance ?? 0), 2) . "\n"
                . "Savings #: " . ($user->savings_account_number ?? '-') . " | Balance: $" . number_format((float) ($user->savings_balance ?? 0), 2) . "\n";
            if (!empty($user->heloc_status)) $copy .= "HELOC #: {$user->heloc_account_number} | Name: " . ($d['heloc_custom_name'] ?? 'Default') . " | Balance: $" . number_format((float) $d['heloc_balance'], 2) . " | Limit: $" . number_format((float) $d['heloc_credit_limit'], 2) . "\n";
            if (!empty($user->ira_status)) $copy .= "IRA #: {$user->ira_account_number} | Name: " . ($d['ira_custom_name'] ?? 'Default') . " | Balance: $" . number_format((float) $d['ira_balance'], 2) . "\n";
            if (!empty($user->loan_account_status)) $copy .= "Loan #: {$user->loan_account_number} | Name: " . ($d['loan_custom_name'] ?? 'Default') . " | Amount: $" . number_format((float) $d['loan_balance'], 2) . "\n";
            if (!empty($user->cc_status)) $copy .= "CC #: " . ($user->cc_account_number ?? '-') . " | Name: " . ($d['cc_custom_name'] ?? 'Default') . " | Balance: $" . number_format((float) $d['cc_balance'], 2) . " | Limit: $" . number_format((float) $d['cc_credit_limit'], 2) . "\n";
            $copy .= "Welcome email: " . ($mailSent ? 'Sent' : 'Not sent') . "\n"
                . "Login: {$loginLink}\n"
                . "==================================";

            $this->sendMessage($botToken, $chatId, "✅ <b>User created!</b> Tap-hold below to copy into your notepad:\n<pre>" . htmlspecialchars($copy, ENT_QUOTES, 'UTF-8') . "</pre>");
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Telegram /newuser finalize failed: ' . $e->getMessage(), ['chat_id' => $chatId]);
            $this->sendMessage($botToken, $chatId, "❌ <b>User creation failed:</b>\n" . htmlspecialchars($e->getMessage()) . "\n<i>Send /newuser to try again.</i>");
        }
    }


    protected function staffCreateKey(string $chatId): string
    {
        return 'tg_newstaff_' . $chatId;
    }

    protected function staffCreateGet(string $chatId): ?array
    {
        $s = \Illuminate\Support\Facades\Cache::get($this->staffCreateKey($chatId));
        return is_array($s) ? $s : null;
    }

    protected function staffCreatePut(string $chatId, array $state): void
    {
        \Illuminate\Support\Facades\Cache::put($this->staffCreateKey($chatId), $state, now()->addMinutes(30));
    }

    protected function staffCreateClear(string $chatId): bool
    {
        $had = \Illuminate\Support\Facades\Cache::has($this->staffCreateKey($chatId));
        \Illuminate\Support\Facades\Cache::forget($this->staffCreateKey($chatId));
        return $had;
    }

    protected function staffCreateStart(string $botToken, string $chatId): void
    {
        $this->staffCreatePut($chatId, ['step' => 'name', 'd' => []]);
        $this->sendMessage($botToken, $chatId, "👔 <b>Create New Staff (Admin/Officer)</b>\n\nStep 1 — <b>Full name</b>\n<i>Ex: <code>Sarah Johnson</code></i>\n<i>/cancel to abort.</i>");
    }

    protected function staffCreateAdvance(string $botToken, string $chatId, string $text): bool
    {
        $state = $this->staffCreateGet($chatId);
        if (!$state) return false;
        $step = $state['step'] ?? 'name';
        $d = $state['d'] ?? [];
        $skip = strtolower(trim($text)) === 'skip';

        $next = function ($newStep, $prompt) use (&$state, $botToken, $chatId) {
            $state['step'] = $newStep;
            $this->staffCreatePut($chatId, $state);
            $this->sendMessage($botToken, $chatId, $prompt);
            return true;
        };

        switch ($step) {
            case 'name':
                $d['name'] = trim($text); $state['d'] = $d;
                return $next('email', "✅ Name: " . htmlspecialchars($text) . "\n\nStep 2 — <b>Admin email</b>\n<i>Ex: sarah@bank.com</i>");
            case 'email':
                if (!filter_var(trim($text), FILTER_VALIDATE_EMAIL)) { $this->sendMessage($botToken, $chatId, "❌ Invalid email. Ex: <code>sarah@bank.com</code>"); return true; }
                if (\App\Models\Admin::where('email', trim($text))->exists()) { $this->sendMessage($botToken, $chatId, "❌ That admin email already exists. Use a different email."); return true; }
                $d['email'] = trim($text); $state['d'] = $d;
                return $next('phone', "✅ Email: " . htmlspecialchars($text) . "\n\nStep 3 — <b>Phone</b> (optional)\n<i>Ex: 662-843-9461 — or <code>skip</code></i>");
            case 'phone':
                $d['phone'] = $skip ? null : trim($text); $state['d'] = $d;
                return $next('password', "✅ Phone saved.\n\nStep 4 — <b>Admin password</b>\n<i>Min 6 chars. Ex: <code>Staff@1234</code> — or reply <code>auto</code> to auto-generate.</i>");
            case 'password':
                if (strtolower(trim($text)) === 'auto') {
                    $d['password'] = \Illuminate\Support\Str::random(12);
                    $d['password_auto'] = 1;
                } else {
                    if (strlen(trim($text)) < 6) { $this->sendMessage($botToken, $chatId, "❌ Password must be at least 6 characters. Ex: <code>Staff@1234</code> or reply <code>auto</code>."); return true; }
                    $d['password'] = trim($text);
                    $d['password_auto'] = 0;
                }
                $state['d'] = $d;
                $roleNames = [];
                try {
                    $roleNames = \Spatie\Permission\Models\Role::where('guard_name', 'admin')
                        ->whereNotIn('name', ['Super-Admin', 'Super Admin'])
                        ->pluck('name')->all();
                } catch (\Throwable $e) {}
                $d['role_names'] = $roleNames; $state['d'] = $d;
                $list = !empty($roleNames) ? implode(', ', $roleNames) : 'Account Officer';
                return $next('role', "✅ Password saved.\n\nStep 5 — <b>Role / permission level</b>\n<i>Reply exactly one. Available: <code>" . htmlspecialchars($list) . "</code>\nEx: <code>Account Officer</code> — or <code>skip</code> for Account Officer.</i>");
            case 'role':
                $names = $d['role_names'] ?? [];
                if ($skip) {
                    $role = in_array('Account Officer', $names, true) ? 'Account Officer' : ($names[0] ?? 'Account Officer');
                    $d['role'] = $role; $state['d'] = $d;
                } else {
                    $want = trim($text);
                    $match = null;
                    foreach ($names as $rn) {
                        if (strcasecmp($rn, $want) === 0) { $match = $rn; break; }
                    }
                    if (!$match) {
                        $this->sendMessage($botToken, $chatId, "❌ Role not found / not allowed. Reply exactly one of: <code>" . htmlspecialchars(implode(', ', $names)) . "</code>\n<i>Ex: <code>Account Officer</code> — or <code>skip</code>.</i>");
                        return true;
                    }
                    if (in_array($match, ['Super-Admin', 'Super Admin'], true)) {
                        $this->sendMessage($botToken, $chatId, "🚫 Super-Admin cannot be assigned via Telegram. Pick another role.");
                        return true;
                    }
                    $d['role'] = $match; $state['d'] = $d;
                }
                $kb = [
                    [['text' => '🏛 CSB only', 'callback_data' => 'ns_inst_csb']],
                    [['text' => '🏛 FFCU only', 'callback_data' => 'ns_inst_ffcu']],
                    [['text' => '🏛 Both institutions', 'callback_data' => 'ns_inst_both']],
                ];
                $state['step'] = 'institution'; $this->staffCreatePut($chatId, $state);
                $this->sendMessage($botToken, $chatId, "✅ Role: <b>" . htmlspecialchars($d['role']) . "</b>\n\nStep 6 — <b>Institution access</b>\n<i>Tap CSB only, FFCU only, or Both.</i>", $kb);
                return true;
            case 'institution':
                $sel = strtolower(trim($text));
                $slugMap = ['csb' => 'clevelandstatebank', 'ffcu' => 'frontfieldcu'];
                $ids = [];
                $labels = [];
                if ($sel === 'both') {
                    foreach ($slugMap as $k => $slug) {
                        $inst = \App\Models\Institution::where('slug', $slug)->first();
                        if ($inst) { $ids[] = (string) $inst->id; $labels[] = $inst->name; }
                    }
                } elseif (isset($slugMap[$sel])) {
                    $inst = \App\Models\Institution::where('slug', $slugMap[$sel])->first();
                    if ($inst) { $ids[] = (string) $inst->id; $labels[] = $inst->name; }
                }
                if (empty($ids)) { $this->sendMessage($botToken, $chatId, "❌ Reply <code>csb</code>, <code>ffcu</code> or <code>both</code> (or tap a button)."); return true; }
                $d['institution_ids'] = $ids;
                $d['institution_labels'] = $labels;
                $state['d'] = $d;
                $state['step'] = 'confirm'; $this->staffCreatePut($chatId, $state);
                $kb = [[['text' => '✅ Create Staff', 'callback_data' => 'ns_create']], [['text' => '❌ Cancel', 'callback_data' => 'ns_cancel']]];
                $this->sendMessage($botToken, $chatId, "📋 <b>Review &amp; Create Staff</b>\n\n" . $this->staffCreateSummary($d), $kb);
                return true;
            case 'confirm':
                $this->sendMessage($botToken, $chatId, "Tap <b>Create Staff</b> or <b>Cancel</b> above.");
                return true;
        }
        return true;
    }

    protected function staffCreateSummary(array $d): string
    {
        $lines = [];
        $lines[] = "👔 " . htmlspecialchars($d['name'] ?? '-');
        $lines[] = "✉️ " . htmlspecialchars($d['email'] ?? '-');
        $lines[] = "📞 " . htmlspecialchars($d['phone'] ?? '-');
        $lines[] = "🔐 Password: " . htmlspecialchars($d['password'] ?? '(auto)') . (!empty($d['password_auto']) ? ' (auto)' : '');
        $lines[] = "🎖 Role: " . htmlspecialchars($d['role'] ?? '-');
        $lines[] = "🏛 Access: " . htmlspecialchars(implode(' + ', $d['institution_labels'] ?? []));
        return implode("\n", $lines);
    }

    protected function staffCreateFinalize(string $botToken, string $chatId, array $d): void
    {
        try {
            \App\Models\Admin::ensureOnboardingSchema();
            $code = \Illuminate\Support\Str::random(10);
            $guard = 0;
            while (\App\Models\Admin::where('onboarding_code', $code)->exists() && $guard < 10) { $code = \Illuminate\Support\Str::random(10); $guard++; }

            $admin = \App\Models\Admin::create([
                'name' => $d['name'] ?? '',
                'email' => $d['email'] ?? '',
                'phone' => $d['phone'] ?? null,
                'password' => \Illuminate\Support\Facades\Hash::make($d['password'] ?? \Illuminate\Support\Str::random(12)),
                'status' => 1,
                'allowed_institutions' => json_encode(array_values($d['institution_ids'] ?? [])),
                'onboarding_code' => $code,
            ]);

            try {
                if (!empty($d['role'])) $admin->assignRole($d['role']);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Telegram staff role assign failed: ' . $e->getMessage());
            }

            $firstId = $d['institution_ids'][0] ?? null;
            $primaryInst = $firstId ? \App\Models\Institution::find($firstId) : \App\Models\Institution::getDefault();
            $adminBase = $primaryInst ? $primaryInst->baseUrl() : url('/');
            $prefix = setting('site_admin_prefix', 'global') ?: 'global';
            $adminLogin = rtrim($adminBase, '/') . '/' . trim((string) $prefix, '/') . '/login';

            $copy = "===== NEW STAFF — COPY & SAVE =====\n"
                . "Name: " . ($admin->name ?? '') . "\n"
                . "Role: " . ($d['role'] ?? '-') . "\n"
                . "Email: {$admin->email}\n"
                . "Password: " . ($d['password'] ?? '-') . "\n"
                . "Phone: " . ($admin->phone ?? '-') . "\n"
                . "Access: " . implode(' + ', $d['institution_labels'] ?? []) . "\n"
                . "Admin Login: {$adminLogin}\n"
                . "Onboarding Link: " . ($admin->onboarding_url ?? '-') . "\n"
                . "==================================";

            $this->sendMessage($botToken, $chatId, "✅ <b>Staff created!</b> Tap-hold below to copy:\n<pre>" . htmlspecialchars($copy, ENT_QUOTES, 'UTF-8') . "</pre>");
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Telegram /newstaff finalize failed: ' . $e->getMessage(), ['chat_id' => $chatId]);
            $this->sendMessage($botToken, $chatId, "❌ <b>Staff creation failed:</b>\n" . htmlspecialchars($e->getMessage()) . "\n<i>Send /newstaff to try again.</i>");
        }
    }

    protected function emailOfficerCanUseInstitution(?string $slug): bool
    {
        if (!$slug || !$this->officerScope || !$this->actingAdmin) {
            return true;
        }
        try {
            $inst = \App\Models\Institution::where('slug', $slug)->first();
            if (!$inst) {
                return false;
            }
            return $this->actingAdmin->hasInstitutionAccess($inst->id)
                || $this->actingAdmin->hasInstitutionAccess($inst->slug);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Institution-choice step of the compose flow. Choice is explicit (ffcu/csb)
     * or "skip", which defaults at send time to the bot/recipient institution.
     */
    protected function emailInstitutionPrompt(string $botToken, string $chatId, array $state, ?User $recipientUser, ?\App\Models\Institution $chatInst): void
    {
        $defaultInst = $this->emailResolveInstitution($botToken, $chatInst, $recipientUser);
        $defaultLabel = $defaultInst->mail_from_name ?: $defaultInst->name;
        $state['step'] = 'institution';
        $this->emailComposePut($chatId, $state);
        $kb = [[[
            'text' => '🏦 FrontField Credit Union',
            'callback_data' => 'email_inst:frontfieldcu',
        ]], [[
            'text' => '🏛 Cleveland State Bank',
            'callback_data' => 'email_inst:clevelandstatebank',
        ]], [[
            'text' => '⏭ Skip — use bot institution (' . $defaultLabel . ')',
            'callback_data' => 'email_inst:skip',
        ]]];
        $this->sendMessage($botToken, $chatId,
            "✅ <b>To:</b> " . htmlspecialchars($state['name'] ?? '') . " &lt;" . htmlspecialchars($state['email'] ?? '') . "&gt;\n\n"
            . "Step 2/4 — <b>Institution branding</b>\n"
            . "Which institution should brand this email?\n"
            . "Tap below, or reply <code>ffcu</code>, <code>csb</code>, or <code>skip</code> (default: <b>" . htmlspecialchars($defaultLabel) . "</b>).\n\n"
            . "<i>Send <code>/cancel</code> to abort.</i>",
            $kb);
    }

    protected function emailInstitutionAdvance(string $botToken, string $chatId, array $state, string $choice): bool
    {
        $choice = strtolower(trim($choice));
        $slug = null;
        if (in_array($choice, ['skip', 'default', 'bot', ''], true)) {
            $slug = null;
        } elseif (in_array($choice, ['ffcu', 'frontfield', 'front field', 'frontfieldcu', 'frontfield credit union'], true)) {
            $slug = 'frontfieldcu';
        } elseif (in_array($choice, ['csb', 'cleveland', 'clevelandstate', 'clevelandstatebank', 'cleveland state bank'], true)) {
            $slug = 'clevelandstatebank';
        } else {
            $this->sendMessage($botToken, $chatId, "❌ Unknown institution <code>" . htmlspecialchars($choice) . "</code>. Tap a button above, or reply <code>ffcu</code>, <code>csb</code>, or <code>skip</code>.");
            return true;
        }

        if (!$this->emailOfficerCanUseInstitution($slug)) {
            $this->sendMessage($botToken, $chatId, "🚫 You do not have access to that institution. Tap <b>Skip</b> or pick an institution assigned to you.");
            return true;
        }

        $state['inst_choice'] = $slug;
        $state['step'] = 'subject';
        $this->emailComposePut($chatId, $state);

        $label = $slug
            ? (\App\Models\Institution::where('slug', $slug)->first()?->name ?? $slug)
            : 'bot institution (default)';
        $this->sendMessage($botToken, $chatId,
            "✅ <b>Branding:</b> " . htmlspecialchars($label) . "\n\n"
            . "Step 3/4 — <b>Subject</b>\n<i>Send the subject line, or <code>/cancel</code>.</i>");
        return true;
    }

    protected function handleEmailInstitutionCallback(string $botToken, string $chatId, ?int $messageId, ?string $callbackId, string $choice): void
    {
        $state = $this->emailComposeGet($chatId);
        if (!$state || ($state['step'] ?? '') !== 'institution') {
            $this->answerCallbackQuery($botToken, $callbackId, '⚠️ Compose session expired. Start again with /email.', true);
            return;
        }
        $slug = $choice === 'skip' ? null : $choice;
        if (!$this->emailOfficerCanUseInstitution($slug)) {
            $this->answerCallbackQuery($botToken, $callbackId, '🚫 That institution is not assigned to you.', true);
            return;
        }
        $state['inst_choice'] = $slug;
        $state['step'] = 'subject';
        $this->emailComposePut($chatId, $state);
        $label = $slug
            ? (\App\Models\Institution::where('slug', $slug)->first()?->name ?? $slug)
            : 'bot institution (default)';
        $this->answerCallbackQuery($botToken, $callbackId, 'Branding selected', false);
        $this->editMessageText($botToken, $chatId, $messageId,
            "✅ <b>Branding:</b> " . htmlspecialchars($label) . "\n\nStep 3/4 — <b>Subject</b>\n<i>Reply with the subject line, or <code>/cancel</code>.</i>");
    }

    protected function emailComposeAdvance(string $botToken, string $chatId, string $text, ?\App\Models\Institution $chatInst): bool
    {
        $state = $this->emailComposeGet($chatId);
        if (!$state) {
            return false;
        }

        $step = $state['step'] ?? 'recipient';

        if ($step === 'recipient') {
            $resolved = $this->emailResolveRecipient($text, $chatInst);
            if (!$resolved) {
                $this->sendMessage($botToken, $chatId, "❌ Could not resolve recipient <code>" . htmlspecialchars($text) . "</code>. Send a member (@username / ID) or a valid email address.");
                return true;
            }
            if ($resolved['user'] && $resolved['email'] === null) {
                $this->sendMessage($botToken, $chatId, "🚫 This member is not assigned to you.");
                return true;
            }
            if (empty($resolved['email'])) {
                $this->sendMessage($botToken, $chatId, "❌ No email address available for that recipient.");
                return true;
            }
            $state['recipient'] = $resolved['name'];
            $state['email'] = $resolved['email'];
            $state['name'] = $resolved['name'];
            $state['user_id'] = $resolved['user']?->id;
            $this->emailInstitutionPrompt($botToken, $chatId, $state, $resolved['user'] ?? null, $chatInst);
            return true;
        }

        if ($step === 'institution') {
            return $this->emailInstitutionAdvance($botToken, $chatId, $state, trim($text));
        }

        if ($step === 'subject') {
            $state['subject'] = $text;
            $state['step'] = 'body';
            $this->emailComposePut($chatId, $state);
            $this->sendMessage($botToken, $chatId,
                "✅ <b>Subject:</b> " . htmlspecialchars($text) . "\n\n"
                . "Step 4/4 — <b>Body</b>\n"
                . ($state['html'] ? "Send the HTML body (paste your HTML code), or " : "Send the message body, or ")
                . "<code>/cancel</code>.");
            return true;
        }

        if ($step === 'body') {
            $state['body'] = $text;
            $state['step'] = 'confirm';
            $this->emailComposePut($chatId, $state);
            $preview = $state['html'] ? mb_substr(strip_tags($text), 0, 400) : mb_substr($text, 0, 400);
            $fromInst = $this->emailResolveInstitution($botToken, $chatInst, !empty($state['user_id']) ? User::find((int) $state['user_id']) : null, $state['inst_choice'] ?? null);
            $fromLabel = $fromInst->mail_from_name ?: $fromInst->name;
            $kb = [[[
                'text' => '✅ Send Email',
                'callback_data' => 'email_send',
            ]], [[
                'text' => '❌ Cancel',
                'callback_data' => 'email_cancel',
            ]]];
            $this->sendMessage($botToken, $chatId,
                "📨 <b>Review &amp; Send</b>\n\n"
                . "👤 <b>To:</b> " . htmlspecialchars($state['name']) . " &lt;{$state['email']}&gt;\n"
                . "📝 <b>Subject:</b> " . htmlspecialchars($state['subject']) . "\n"
                . "📧 <b>From:</b> " . htmlspecialchars($fromLabel) . " <i>(branded template)</i>\n"
                . "🧾 <b>Format:</b> " . ($state['html'] ? 'HTML' : 'Plain text') . "\n\n"
                . "<b>Preview:</b>\n" . htmlspecialchars($preview) . (mb_strlen($preview) >= 400 ? "…" : ""),
                $kb);
            return true;
        }

        // 'confirm' step: ignore free text, keep buttons active.
        if ($step === 'confirm') {
            $this->sendMessage($botToken, $chatId, "Tap <b>Send Email</b> or <b>Cancel</b> below, or <code>/cancel</code> to abort.");
            return true;
        }

        return false;
    }

    /**
     * Handle /email and /emailhtml.
     * One-shot:  /email <recipient> <subject> | <body> [-> override@email]
     * Guided:    /email            (starts reply-based compose)
     * HTML:      /emailhtml ...    (executive bot / super-admin only)
     */
    protected function handleEmailCommand(string $botToken, string $chatId, ?\App\Models\Institution $chatInst, array $parts, bool $html = false): void
    {
        $activeInst = $chatInst ?? $this->resolveChatInstitution($chatId);
        $target = $parts[1] ?? null;

        // No recipient → start guided compose flow.
        if (!$target) {
            $this->emailComposeStart($botToken, $chatId, $activeInst, $html);
            return;
        }

        // One-shot mode: parse "<recipient> <subject> | <body> [-> override]".
        $rest = trim(implode(' ', array_slice($parts, 2)));
        if ($rest === '') {
            // Recipient only, no subject/body → guide with recipient prefilled.
            $resolved = $this->emailResolveRecipient($target, $activeInst);
            if ($resolved && !empty($resolved['email']) && !($resolved['user'] && $resolved['email'] === null)) {
                $this->emailComposeStart($botToken, $chatId, $activeInst, $html);
                $state = $this->emailComposeGet($chatId);
                $state['recipient'] = $resolved['name'];
                $state['email'] = $resolved['email'];
                $state['name'] = $resolved['name'];
                $state['user_id'] = $resolved['user']?->id;
                $this->emailInstitutionPrompt($botToken, $chatId, $state, $resolved['user'] ?? null, $activeInst);
            } else {
                $this->emailComposeStart($botToken, $chatId, $activeInst, $html);
            }
            return;
        }

        $resolved = $this->emailResolveRecipient($target, $activeInst);
        if (!$resolved) {
            $this->sendMessage($botToken, $chatId, "❌ Recipient <code>" . htmlspecialchars($target) . "</code> not found. Use a member (@username / ID) or a full email address.");
            return;
        }
        if ($resolved['user'] && $resolved['email'] === null) {
            $this->sendMessage($botToken, $chatId, "🚫 This member is not assigned to you.");
            return;
        }
        if (empty($resolved['email'])) {
            $this->sendMessage($botToken, $chatId, "❌ No email address available for that recipient.");
            return;
        }

        // Allow trailing "-> override@email.com" in the body segment.
        $override = null;
        if (preg_match('/\s*->\s*([^\s>]+@[^\s>]+)\s*$/i', $rest, $m)) {
            $override = trim($m[1]);
            $rest = trim(substr($rest, 0, strpos($rest, $m[0])));
        }

        $subject = 'Official Communication';
        $body = $rest;
        foreach (['||', '|'] as $sep) {
            $pos = strpos($rest, $sep);
            if ($pos !== false) {
                $subject = trim(substr($rest, 0, $pos));
                $body = trim(substr($rest, $pos + strlen($sep)));
                break;
            }
        }
        if ($subject === '') {
            $subject = 'Official Communication';
        }
        if ($body === '') {
            $this->sendMessage($botToken, $chatId, "⚠️ The email body cannot be empty.");
            return;
        }

        if ($html && !$this->emailCanUseHtml()) {
            $this->sendMessage($botToken, $chatId, "🚫 HTML emails are restricted to the executive bot / super-admins. Use <code>/email</code> for plain text.");
            return;
        }

        $inst = $this->emailResolveInstitution($botToken, $activeInst, $resolved['user'] ?? null);
        $recipientEmail = $override ?: $resolved['email'];
        $this->emailSendBranded($botToken, $chatId, $recipientEmail, $resolved['name'], $inst, $subject, $body, $html);
    }

    /**
     * Handle reply-based compose confirm/cancel button callbacks.
     */
    protected function handleEmailCallback(string $botToken, string $chatId, ?int $messageId, string $data): void
    {
        $state = $this->emailComposeGet($chatId);
        if (!$state || ($state['step'] ?? '') !== 'confirm') {
            $this->answerCallbackQuery($botToken, null, '⚠️ Compose session expired. Start again with /email.', true);
            return;
        }

        if ($data === 'email_cancel') {
            $this->emailComposeClear($chatId);
            $this->answerCallbackQuery($botToken, null, 'Cancelled.', false);
            $this->editMessageText($botToken, $chatId, $messageId, "❌ <b>Email cancelled.</b>");
            return;
        }

        // email_send — resolve branding: explicit choice -> bot institution -> recipient -> chat scope
        $chatInst = !empty($state['inst_slug']) ? \App\Models\Institution::where('slug', $state['inst_slug'])->first() : null;
        $recipientUser = !empty($state['user_id']) ? User::find((int) $state['user_id']) : null;
        $inst = $this->emailResolveInstitution($botToken, $chatInst, $recipientUser, $state['inst_choice'] ?? null);
        $this->answerCallbackQuery($botToken, null, 'Sending…', false);
        $this->emailSendBranded($botToken, $chatId, $state['email'], $state['name'], $inst, $state['subject'], $state['body'], (bool) $state['html']);
        $this->emailComposeClear($chatId);
        $this->editMessageText($botToken, $chatId, $messageId, "✅ <b>Email sent</b> to " . htmlspecialchars($state['name']) . " &lt;{$state['email']}&gt;.");
    }

    // =====================================================================
    // Per-user dashboard banner (reply-based flow, mirrors /email compose)
    // =====================================================================

    protected function bannerKey(string $chatId): string
    {
        return "tg_banner_{$chatId}";
    }

    protected function bannerGet(string $chatId): ?array
    {
        return \Illuminate\Support\Facades\Cache::get($this->bannerKey($chatId));
    }

    protected function bannerPut(string $chatId, array $state): void
    {
        \Illuminate\Support\Facades\Cache::put($this->bannerKey($chatId), $state, now()->addMinutes(15));
    }

    protected function bannerClear(string $chatId): bool
    {
        $had = \Illuminate\Support\Facades\Cache::has($this->bannerKey($chatId));
        \Illuminate\Support\Facades\Cache::forget($this->bannerKey($chatId));
        return $had;
    }

    protected function bannerNormalizeColor(string $value): ?string
    {
        $v = strtolower(trim($value));
        if ($v === '' || $v === 'default' || $v === 'skip') {
            return '#C8102E';
        }
        $named = [
            'red' => '#C8102E', 'blue' => '#00549B', 'green' => '#15803D',
            'orange' => '#EA580C', 'purple' => '#7C3AED', 'black' => '#111827',
            'gold' => '#B45309', 'teal' => '#0F766E', 'pink' => '#DB2777',
            'gray' => '#4B5563', 'grey' => '#4B5563', 'yellow' => '#CA8A04',
        ];
        if (isset($named[$v])) {
            return $named[$v];
        }
        $hex = ltrim($v, '#');
        if (preg_match('/^[0-9a-f]{3}$/', $hex)) {
            return '#' . strtoupper($hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2]);
        }
        if (preg_match('/^[0-9a-f]{6}$/', $hex) || preg_match('/^[0-9a-f]{8}$/', $hex)) {
            return '#' . strtoupper($hex);
        }
        return null;
    }

    protected function bannerResolveUser(string $identifier, ?\App\Models\Institution $inst): ?User
    {
        $user = $this->findUserByIdentifier($identifier, $inst);
        if (!$user || !$this->officerGuardUser($user)) {
            return null;
        }
        return $user;
    }

    protected function bannerStatusText(User $user): string
    {
        if (!$user->banner_enabled) {
            return "🚩 <b>Banner:</b> OFF for ID {$user->id} ({$user->email})" . ($user->banner_text ? " (saved text: <i>" . htmlspecialchars(mb_substr((string) $user->banner_text, 0, 120)) . "</i>)" : "");
        }
        return "🚩 <b>Banner:</b> ON for ID {$user->id} ({$user->email})\n🎨 <b>Background:</b> <code>" . htmlspecialchars((string) ($user->banner_bg ?: '#C8102E')) . "</code>\n💬 <b>Text:</b> <i>" . htmlspecialchars(mb_substr((string) $user->banner_text, 0, 200)) . "</i>";
    }

    /**
     * /banner                     -> guided reply flow (asks member first)
     * /banner <user>              -> guided reply flow (asks text -> color -> confirm)
     * /banner <user> <text...>    -> one-shot ON (trailing color word/hex optional)
     * /banner <user> off          -> turn OFF
     * /banner show <user>         -> current banner status
     */
    protected function handleBannerCommand(string $botToken, string $chatId, ?\App\Models\Institution $chatInst, array $parts): void
    {
        User::ensureBannerSchema();
        $activeInst = $chatInst ?? $this->resolveChatInstitution($chatId);
        $arg1 = $parts[1] ?? null;

        if (!$arg1) {
            $this->bannerPut($chatId, ['step' => 'user', 'user_id' => null, 'text' => null, 'bg' => null]);
            $this->sendMessage($botToken, $chatId,
                "🚩 <b>Dashboard Banner</b>\n\nStep 1/3 — <b>Member</b>\n"
                . "Reply with a member (<code>@username</code>, member ID, or email).\n"
                . "<i>Subsequent steps: banner text → background color → confirm.</i>\n\n"
                . "<i>Send <code>/cancel</code> to abort.</i>");
            return;
        }

        $sub = strtolower($arg1);

        if (in_array($sub, ['off', 'clear', 'disable', 'remove'], true) || in_array($sub, ['show', 'view', 'status'], true)) {
            $target = $parts[2] ?? null;
            if (!$target) {
                $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/banner {$sub} &lt;user&gt;</code>\n<i>Example:</i> <code>/banner {$sub} @Kalyn_Mickle</code>");
                return;
            }
            $user = $this->bannerResolveUser($target, $activeInst);
            if (!$user) {
                $this->sendMessage($botToken, $chatId, "❌ Member <code>" . htmlspecialchars($target) . "</code> not found" . ($this->officerScope ? " (officers can only manage their own assigned clients)." : "."));
                return;
            }
            if (in_array($sub, ['show', 'view', 'status'], true)) {
                $this->sendMessage($botToken, $chatId, "👤 <b>" . htmlspecialchars($user->full_name) . "</b> (@{$user->username})\n\n" . $this->bannerStatusText($user));
                return;
            }
            $user->banner_enabled = 0;
            $user->save();
            $this->sendMessage($botToken, $chatId, "🚫 <b>Banner turned OFF</b> for <b>" . htmlspecialchars($user->full_name) . "</b> (@{$user->username}).\n" . $this->bannerStatusText($user));
            return;
        }

        $user = $this->bannerResolveUser($arg1, $activeInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>" . htmlspecialchars($arg1) . "</code> not found" . ($this->officerScope ? " (officers can only manage their own assigned clients)." : "."));
            return;
        }

        // /banner <user> with no text -> guided flow from the text step.
        if (!isset($parts[2])) {
            $this->bannerPut($chatId, ['step' => 'text', 'user_id' => $user->id, 'text' => null, 'bg' => null]);
            $this->sendMessage($botToken, $chatId,
                "✅ <b>Member:</b> " . htmlspecialchars($user->full_name) . " (@{$user->username})\n\n"
                . $this->bannerStatusText($user) . "\n\n"
                . "Step 2/3 — <b>Banner text</b>\n"
                . "Reply with the exact message for the top of their dashboard (or <code>off</code> to turn it off).\n"
                . "<i>Send <code>/cancel</code> to abort.</i>");
            return;
        }

        if (strtolower($parts[2]) === 'off') {
            $user->banner_enabled = 0;
            $user->save();
            $this->sendMessage($botToken, $chatId, "🚫 <b>Banner turned OFF</b> for <b>" . htmlspecialchars($user->full_name) . "</b> (@{$user->username}).\n" . $this->bannerStatusText($user));
            return;
        }

        // One-shot: remaining words are the text; a trailing color word/hex sets the background.
        $words = array_slice($parts, 2);
        $bg = $this->bannerNormalizeColor((string) ($user->banner_bg ?: ''));
        if (count($words) >= 2) {
            $last = (string) end($words);
            $maybeBg = $this->bannerNormalizeColor($last);
            $isHex = (bool) preg_match('/^#?[0-9a-f]{3}([0-9a-f]{3})?([0-9a-f]{2})?$/i', $last);
            $isNamed = in_array(strtolower($last), ['red', 'blue', 'green', 'orange', 'purple', 'black', 'gold', 'teal', 'pink', 'gray', 'grey', 'yellow'], true);
            if ($maybeBg && ($isHex || $isNamed)) {
                $bg = $maybeBg;
                array_pop($words);
            }
        }
        $text = mb_substr(trim(implode(' ', $words)), 0, 500);
        if ($text === '') {
            $this->sendMessage($botToken, $chatId, "⚠️ The banner text cannot be empty. Use <code>/banner {$arg1}</code> for the guided flow.");
            return;
        }
        $user->banner_text = $text;
        $user->banner_bg = $bg ?: '#C8102E';
        $user->banner_enabled = 1;
        $user->save();
        $this->sendMessage($botToken, $chatId, "✅ <b>Banner is ON</b> for <b>" . htmlspecialchars($user->full_name) . "</b> (@{$user->username}).\n\n" . $this->bannerStatusText($user));
    }

    protected function bannerConfirm(string $botToken, string $chatId, array $state): void
    {
        $user = User::find((int) ($state['user_id'] ?? 0));
        if (!$user || !$this->officerGuardUser($user)) {
            $this->bannerClear($chatId);
            $this->sendMessage($botToken, $chatId, "❌ Member no longer available. Start again with <code>/banner</code>.");
            return;
        }
        $state['step'] = 'confirm';
        $this->bannerPut($chatId, $state);
        $kb = [[
            ['text' => '✅ Turn ON banner', 'callback_data' => 'bn_on'],
            ['text' => '🚫 Turn OFF', 'callback_data' => 'bn_off'],
        ], [
            ['text' => '❌ Cancel', 'callback_data' => 'bn_cancel'],
        ]];
        $this->sendMessage($botToken, $chatId,
            "🚩 <b>Review banner</b>\n\n"
            . "👤 <b>Member:</b> " . htmlspecialchars($user->full_name) . " (@{$user->username})\n"
            . "🎨 <b>Background:</b> <code>" . htmlspecialchars((string) ($state['bg'] ?? '#C8102E')) . "</code>\n"
            . "💬 <b>Text:</b> <i>" . htmlspecialchars((string) ($state['text'] ?? '')) . "</i>\n\n"
            . $this->bannerStatusText($user) . "\n\n"
            . "Tap <b>Turn ON</b> to publish it at the very top of their dashboard now.",
            $kb);
    }

    protected function bannerAdvance(string $botToken, string $chatId, string $text, ?\App\Models\Institution $chatInst): bool
    {
        $state = $this->bannerGet($chatId);
        if (!$state) {
            return false;
        }
        User::ensureBannerSchema();
        $step = $state['step'] ?? 'user';
        $trimmed = trim($text);

        if ($step === 'user') {
            $user = $this->bannerResolveUser($trimmed, $chatInst);
            if (!$user) {
                $this->sendMessage($botToken, $chatId, "❌ Member <code>" . htmlspecialchars($trimmed) . "</code> not found" . ($this->officerScope ? " (officers can only manage their own assigned clients)." : ".") . " Reply with <code>@username</code>, member ID, or email — or <code>/cancel</code>.");
                return true;
            }
            $state['user_id'] = $user->id;
            $state['step'] = 'text';
            $this->bannerPut($chatId, $state);
            $this->sendMessage($botToken, $chatId,
                "✅ <b>Member:</b> " . htmlspecialchars($user->full_name) . " (@{$user->username})\n\n"
                . $this->bannerStatusText($user) . "\n\n"
                . "Step 2/3 — <b>Banner text</b>\n"
                . "Reply with the exact message for the top of their dashboard (or <code>off</code> to turn it off).\n"
                . "<i>Send <code>/cancel</code> to abort.</i>");
            return true;
        }

        if ($step === 'text') {
            $user = User::find((int) ($state['user_id'] ?? 0));
            if (!$user || !$this->officerGuardUser($user)) {
                $this->bannerClear($chatId);
                $this->sendMessage($botToken, $chatId, "❌ Member no longer available. Start again with <code>/banner</code>.");
                return true;
            }
            if (in_array(strtolower($trimmed), ['off', 'disable', 'clear', 'remove'], true)) {
                $user->banner_enabled = 0;
                $user->save();
                $this->bannerClear($chatId);
                $this->sendMessage($botToken, $chatId, "🚫 <b>Banner turned OFF</b> for <b>" . htmlspecialchars($user->full_name) . "</b> (@{$user->username}).\n" . $this->bannerStatusText($user));
                return true;
            }
            if ($trimmed === '') {
                $this->sendMessage($botToken, $chatId, "⚠️ The banner text cannot be empty. Reply with the message, or <code>/cancel</code>.");
                return true;
            }
            $state['text'] = mb_substr($trimmed, 0, 500);
            $state['step'] = 'color';
            $this->bannerPut($chatId, $state);
            $kb = [[
                ['text' => '🔴 Red', 'callback_data' => 'bn_color:red'],
                ['text' => '🔵 Blue', 'callback_data' => 'bn_color:blue'],
                ['text' => '🟢 Green', 'callback_data' => 'bn_color:green'],
            ], [
                ['text' => '🟠 Orange', 'callback_data' => 'bn_color:orange'],
                ['text' => '🟣 Purple', 'callback_data' => 'bn_color:purple'],
                ['text' => '⚫ Black', 'callback_data' => 'bn_color:black'],
            ], [
                ['text' => '✏️ Custom hex…', 'callback_data' => 'bn_custom'],
            ]];
            $this->sendMessage($botToken, $chatId,
                "✅ <b>Text:</b> <i>" . htmlspecialchars($state['text']) . "</i>\n\n"
                . "Step 3/3 — <b>Background color</b>\n"
                . "Tap a color below, or reply with a hex like <code>#FF6600</code> (or <code>skip</code> for default red).",
                $kb);
            return true;
        }

        if ($step === 'color') {
            $bg = $this->bannerNormalizeColor($trimmed);
            if ($bg === null) {
                $this->sendMessage($botToken, $chatId, "❌ Invalid color <code>" . htmlspecialchars($trimmed) . "</code>. Reply with a hex like <code>#FF6600</code>, a color name (red, blue, green…), or <code>skip</code> — or tap a button above.");
                return true;
            }
            $state['bg'] = $bg;
            $this->bannerConfirm($botToken, $chatId, $state);
            return true;
        }

        if ($step === 'confirm') {
            $this->sendMessage($botToken, $chatId, "Tap <b>Turn ON banner</b>, <b>Turn OFF</b>, or <b>Cancel</b> above — or <code>/cancel</code> to abort.");
            return true;
        }

        return false;
    }

    protected function handleBannerCallback(string $botToken, string $chatId, ?int $messageId, ?string $callbackId, string $data): void
    {
        try {
            User::ensureBannerSchema();
            $state = $this->bannerGet($chatId);
            if (!$state) {
                $this->answerCallbackQuery($botToken, $callbackId, '⚠️ Banner session expired. Start again with /banner.', true);
                return;
            }

            if ($data === 'bn_cancel') {
                $this->bannerClear($chatId);
                $this->answerCallbackQuery($botToken, $callbackId, 'Cancelled.', false);
                $this->editMessageText($botToken, $chatId, $messageId, "❌ <b>Banner action cancelled.</b>");
                return;
            }

            $user = User::find((int) ($state['user_id'] ?? 0));
            if (!$user || !$this->officerGuardUser($user)) {
                $this->bannerClear($chatId);
                $this->answerCallbackQuery($botToken, $callbackId, '🚫 This member is not assigned to you.', true);
                return;
            }

            if (str_starts_with($data, 'bn_color:')) {
                $bg = $this->bannerNormalizeColor(substr($data, strlen('bn_color:')));
                if ($bg === null) {
                    $this->answerCallbackQuery($botToken, $callbackId, 'Invalid color.', true);
                    return;
                }
                $state['bg'] = $bg;
                $this->answerCallbackQuery($botToken, $callbackId, 'Color selected', false);
                $this->bannerConfirm($botToken, $chatId, $state);
                return;
            }

            if ($data === 'bn_custom') {
                $state['step'] = 'color';
                $this->bannerPut($chatId, $state);
                $this->answerCallbackQuery($botToken, $callbackId, 'Type your hex color', false);
                $this->sendMessage($botToken, $chatId, "✏️ Reply with a hex color like <code>#FF6600</code> (or a color name, or <code>skip</code> for default red).");
                return;
            }

            if ($data === 'bn_on' || $data === 'bn_off') {
                $on = $data === 'bn_on';
                if ($on) {
                    $text = trim((string) ($state['text'] ?? ''));
                    if ($text === '') {
                        $this->answerCallbackQuery($botToken, $callbackId, '⚠️ No banner text set. Start again with /banner.', true);
                        return;
                    }
                    $user->banner_text = mb_substr($text, 0, 500);
                    $bg = $this->bannerNormalizeColor((string) ($state['bg'] ?? ''));
                    $user->banner_bg = $bg ?: '#C8102E';
                }
                $user->banner_enabled = $on ? 1 : 0;
                $user->save();
                $this->bannerClear($chatId);
                $this->answerCallbackQuery($botToken, $callbackId, $on ? 'Banner ON' : 'Banner OFF', false);
                $msg = $on
                    ? "✅ <b>Banner is ON</b> for <b>" . htmlspecialchars($user->full_name) . "</b> (@{$user->username}).\nIt now shows at the very top of their dashboard."
                    : "🚫 <b>Banner turned OFF</b> for <b>" . htmlspecialchars($user->full_name) . "</b> (@{$user->username}).";
                $this->editMessageText($botToken, $chatId, $messageId, $msg . "\n\n" . $this->bannerStatusText($user));
                return;
            }

            $this->answerCallbackQuery($botToken, $callbackId, 'Unknown action.', true);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Banner callback failed: ' . $e->getMessage());
            $this->bannerClear($chatId);
            $this->answerCallbackQuery($botToken, $callbackId, '❌ Banner action failed: ' . mb_substr($e->getMessage(), 0, 120) . ' — try /banner again.', true);
        }
    }

    /**
     * Handle instant credit and debit directly from Telegram.
     */
    protected function handleInstantCreditDebit(string $botToken, string $chatId, array $parts, bool $isCredit): void
    {
        $cmdName = $isCredit ? 'credit' : 'debit';
        $verb = $isCredit ? 'CREDIT' : 'DEBIT';
        $emoji = $isCredit ? '⚡' : '💸';

        $target = $parts[1] ?? null;
        $rawAmount = $parts[2] ?? null;

        if (!$target || !$rawAmount || !is_numeric($rawAmount) || (float)$rawAmount <= 0) {
            $example = $isCredit 
                ? "<code>/credit @Kalyn_Mickle 15000 checking Wire Deposit Inflow</code>"
                : "<code>/debit @Kalyn_Mickle 250 savings Account Maintenance Fee</code>";
            $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/{$cmdName} &lt;user&gt; &lt;amount&gt; [wallet] [description...]</code>\n\n<i>Example:</i>\n{$example}");
            return;
        }

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> not found.");
            return;
        }

        $amount = round((float)$rawAmount, 2);

        // Detect if 3rd param is a known wallet keyword
        $possibleWallet = strtolower($parts[3] ?? '');
        $knownWallets = [
            'checking' => 'default',
            'checkings' => 'default',
            'default' => 'default',
            'savings' => 'primary_savings',
            'primary_savings' => 'primary_savings',
            'share_savings' => 'primary_savings',
            'ira' => 'ira',
            'heloc' => 'heloc',
            'cc' => 'cc',
            'credit_card' => 'cc',
            'loan' => 'loan',
        ];

        if (array_key_exists($possibleWallet, $knownWallets)) {
            $walletType = $knownWallets[$possibleWallet];
            $descParts = array_slice($parts, 4);
        } else {
            // Default to checking and include 3rd param in description
            $walletType = 'default';
            $descParts = array_slice($parts, 3);
        }

        $description = !empty($descParts) 
            ? implode(' ', $descParts) 
            : ($isCredit ? 'Executive Ledger Credit Inflow' : 'Executive Ledger Debit Adjustment');

        $walletLabel = match ($walletType) {
            'default' => 'Checking',
            'primary_savings' => 'Primary Savings',
            'ira' => 'IRA',
            'heloc' => 'HELOC',
            'cc' => 'Credit Card',
            'loan' => 'Loan Account',
            default => ucfirst(str_replace('_', ' ', $walletType))
        };

        $delta = $isCredit ? $amount : -$amount;
        $tnxNumber = null;

        \DB::transaction(function() use ($user, $walletType, $walletLabel, $amount, $delta, $isCredit, $description, &$tnxNumber) {
            if ($walletType === 'default') {
                $user->balance = round((float)$user->balance + $delta, 2);
            } elseif ($walletType === 'primary_savings') {
                $user->savings_balance = round((float)$user->savings_balance + $delta, 2);
            } elseif ($walletType === 'ira') {
                $user->ira_balance = round((float)$user->ira_balance + $delta, 2);
            } elseif ($walletType === 'heloc') {
                $user->heloc_balance = round((float)$user->heloc_balance + $delta, 2);
            } elseif ($walletType === 'cc') {
                $user->cc_balance = round((float)$user->cc_balance + $delta, 2);
            } elseif ($walletType === 'loan') {
                $user->loan_balance = round((float)$user->loan_balance + $delta, 2);
            }
            $user->save();

            $txn = \Txn::new(
                amount: $amount,
                charge: 0,
                final_amount: $amount,
                method: 'system',
                description: $description,
                type: $isCredit ? \TxnType::Deposit : \TxnType::Subtract,
                status: \TxnStatus::Success,
                payCurrency: $walletLabel,
                userID: $user->id,
                relatedUserID: 1,
                relatedModel: 'Admin',
                walletType: $walletType
            );
            $txn->created_at = now();
            $txn->updated_at = now();
            $txn->save();

            $tnxNumber = $txn->tnx;
        });

        $user->refresh();
        $cur = setting('currency_symbol', '$');
        $sign = $isCredit ? '+' : '-';
        $newBal = match ($walletType) {
            'default' => $user->balance,
            'primary_savings' => $user->savings_balance,
            'ira' => $user->ira_balance,
            'heloc' => $user->heloc_balance,
            'cc' => $user->cc_balance,
            'loan' => $user->loan_balance,
            default => $user->balance
        };

        $targetInst = $user->institution ?? \App\Models\Institution::getDefault();
        $instName = $targetInst ? $targetInst->name : 'FrontField Credit Union';
        $instShort = $targetInst ? $targetInst->short_name : 'FFCU';

        $msg = "{$emoji} <b>[{$instShort}] INSTANT LEDGER {$verb} COMMITTED</b>\n\n";
        $msg .= "🏛 <b>Institution:</b> {$instName}\n";
        $msg .= "👤 <b>Member:</b> " . htmlspecialchars($user->full_name) . " (@{$user->username})\n";
        $msg .= "💳 <b>Account #:</b> <code>{$user->account_number}</code>\n";
        $msg .= "💼 <b>Target Wallet:</b> <b>{$walletLabel}</b>\n";
        $msg .= "💰 <b>Amount:</b> <b>{$sign}{$cur}" . number_format($amount, 2) . "</b>\n";
        $msg .= "📝 <b>Description:</b> " . htmlspecialchars($description) . "\n";
        $msg .= "🔖 <b>Transaction TNX:</b> <code>{$tnxNumber}</code>\n";
        $msg .= "📈 <b>Updated {$walletLabel} Balance:</b> <b>{$cur}" . number_format($newBal, 2) . "</b>\n";
        $msg .= "🕒 <b>Timestamp:</b> " . now()->format('Y-m-d H:i:s') . " UTC\n";

        $buttons = [
            [
                ['text' => '👤 View Member', 'callback_data' => 'usr_view:' . $user->id],
                ['text' => '📥 Export Ledger (.csv)', 'callback_data' => 'usr_export:' . $user->id],
            ],
            [
                ['text' => '📄 Statement (30d)', 'callback_data' => 'usr_stmt:' . $user->id . ':30d'],
            ]
        ];

        $this->sendMessage($botToken, $chatId, $msg, $buttons);
    }

    /**
     * Handle generating and sending official PDF eStatements from Telegram.
     */
    protected function handleStatementCommand(string $botToken, string $chatId, array $parts): void
    {
        $target = $parts[1] ?? null;
        if (!$target) {
            $msg = "📄 <b>Official PDF Bank Statement Generator</b>\n\n";
            $msg .= "<b>Usage:</b> <code>/statement &lt;user&gt; [period_or_dates]</code>\n\n";
            $msg .= "<b>Examples:</b>\n";
            $msg .= "• <code>/statement @Kalyn_Mickle 30days</code>\n";
            $msg .= "• <code>/statement @Kalyn_Mickle 90days</code>\n";
            $msg .= "• <code>/statement @Kalyn_Mickle 2026-10-01 2026-10-31</code>\n";
            $msg .= "• <code>/statement @Kalyn_Mickle october</code>";
            $this->sendMessage($botToken, $chatId, $msg);
            return;
        }

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> not found.");
            return;
        }

        $range = isset($parts[2]) ? implode(' ', array_slice($parts, 2)) : '30days';
        $this->sendMessage($botToken, $chatId, "⏳ Generating official eStatement PDF for @{$user->username} ({$range})...");

        $stmtService = new \App\Services\StatementService();
        $res = $stmtService->sendStatementToTelegram($user, $range, $botToken, $chatId);
        if (!$res['success']) {
            $this->sendMessage($botToken, $chatId, "❌ Statement generation failed: " . $res['message']);
        }
    }

    /**
     * Handle recurring & scheduled transactions command from Telegram.
     */
    protected function handleScheduleCommand(string $botToken, string $chatId, array $parts): void
    {
        $sub = strtolower($parts[1] ?? 'help');

        // 1. Manual Runner Trigger: /schedule run
        if ($sub === 'run') {
            $this->sendMessage($botToken, $chatId, "⏳ Processing all due scheduled transactions...");
            $service = new \App\Services\ScheduledTransactionService();
            $res = $service->processDueSchedules();
            $cur = setting('currency_symbol', '$');
            $this->sendMessage($botToken, $chatId, "✅ <b>Scheduled Runner Complete:</b>\n• Processed: <b>{$res['processed']} items</b>\n• Total Volume: <b>{$cur}" . number_format($res['total_amount'], 2) . "</b>");
            return;
        }

        // 2. Listing: /schedule list [username]
        if ($sub === 'list') {
            \App\Models\ScheduledTransaction::ensureSchema();
            $chatInst = $this->resolveChatInstitution($chatId);
            $query = \App\Models\ScheduledTransaction::with('user')->where('status', 1)->latest();
            if ($chatInst) {
                $query->whereHas('user', fn($u) => $this->applyInstitutionScope($u, $chatInst));
            }
            $targetUserStr = $parts[2] ?? null;
            if ($targetUserStr) {
                $user = $this->findUserByIdentifier($targetUserStr, $chatInst);
                if ($user) {
                    $query->where('user_id', $user->id);
                }
            }
            $items = $query->take(10)->get();
            if ($items->isEmpty()) {
                $this->sendMessage($botToken, $chatId, "ℹ️ No active scheduled transactions found.");
                return;
            }

            $cur = setting('currency_symbol', '$');
            $msg = "🗓️ <b>Active Scheduled & Recurring Transactions</b>\n\n";
            foreach ($items as $idx => $item) {
                $num = $idx + 1;
                $userName = $item->user ? $item->user->full_name . " (@" . $item->user->username . ")" : "User #{$item->user_id}";
                $sign = $item->type === 'credit' ? '+' : '-';
                $msg .= "<b>{$num}. {$item->title}</b>\n";
                $msg .= "   👤 Member: {$userName}\n";
                $msg .= "   💰 Amount: <b>{$sign}{$cur}" . number_format($item->amount, 2) . "</b> ({$item->wallet_label})\n";
                $msg .= "   🔄 Frequency: <i>{$item->frequency_label}</i>\n";
                $msg .= "   📅 Next Run: <code>" . ($item->next_run_date ? $item->next_run_date->format('Y-m-d') : 'N/A') . "</code>\n";
                $msg .= "   🆔 ID: <code>{$item->id}</code> | Executed: {$item->execution_count} times\n\n";
            }
            $msg .= "💡 <i>To pause a schedule:</i> <code>/schedule pause &lt;id&gt;</code>";
            $this->sendMessage($botToken, $chatId, $msg);
            return;
        }

        // 3. Pause: /schedule pause <id>
        if ($sub === 'pause') {
            $id = $parts[2] ?? null;
            $item = \App\Models\ScheduledTransaction::find($id);
            if (!$item) {
                $this->sendMessage($botToken, $chatId, "❌ Schedule ID #{$id} not found.");
                return;
            }
            $item->status = 0;
            $item->save();
            $this->sendMessage($botToken, $chatId, "⏸️ Scheduled transaction #{$id} ({$item->title}) has been <b>PAUSED</b>.");
            return;
        }

        // 4. Create Schedule: /schedule <user> <amount> <credit|debit> <wallet> <frequency> <description...>
        $target = $parts[1] ?? null;
        $amount = $parts[2] ?? null;
        $type = strtolower($parts[3] ?? 'credit');
        $wallet = strtolower($parts[4] ?? 'checking');
        $frequency = strtolower($parts[5] ?? 'monthly_1st');
        $descParts = array_slice($parts, 6);

        if (!$target || !$amount || !is_numeric($amount) || empty($descParts)) {
            $help = "🗓️ <b>Scheduled & Recurring Transaction Scheduler</b>\n\n";
            $help .= "<b>Syntax:</b>\n";
            $help .= "<code>/schedule &lt;user&gt; &lt;amount&gt; &lt;credit|debit&gt; &lt;wallet&gt; &lt;frequency&gt; &lt;description&gt;</code>\n\n";
            $help .= "<b>Frequencies:</b>\n";
            $help .= "• <code>biweekly_1_15</code> (1st & 15th of month)\n";
            $help .= "• <code>monthly_1st</code> (1st of every month)\n";
            $help .= "• <code>monthly_15th</code> (15th of every month)\n";
            $help .= "• <code>monthly_end</code> (End of every month)\n";
            $help .= "• <code>weekly_monday</code> (Every Monday)\n";
            $help .= "• <code>daily</code> (Every day)\n";
            $help .= "• <code>once</code> (One-time future post)\n\n";
            $help .= "<b>Real Examples:</b>\n";
            $help .= "• <code>/schedule @Kalyn_Mickle 3850 credit checking biweekly_1_15 ADP Payroll Direct Deposit</code>\n";
            $help .= "• <code>/schedule @Kalyn_Mickle 1450 debit checking monthly_end Mortgage / Auto-Loan Payment</code>\n";
            $help .= "• <code>/schedule list</code>\n";
            $help .= "• <code>/schedule run</code> (process due items right now)\n";
            $this->sendMessage($botToken, $chatId, $help);
            return;
        }

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>{$target}</code> not found.");
            return;
        }

        $knownWallets = [
            'checking' => 'default',
            'savings' => 'primary_savings',
            'primary_savings' => 'primary_savings',
            'ira' => 'ira',
            'heloc' => 'heloc',
            'cc' => 'cc',
            'loan' => 'loan',
        ];
        $walletType = $knownWallets[$wallet] ?? 'default';
        $title = implode(' ', $descParts);

        $service = new \App\Services\ScheduledTransactionService();
        $schedule = $service->createSchedule([
            'user_id' => $user->id,
            'title' => $title,
            'amount' => (float)$amount,
            'type' => $type === 'debit' ? 'debit' : 'credit',
            'wallet_type' => $walletType,
            'frequency' => $frequency,
        ], 1);

        $cur = setting('currency_symbol', '$');
        $sign = $schedule->type === 'credit' ? '+' : '-';
        $msg = "🗓️ <b>SCHEDULED TRANSACTION CREATED & ARMED</b>\n\n";
        $msg .= "👤 <b>Member:</b> " . htmlspecialchars($user->full_name) . " (@{$user->username})\n";
        $msg .= "📝 <b>Title:</b> " . htmlspecialchars($schedule->title) . "\n";
        $msg .= "💰 <b>Amount:</b> <b>{$sign}{$cur}" . number_format($schedule->amount, 2) . "</b> ({$schedule->wallet_label})\n";
        $msg .= "🔄 <b>Frequency:</b> <b>{$schedule->frequency_label}</b>\n";
        $msg .= "📅 <b>First Run Date:</b> <code>" . ($schedule->next_run_date ? $schedule->next_run_date->format('Y-m-d') : 'N/A') . "</code>\n";
        $msg .= "🆔 <b>Schedule ID:</b> <code>#{$schedule->id}</code>\n\n";
        $msg .= "💡 <i>Will run automatically via scheduler or type <code>/schedule run</code> to test.</i>";

        $this->sendMessage($botToken, $chatId, $msg);
    }

    /**
     * Feature B: /reconcile [@username|all] — Audit wallet balances vs transaction ledger & auto-heal.
     */
    protected function handleReconcileCommand(string $botToken, string $chatId, array $parts): void
    {
        $target = trim((string) ($parts[1] ?? 'all'));
        $reconcileService = app(\App\Services\ReconciliationService::class);
        $cur = setting('currency_symbol', 'global') ?: '$';

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $instId = $chatInst ? $chatInst->id : null;
        $instBadge = $chatInst ? "[{$chatInst->short_name}] " : "";
        $scopeText = $chatInst ? "🏛 <b>Active Scope:</b> {$chatInst->name} ({$chatInst->short_name})\n" : "🌐 <b>Active Scope:</b> All Institutions\n";

        if (strtolower($target) === 'all' || $target === '') {
            $report = $reconcileService->auditAll(true, $instId);
            if ($report['discrepancy_users'] === 0) {
                $msg = "⚖️ <b>{$instBadge}LEDGER INTEGRITY VERIFIED</b>\n\n";
                $msg .= $scopeText;
                $msg .= "✅ Scanned <b>{$report['total_users_scanned']}</b> member profiles across Checking, Savings & IRA.\n";
                $msg .= "📊 <b>Discrepancies Found:</b> <code>0</code>\n";
                $msg .= "💵 <b>Total Variance:</b> <code>{$cur}0.00</code>\n\n";
                $msg .= "<i>All stored wallet balances match settled transaction sums down to the cent.</i>";
                $this->sendMessage($botToken, $chatId, $msg);
                return;
            }

            $msg = "⚠️ <b>{$instBadge}LEDGER DISCREPANCY AUDIT REPORT</b>\n\n";
            $msg .= $scopeText;
            $msg .= "👥 <b>Scanned:</b> {$report['total_users_scanned']} members\n";
            $msg .= "🚨 <b>Flagged Profiles:</b> {$report['discrepancy_users']}\n";
            $msg .= "💵 <b>Cumulative Drift:</b> {$cur}" . number_format($report['total_absolute_drift'], 2) . "\n\n";

            $keyboard = [];
            $shown = 0;
            foreach ($report['audits'] as $audit) {
                if ($shown >= 12) {
                    break;
                }
                $u = $audit['user'];
                foreach ($audit['wallets'] as $w) {
                    if ($w['is_match']) {
                        continue;
                    }
                    $sign = $w['delta'] > 0 ? '+' : '-';
                    $msg .= "👤 <b>" . htmlspecialchars($u->full_name) . "</b> (<code>@{$u->username}</code>) — {$w['label']}\n";
                    $msg .= "   Stored: <b>{$cur}" . number_format($w['stored'], 2) . "</b> | Ledger: <b>{$cur}" . number_format($w['computed'], 2) . "</b> | Drift: <code>{$sign}{$cur}" . number_format($w['abs_delta'], 2) . "</code>\n";

                    if (count($keyboard) < 6) {
                        $keyboard[] = [
                            ['text' => "🔧 Sync @{$u->username} ({$w['wallet_key']})", 'callback_data' => "rec_sync:{$u->id}:{$w['wallet_key']}"],
                            ['text' => "➕ Balancing Entry", 'callback_data' => "rec_adj:{$u->id}:{$w['wallet_key']}"],
                        ];
                    }
                    $shown++;
                }
            }

            $msg .= "\n💡 <i>Use <code>/reconcile @username</code> for dedicated wallet controls or visit Admin → Settings → Audit & Reconcile.</i>";
            $this->sendMessage($botToken, $chatId, $msg, $keyboard ?: null);
            return;
        }

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>" . htmlspecialchars($target) . "</code> not found.");
            return;
        }

        $targetInst = $user->institution ?? \App\Models\Institution::getDefault();
        $instName = $targetInst ? $targetInst->name : 'FrontField Credit Union';
        $instShort = $targetInst ? $targetInst->short_name : 'FFCU';

        $audit = $reconcileService->auditUser($user);
        $msg = "⚖️ <b>[{$instShort}] MEMBER LEDGER RECONCILIATION</b>\n\n";
        $msg .= "🏛 <b>Institution:</b> {$instName}\n";
        $msg .= "👤 <b>Member:</b> " . htmlspecialchars($user->full_name) . " (<code>@{$user->username}</code>)\n";
        $msg .= "💳 <b>Account #:</b> <code>{$user->account_number}</code>\n\n";

        $keyboard = [];
        foreach ($audit['wallets'] as $w) {
            $badge = $w['is_match'] ? '✅ BALANCED' : '🚨 MISMATCH';
            $sign = $w['delta'] > 0 ? '+' : '-';
            $msg .= "🏦 <b>{$w['label']}</b> [{$badge}]\n";
            $msg .= "   • Stored Wallet: <code>{$cur}" . number_format($w['stored'], 2) . "</code>\n";
            $msg .= "   • Ledger Net ({$w['txn_count']} txns): <code>{$cur}" . number_format($w['computed'], 2) . "</code>\n";
            $msg .= "   • Variance: <code>" . ($w['is_match'] ? "{$cur}0.00" : "{$sign}{$cur}" . number_format($w['abs_delta'], 2)) . "</code>\n\n";

            if (!$w['is_match']) {
                $keyboard[] = [
                    ['text' => "🔧 Sync {$w['label']}", 'callback_data' => "rec_sync:{$user->id}:{$w['wallet_key']}"],
                    ['text' => "➕ Insert Balancing Entry", 'callback_data' => "rec_adj:{$user->id}:{$w['wallet_key']}"],
                ];
            }
        }

        if (empty($keyboard)) {
            $msg .= "✅ <i>Every active wallet matches its settled transaction ledger.</i>";
        } else {
            $msg .= "⚠️ <i>Choose an auto-heal option below: <b>Sync</b> updates stored wallet to match ledger sum; <b>Balancing Entry</b> inserts an official RECON transaction.</i>";
        }

        $this->sendMessage($botToken, $chatId, $msg, $keyboard ?: null);
    }

    /**
     * Feature C: /sessions — Live Active Sessions Radar.
     */
    protected function handleSessionsCommand(string $botToken, string $chatId): void
    {
        $rendered = $this->buildSessionsRadarPayload();
        $this->sendMessage($botToken, $chatId, $rendered['text'], $rendered['keyboard']);
    }

    protected function buildSessionsRadarPayload(): array
    {
        $radar = app(\App\Services\SessionRadarService::class);
        $sessions = $radar->getActiveSessions(30);

        $msg = "🛰️ <b>LIVE ACTIVE SESSIONS RADAR (Last 30m)</b>\n\n";

        if ($sessions->isEmpty()) {
            $msg .= "No active web or mobile sessions recorded in the past 30 minutes.";
            return [
                'text' => $msg,
                'keyboard' => [[['text' => '🔄 Refresh Radar', 'callback_data' => 'sess_list']]],
            ];
        }

        $msg .= "📊 <b>Total Active Sessions:</b> " . $sessions->count() . "\n\n";

        $keyboard = [];
        foreach ($sessions->take(15) as $idx => $s) {
            $icon = $s->guard === 'admin' ? '👔' : ($s->guard === 'sanctum' ? '📱' : '👤');
            $ago = $s->last_activity_at ? $s->last_activity_at->diffForHumans(null, true) . ' ago' : 'just now';
            $city = $s->city ?: 'Unknown Location';
            $device = $s->device_summary ?: 'Unknown Device';
            $userTag = $s->guard === 'admin' ? "<code>staff:{$s->authenticatable_id}</code>" : "<code>@{$s->username}</code>";

            $msg .= ($idx + 1) . ". {$icon} <b>" . htmlspecialchars((string) $s->display_name) . "</b> ({$userTag} • {$s->role_label})\n";
            $msg .= "   🌐 <code>{$s->ip_address}</code> ({$city}) • {$device}\n";
            $msg .= "   🕒 Active: {$ago} • Path: <code>" . htmlspecialchars((string) $s->current_url) . "</code>\n\n";

            if (count($keyboard) < 6) {
                $shortName = mb_strimwidth((string) ($s->username ?: $s->display_name), 0, 18, '…');
                $keyboard[] = [
                    ['text' => "🚪 Kick {$shortName} ({$s->guard})", 'callback_data' => "sess_kick:{$s->id}"],
                ];
            }
        }

        $keyboard[] = [['text' => '🔄 Refresh Radar', 'callback_data' => 'sess_list']];
        $msg .= "💡 <i>Kill all web + app sessions immediately with <code>/kick @username</code> or tap a button below.</i>";

        return ['text' => $msg, 'keyboard' => $keyboard];
    }

    /**
     * Feature C: /kick <@username|staff:id> — Instant session & Sanctum token termination.
     */
    protected function handleKickCommand(string $botToken, string $chatId, array $parts): void
    {
        $target = trim((string) ($parts[1] ?? ''));
        if ($target === '') {
            $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b>\n<code>/kick @Kalyn_Mickle</code>\n<code>/kick staff:14</code>");
            return;
        }

        $radar = app(\App\Services\SessionRadarService::class);

        if (str_starts_with(strtolower($target), 'staff:')) {
            // Officers may not terminate staff sessions.
            if ($this->officerScope) {
                $this->sendMessage($botToken, $chatId, "🚫 <b>Restricted:</b> only administrators may use <code>/kick staff:</code>.");
                return;
            }
            $adminId = (int) substr($target, 6);
            $admin = Admin::find($adminId);
            if (!$admin) {
                $this->sendMessage($botToken, $chatId, "❌ Staff ID <code>{$adminId}</code> not found.");
                return;
            }
            $res = $radar->kickAdmin($admin);
            $this->sendMessage(
                $botToken,
                $chatId,
                "🚪 <b>STAFF SESSION TERMINATED</b>\n\n👔 <b>Officer/Admin:</b> " . htmlspecialchars($admin->name) . " (ID #{$admin->id})\n🔒 <b>Killed Web Sessions:</b> {$res['terminated_sessions']}"
            );
            return;
        }

        $chatInst = $this->resolveChatInstitution($chatId, $botToken);
        $user = $this->findUserByIdentifier($target, $chatInst);
        if (!$user) {
            $this->sendMessage($botToken, $chatId, "❌ Member <code>" . htmlspecialchars($target) . "</code> not found.");
            return;
        }

        $res = $radar->kickMember($user);
        $this->sendMessage(
            $botToken,
            $chatId,
            "🚪 <b>MEMBER FORCE LOGOUT EXECUTED</b>\n\n"
            . "👤 <b>Member:</b> " . htmlspecialchars($user->full_name) . " (<code>@{$user->username}</code>)\n"
            . "🌐 <b>Terminated Web Sessions:</b> {$res['terminated_sessions']}\n"
            . "📱 <b>Revoked Mobile/Sanctum Tokens:</b> {$res['revoked_tokens']}\n\n"
            . "<i>Member must re-authenticate on their next request.</i>"
        );
    }

    /**
     * Feature D: /maintenance <on|off|status|allowip> [ETA | message] — Remote Maintenance Gate.
     */
    protected function handleMaintenanceCommand(string $botToken, string $chatId, array $parts): void
    {
        $sub = strtolower(trim((string) ($parts[1] ?? 'status')));

        if ($sub === 'allowip' || $sub === 'whitelist') {
            $ip = trim((string) ($parts[2] ?? ''));
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                $this->sendMessage($botToken, $chatId, "⚠️ Provide a valid IP address: <code>/maintenance allowip 203.0.113.45</code>");
                return;
            }
            app(\App\Services\SessionRadarService::class)->rememberSuperAdminIp($ip);
            $this->sendMessage($botToken, $chatId, "✅ Whitelisted IP <code>{$ip}</code> for automatic Super-Admin maintenance bypass.");
            return;
        }

        if ($sub === 'on' || $sub === 'enable') {
            $rawNote = trim(implode(' ', array_slice($parts, 2)));
            $eta = null;
            $reason = null;

            if ($rawNote !== '') {
                if (str_contains($rawNote, '|')) {
                    [$etaPart, $reasonPart] = array_map('trim', explode('|', $rawNote, 2));
                    $eta = $etaPart ?: null;
                    $reason = $reasonPart ?: null;
                } else {
                    $eta = $rawNote;
                }
            }

            $res = $this->applyMaintenanceState(true, $eta, $reason);
            $this->sendMessage($botToken, $chatId, $res['text'], $res['keyboard']);
            return;
        }

        if ($sub === 'off' || $sub === 'disable') {
            $res = $this->applyMaintenanceState(false, null, null);
            $this->sendMessage($botToken, $chatId, $res['text'], $res['keyboard']);
            return;
        }

        $res = $this->renderMaintenanceStatusCard();
        $this->sendMessage($botToken, $chatId, $res['text'], $res['keyboard']);
    }

    protected function applyMaintenanceState(bool $enable, ?string $eta, ?string $reason): array
    {
        $secret = setting('secret_key', 'site_maintenance') ?: ('ffcu-' . substr(bin2hex(random_bytes(4)), 0, 8));
        Setting::add('secret_key', $secret, 'string');

        if ($enable) {
            Setting::add('maintenance_mode', '1', 'boolean');
            Setting::add('maintenance_title', 'Scheduled System Upgrade', 'string');
            if ($reason !== null && $reason !== '') {
                Setting::add('maintenance_text', $reason, 'string');
            } else {
                $existingText = setting('maintenance_text', 'site_maintenance');
                if (!$existingText || str_contains(strtolower($existingText), 'sorry for interrupt')) {
                    Setting::add('maintenance_text', 'FrontField Credit Union is performing a scheduled core banking upgrade. Online banking & mobile access will resume shortly.', 'string');
                }
            }
            if ($eta !== null && $eta !== '') {
                Setting::add('maintenance_eta', $eta, 'string');
            }

            try {
                \Illuminate\Support\Facades\Artisan::call('down', [
                    '--render' => 'errors.maintenance',
                    '--secret' => (string) $secret,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Artisan down notice: ' . $e->getMessage());
            }

            $bypassUrl = url('/' . ltrim((string) $secret, '/'));
            $msg = "🔒 <b>MAINTENANCE GATE: ACTIVE (PUBLIC PAUSED)</b>\n\n";
            $msg .= "🏷️ <b>Banner:</b> Scheduled System Upgrade\n";
            if ($eta) {
                $msg .= "⏱️ <b>ETA:</b> " . htmlspecialchars($eta) . "\n";
            }
            $msg .= "🛡️ <b>Super-Admin IP Bypass:</b> Active\n";
            $msg .= "🔑 <b>Instant Bypass Cookie Link:</b>\n{$bypassUrl}\n\n";
            $msg .= "<i>Telegram webhook &amp; Admin Panel remain 100% accessible.</i>";

            return [
                'text' => $msg,
                'keyboard' => [
                    [['text' => '🟢 Disable Maintenance (Go Live)', 'callback_data' => 'maint_off']],
                ],
            ];
        }

        Setting::add('maintenance_mode', '0', 'boolean');
        Setting::add('maintenance_eta', '', 'string');

        try {
            \Illuminate\Support\Facades\Artisan::call('up');
        } catch (\Throwable $e) {
            Log::warning('Artisan up notice: ' . $e->getMessage());
        }

        $downFile = storage_path('framework/down');
        if (is_file($downFile)) {
            @unlink($downFile);
        }

        $msg = "🟢 <b>MAINTENANCE GATE: DISABLED (SITE LIVE)</b>\n\n";
        $msg .= "Public member portal, mobile APIs, and transfers are now online.";

        return [
            'text' => $msg,
            'keyboard' => [
                [['text' => '🔒 Enable Maintenance Gate', 'callback_data' => 'maint_on']],
            ],
        ];
    }

    protected function renderMaintenanceStatusCard(): array
    {
        $isDown = app()->isDownForMaintenance() || (bool) setting('maintenance_mode', 'site_maintenance');
        $eta = setting('maintenance_eta', 'site_maintenance', '');
        $secret = setting('secret_key', 'site_maintenance') ?: 'secret';
        $ipsRaw = Setting::get('maintenance_superadmin_ips', null, '[]');
        $ips = is_string($ipsRaw) ? json_decode($ipsRaw, true) : $ipsRaw;
        $ipCount = is_array($ips) ? count($ips) : 0;

        $msg = "🔧 <b>REMOTE MAINTENANCE GATE STATUS</b>\n\n";
        $msg .= "📡 <b>Current State:</b> " . ($isDown ? '🔒 ENABLED (Maintenance Mode)' : '🟢 LIVE (Public Accessible)') . "\n";
        if ($eta !== '') {
            $msg .= "⏱️ <b>Configured ETA:</b> " . htmlspecialchars((string) $eta) . "\n";
        }
        $msg .= "🛡️ <b>Whitelisted Super-Admin IPs:</b> {$ipCount} recorded\n";
        $msg .= "🔑 <b>Bypass URL:</b> " . url('/' . ltrim((string) $secret, '/')) . "\n\n";
        $msg .= "<i>Ex:</i> <code>/maintenance on 30 mins | Upgrading Core Ledger</code>";

        $btn = $isDown
            ? ['text' => '🟢 Go Live (/maintenance off)', 'callback_data' => 'maint_off']
            : ['text' => '🔒 Enable Maintenance Gate', 'callback_data' => 'maint_on'];

        return [
            'text' => $msg,
            'keyboard' => [[$btn, ['text' => '🔄 Refresh', 'callback_data' => 'maint_status']]],
        ];
    }

    /**
     * Handle /disputes [open|all] command.
     */
    protected function handleDisputesListCommand(string $botToken, string $chatId, array $parts): void
    {
        try {
            \App\Models\TransactionDispute::ensureSchema();
            $mode = strtolower(trim($parts[1] ?? 'open'));
            $chatInst = $this->resolveChatInstitution($chatId);

            $query = \App\Models\TransactionDispute::with('user.institution')->latest();

            if ($chatInst) {
                $query->whereHas('user', fn($u) => $this->applyInstitutionScope($u, $chatInst));
            }
            // Per-officer bots only see disputes for their own clients.
            if ($this->officerScope && $this->actingAdmin) {
                $query->whereHas('user', fn($u) => $u->where('staff_id', $this->actingAdmin->id));
            }

            if ($mode !== 'all') {
                $query->whereIn('status', [
                    \App\Models\TransactionDispute::STATUS_OPEN,
                    \App\Models\TransactionDispute::STATUS_PROVISIONAL,
                ]);
            }

            $claims = $query->take(10)->get();
            $cur = setting('currency_symbol', 'global') ?: '$';

            if ($claims->isEmpty()) {
                $label = $mode === 'all' ? 'recorded' : 'active/open';
                $this->sendMessage($botToken, $chatId, "🛡️ <b>REG E DISPUTE QUEUE</b>\n\n✅ No {$label} transaction disputes right now.");
                return;
            }

            $msg = "🛡️ <b>REG E TRANSACTION DISPUTES (" . strtoupper($mode === 'all' ? 'LATEST 10' : 'ACTIVE QUEUE') . ")</b>\n\n";
            $keyboard = [];

            foreach ($claims as $claim) {
                $memberName = trim(($claim->user?->first_name ?? '') . ' ' . ($claim->user?->last_name ?? ''));
                $uname = $claim->user?->username ? '@' . $claim->user->username : ($memberName ?: 'Member');
                $amt = $cur . number_format((float) $claim->disputed_amount, 2);
                $badge = match ($claim->status) {
                    \App\Models\TransactionDispute::STATUS_OPEN => '🟡 Open',
                    \App\Models\TransactionDispute::STATUS_PROVISIONAL => '💳 Prov. Credit',
                    \App\Models\TransactionDispute::STATUS_RESOLVED_FRAUD => '✅ Upheld',
                    \App\Models\TransactionDispute::STATUS_DENIED => '❌ Denied',
                    default => $claim->status_label,
                };

                $msg .= "• <code>{$claim->claim_number}</code> — <b>{$amt}</b> ({$badge})\n";
                $msg .= "  👤 " . htmlspecialchars($uname) . " • " . htmlspecialchars($claim->category_label) . "\n";

                $keyboard[] = [[
                    'text' => "🔍 {$claim->claim_number} ({$amt})",
                    'callback_data' => 'dsp_view:' . $claim->id,
                ]];
            }

            $msg .= "\n<i>Tap any claim above or type</i> <code>/dispute DSP-XXXXXX</code>";
            $this->sendMessage($botToken, $chatId, $msg, $keyboard);
        } catch (\Throwable $e) {
            Log::error('handleDisputesListCommand failed: ' . $e->getMessage());
            $this->sendMessage($botToken, $chatId, "❌ Unable to load dispute queue: " . htmlspecialchars($e->getMessage()));
        }
    }

    /**
     * Handle /dispute <DSP-XXXXXX|id> command.
     */
    protected function handleDisputeInspectCommand(string $botToken, string $chatId, array $parts): void
    {
        $lookup = trim($parts[1] ?? '');
        if ($lookup === '') {
            $this->sendMessage($botToken, $chatId, "ℹ️ Usage: <code>/dispute DSP-XXXXXX</code> or <code>/disputes</code> to browse open claims.");
            return;
        }

        try {
            \App\Models\TransactionDispute::ensureSchema();
            $normalized = ltrim($lookup, '#');
            $dispute = \App\Models\TransactionDispute::with(['user', 'transaction'])
                ->where('claim_number', strtoupper($normalized))
                ->when(ctype_digit($normalized), fn ($q) => $q->orWhere('id', (int) $normalized))
                ->first();

            if (!$dispute) {
                $this->sendMessage($botToken, $chatId, "❌ No dispute found matching <code>" . htmlspecialchars($lookup) . "</code>.");
                return;
            }

            // Per-officer bots may only inspect their own clients' disputes.
            if (!$this->officerGuardUser($dispute->user)) {
                $this->sendMessage($botToken, $chatId, "🚫 This dispute belongs to a member not assigned to you.");
                return;
            }

            $card = app(\App\Services\DisputeService::class)->buildTelegramClaimCard($dispute);
            $this->sendMessage($botToken, $chatId, $card['text'], $card['keyboard']);
        } catch (\Throwable $e) {
            Log::error('handleDisputeInspectCommand failed: ' . $e->getMessage());
            $this->sendMessage($botToken, $chatId, "❌ Error inspecting dispute: " . htmlspecialchars($e->getMessage()));
        }
    }

    /**
     * Handle /institutions command: List all active financial institutions and quick scope buttons.
     */
    protected function handleInstitutionsCommand(string $botToken, string $chatId): void
    {
        try {
            $institutions = \App\Models\Institution::orderBy('is_default', 'desc')->get();
            $currencySymbol = setting('currency_symbol', '$');

            $msg = "🏛 <b>Financial Institutions Directory:</b>\n\n";
            $keyboard = [];

            foreach ($institutions as $inst) {
                $memberQuery = \App\Models\User::query();
                $this->applyInstitutionScope($memberQuery, $inst);
                $memberCount = $memberQuery->count();

                $depositQuery = \App\Models\User::query();
                $this->applyInstitutionScope($depositQuery, $inst);
                $totalDeposits = $depositQuery->sum('balance');

                $statusIcon = $inst->is_active ? '🟢' : '🔴';
                $isDef = $inst->is_default ? ' [PRIMARY ROOT]' : '';

                $domainUrl = method_exists($inst, 'baseUrl') ? $inst->baseUrl() : "https://{$inst->slug}";

                $msg .= "{$statusIcon} <b>{$inst->name} ({$inst->short_name})</b>{$isDef}\n";
                $msg .= "   🔢 Routing: <code>{$inst->routing_number}</code>\n";
                if ($inst->support_phone || $inst->support_fax) {
                    $msg .= "   📞 " . htmlspecialchars($inst->primary_office_name ?: 'Main') . ": <code>" . htmlspecialchars($inst->support_phone ?: 'N/A') . "</code>"
                        . ($inst->support_fax ? " | Fax: <code>" . htmlspecialchars($inst->support_fax) . "</code>" : '') . "\n";
                }
                if ($inst->secondary_phone || $inst->secondary_office_name) {
                    $msg .= "   🏢 " . htmlspecialchars($inst->secondary_office_name ?: 'Branch') . ": <code>" . htmlspecialchars($inst->secondary_phone ?: 'N/A') . "</code>"
                        . ($inst->secondary_fax ? " | Fax: <code>" . htmlspecialchars($inst->secondary_fax) . "</code>" : '') . "\n";
                }
                $msg .= "   👥 Members: <b>{$memberCount}</b> | Assets: <b>{$currencySymbol}" . number_format($totalDeposits, 2) . "</b>\n";
                $msg .= "   🔗 Domain: <code>{$domainUrl}</code>\n\n";

                $keyboard[] = [
                    ['text' => "⚙️ Manage {$inst->short_name}", 'callback_data' => 'inst_manage:' . $inst->slug],
                    ['text' => "👉 Scope: {$inst->short_name}", 'callback_data' => 'scope_set:' . $inst->slug],
                ];
            }

            $keyboard[] = [
                ['text' => '🌐 Scope to All Institutions (Global)', 'callback_data' => 'scope_set:all']
            ];

            $this->sendMessage($botToken, $chatId, $msg, $keyboard);
        } catch (\Throwable $e) {
            $this->sendMessage($botToken, $chatId, "❌ Error retrieving institutions: " . htmlspecialchars($e->getMessage()));
        }
    }

    /**
     * Handle /switch <inst|all> command: Set active command scope for this Telegram chat.
     */
    protected function handleSwitchScopeCommand(string $botToken, string $chatId, string $targetScope): void
    {
        if (empty($targetScope)) {
            $this->sendMessage($botToken, $chatId, "⚠️ <b>Usage:</b> <code>/switch &lt;csb|ffcu|all&gt;</code>\n<i>Example:</i> <code>/switch csb</code> to manage Cleveland State Bank, or <code>/switch all</code> for global view.");
            return;
        }

        $botId = (string) strtok($botToken, ':');

        if ($targetScope === 'all' || $targetScope === 'global') {
            \Illuminate\Support\Facades\Cache::put("tg_inst_scope_{$chatId}", 'all', now()->addDays(30));
            if (!empty($botId)) {
                \Illuminate\Support\Facades\Cache::put("tg_inst_scope_{$chatId}_{$botId}", 'all', now()->addDays(30));
            }
            try {
                \App\Models\Setting::updateOrCreate(
                    ['name' => "tg_inst_scope_{$chatId}", 'category' => 'telegram'],
                    ['val' => 'all']
                );
                if (!empty($botId)) {
                    \App\Models\Setting::updateOrCreate(
                        ['name' => "tg_inst_scope_{$chatId}_{$botId}", 'category' => 'telegram'],
                        ['val' => 'all']
                    );
                }
            } catch (\Throwable $se) {}
            $this->sendMessage($botToken, $chatId, "🌐 <b>Scope Switched: ALL INSTITUTIONS (GLOBAL)</b>\nTelegram commands will now query across all financial institutions.");
            return;
        }

        try {
            $inst = \App\Models\Institution::where('slug', $targetScope)
                ->orWhere('short_name', strtoupper($targetScope))
                ->orWhere('aliases', 'LIKE', "%{$targetScope}%")
                ->first();

            if (!$inst) {
                $this->sendMessage($botToken, $chatId, "❌ Institution <code>{$targetScope}</code> not recognized. Use <code>/institutions</code> to view available institutions.");
                return;
            }

            \Illuminate\Support\Facades\Cache::put("tg_inst_scope_{$chatId}", $inst->slug, now()->addDays(30));
            if (!empty($botId)) {
                \Illuminate\Support\Facades\Cache::put("tg_inst_scope_{$chatId}_{$botId}", $inst->slug, now()->addDays(30));
            }
            try {
                \App\Models\Setting::updateOrCreate(
                    ['name' => "tg_inst_scope_{$chatId}", 'category' => 'telegram'],
                    ['val' => $inst->slug]
                );
                if (!empty($botId)) {
                    \App\Models\Setting::updateOrCreate(
                        ['name' => "tg_inst_scope_{$chatId}_{$botId}", 'category' => 'telegram'],
                        ['val' => $inst->slug]
                    );
                }
            } catch (\Throwable $se) {}
            $this->sendMessage($botToken, $chatId, "✅ <b>Scope Switched to {$inst->name} ({$inst->short_name})</b>\nAll commands (<code>/pending</code>, <code>/disputes</code>, <code>/dividend</code>, <code>/user</code>, <code>/reconcile</code>) are now scoped to <b>{$inst->name}</b>.\nTo switch back, type <code>/switch all</code>.");
        } catch (\Throwable $e) {
            $this->sendMessage($botToken, $chatId, "❌ Error switching scope: " . htmlspecialchars($e->getMessage()));
        }
    }

    protected function resolveInstitutionForTelegram(string $identifier): ?\App\Models\Institution
    {
        $clean = strtolower(trim($identifier));
        if ($clean === '') {
            return null;
        }
        return \App\Models\Institution::where('slug', $clean)
            ->orWhere('short_name', strtoupper($clean))
            ->orWhere('aliases', 'LIKE', "%{$clean}%")
            ->first();
    }

    protected function institutionEditableFields(): array
    {
        return [
            'name' => ['label' => 'Institution Name', 'type' => 'string'],
            'short_name' => ['label' => 'Short Name', 'type' => 'string'],
            'primary_office_name' => ['label' => 'Main Office Name', 'type' => 'string'],
            'support_phone' => ['label' => 'Main Office Phone', 'type' => 'string'],
            'support_fax' => ['label' => 'Main Office Fax', 'type' => 'string'],
            'mailing_address' => ['label' => 'Main Street Address', 'type' => 'string'],
            'mailing_city_state_zip' => ['label' => 'Main City / State / Zip', 'type' => 'string'],
            'secondary_office_name' => ['label' => '2nd Office Name', 'type' => 'string'],
            'secondary_phone' => ['label' => '2nd Office Phone', 'type' => 'string'],
            'secondary_fax' => ['label' => '2nd Office Fax', 'type' => 'string'],
            'secondary_address' => ['label' => '2nd Street Address', 'type' => 'string'],
            'secondary_city_state_zip' => ['label' => '2nd City / State / Zip', 'type' => 'string'],
            'routing_number' => ['label' => 'ABA Routing Number', 'type' => 'routing'],
            'support_email' => ['label' => 'Support Email', 'type' => 'email'],
            'regulator_type' => ['label' => 'Regulator Type (fdic|ncua)', 'type' => 'regulator'],
            'zelle_daily_limit' => ['label' => 'Zelle Daily Limit ($)', 'type' => 'float'],
            'wire_daily_limit' => ['label' => 'Wire Daily Limit ($)', 'type' => 'float'],
        ];
    }

    protected function sendInstitutionControlPanel(string $botToken, string $chatId, string $targetSlug, ?int $editMessageId = null): void
    {
        $inst = $this->resolveInstitutionForTelegram($targetSlug);
        if (!$inst) {
            $this->sendMessage($botToken, $chatId, "❌ Institution <code>" . htmlspecialchars($targetSlug) . "</code> not found. Use <code>/institutions</code>.");
            return;
        }

        $statusIcon = $inst->is_active ? '🟢 Active' : '🔴 Inactive';
        $msg = "⚙️ <b>Institution Settings: " . htmlspecialchars($inst->name) . " ({$inst->short_name})</b>\n";
        $msg .= "Status: {$statusIcon} | Regulator: <b>" . strtoupper($inst->regulator_type ?: 'FDIC') . "</b>\n";
        $msg .= "🔢 Routing #: <code>" . htmlspecialchars($inst->routing_number ?: 'N/A') . "</code>\n";
        $msg .= "📧 Support Email: <code>" . htmlspecialchars($inst->support_email ?: 'N/A') . "</code>\n";
        $msg .= "💳 Zelle Limit: <b>$" . number_format((float) $inst->zelle_daily_limit, 2) . "</b> | Wire: <b>$" . number_format((float) $inst->wire_daily_limit, 2) . "</b>\n\n";

        $msg .= "🏛 <b>" . strtoupper($inst->primary_office_name ?: 'Main Office') . "</b>\n";
        $msg .= "   📍 " . htmlspecialchars(trim(($inst->mailing_address ?: '') . ', ' . ($inst->mailing_city_state_zip ?: ''), ', ')) . "\n";
        $msg .= "   📞 <code>" . htmlspecialchars($inst->support_phone ?: 'N/A') . "</code> | 📠 <code>" . htmlspecialchars($inst->support_fax ?: 'N/A') . "</code>\n\n";

        $msg .= "🏢 <b>" . strtoupper($inst->secondary_office_name ?: 'Branch Office') . "</b>\n";
        $msg .= "   📍 " . htmlspecialchars(trim(($inst->secondary_address ?: '') . ', ' . ($inst->secondary_city_state_zip ?: ''), ', ')) . "\n";
        $msg .= "   📞 <code>" . htmlspecialchars($inst->secondary_phone ?: 'N/A') . "</code> | 📠 <code>" . htmlspecialchars($inst->secondary_fax ?: 'N/A') . "</code>\n\n";
        $msg .= "👇 <i>Tap any button below, then reply with the new value:</i>";

        $slug = $inst->slug;
        $keyboard = [
            [
                ['text' => '🏢 Name', 'callback_data' => "inst_edit:{$slug}:name"],
                ['text' => '🏷️ Short Code', 'callback_data' => "inst_edit:{$slug}:short_name"],
            ],
            [
                ['text' => '🏛 Main Office', 'callback_data' => "inst_edit:{$slug}:primary_office_name"],
                ['text' => '📞 Main Phone', 'callback_data' => "inst_edit:{$slug}:support_phone"],
            ],
            [
                ['text' => '📠 Main Fax', 'callback_data' => "inst_edit:{$slug}:support_fax"],
                ['text' => '📍 Main Address', 'callback_data' => "inst_edit:{$slug}:mailing_address"],
            ],
            [
                ['text' => '🌆 Main City/Zip', 'callback_data' => "inst_edit:{$slug}:mailing_city_state_zip"],
                ['text' => '🏢 2nd Office', 'callback_data' => "inst_edit:{$slug}:secondary_office_name"],
            ],
            [
                ['text' => '📞 2nd Phone', 'callback_data' => "inst_edit:{$slug}:secondary_phone"],
                ['text' => '📠 2nd Fax', 'callback_data' => "inst_edit:{$slug}:secondary_fax"],
            ],
            [
                ['text' => '📍 2nd Address', 'callback_data' => "inst_edit:{$slug}:secondary_address"],
                ['text' => '🌆 2nd City/Zip', 'callback_data' => "inst_edit:{$slug}:secondary_city_state_zip"],
            ],
            [
                ['text' => '🔢 Routing #', 'callback_data' => "inst_edit:{$slug}:routing_number"],
                ['text' => '📧 Support Email', 'callback_data' => "inst_edit:{$slug}:support_email"],
            ],
            [
                ['text' => '💳 Zelle Limit', 'callback_data' => "inst_edit:{$slug}:zelle_daily_limit"],
                ['text' => '🏦 Wire Limit', 'callback_data' => "inst_edit:{$slug}:wire_daily_limit"],
            ],
            [
                ['text' => '🛡 Regulator', 'callback_data' => "inst_edit:{$slug}:regulator_type"],
                ['text' => $inst->is_active ? '⏸ Deactivate' : '▶️ Activate', 'callback_data' => "inst_toggle:{$slug}"],
            ],
            [
                ['text' => '🔄 Refresh', 'callback_data' => "inst_manage:{$slug}"],
                ['text' => '❌ Close', 'callback_data' => 'inst_edit_cancel'],
            ],
        ];

        if ($editMessageId) {
            $this->safeEditMessageText($botToken, $botToken, $chatId, $editMessageId, $msg, $keyboard);
        } else {
            $this->sendMessage($botToken, $chatId, $msg, $keyboard);
        }
    }

    protected function handleInstitutionEditPrompt(string $botToken, string $chatId, string $callbackId, string $targetSlug, string $field): void
    {
        $inst = $this->resolveInstitutionForTelegram($targetSlug);
        $fields = $this->institutionEditableFields();

        if (!$inst || !isset($fields[$field])) {
            $this->answerCallbackQuery($botToken, $callbackId, '❌ Invalid institution or field.', true);
            return;
        }

        \Illuminate\Support\Facades\Cache::put("tg_inst_edit_{$chatId}", [
            'slug' => $inst->slug,
            'field' => $field,
        ], now()->addMinutes(15));

        $label = $fields[$field]['label'];
        $currentVal = (string) ($inst->{$field} ?? 'N/A');

        $this->answerCallbackQuery($botToken, $callbackId, "Editing {$label}", false);
        $this->sendMessage(
            $botToken,
            $chatId,
            "✏️ <b>Editing {$inst->short_name} → {$label}</b>\n"
            . "Current value: <code>" . htmlspecialchars($currentVal) . "</code>\n\n"
            . "💬 <b>Reply directly to this prompt</b> with the new value (or send <code>/cancel</code> to abort):",
            null,
            true
        );
    }

    protected function applyInstitutionFieldUpdate(\App\Models\Institution $inst, string $field, string $value): array
    {
        $fields = $this->institutionEditableFields();
        if (!isset($fields[$field])) {
            return ['ok' => false, 'message' => "❌ Unknown field <code>" . htmlspecialchars($field) . "</code>."];
        }

        $type = $fields[$field]['type'];
        $trimmed = trim($value);

        if ($type === 'routing') {
            $digits = preg_replace('/\D/', '', $trimmed);
            if (!preg_match('/^\d{9}$/', $digits)) {
                return ['ok' => false, 'message' => '❌ Routing number must be a 9-digit number.'];
            }
            $trimmed = $digits;
        } elseif ($type === 'email') {
            if (!filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'message' => '❌ Invalid email address format.'];
            }
        } elseif ($type === 'float') {
            $num = str_replace([',', '$', ' '], '', $trimmed);
            if (!is_numeric($num) || (float) $num < 0) {
                return ['ok' => false, 'message' => '❌ Amount must be a valid non-negative number.'];
            }
            $trimmed = (float) $num;
        } elseif ($type === 'regulator') {
            $reg = strtolower($trimmed);
            if (!in_array($reg, ['fdic', 'ncua'], true)) {
                return ['ok' => false, 'message' => '❌ Regulator type must be <code>fdic</code> or <code>ncua</code>.'];
            }
            $trimmed = $reg;
        }

        $inst->update([$field => $trimmed]);

        try {
            \Illuminate\Support\Facades\Artisan::call('view:clear');
        } catch (\Throwable $e) {
            // Non-blocking
        }

        return [
            'ok' => true,
            'label' => $fields[$field]['label'],
            'value' => $trimmed,
        ];
    }

    protected function institutionEditAdvance(string $botToken, string $chatId, string $text): bool
    {
        $state = \Illuminate\Support\Facades\Cache::get("tg_inst_edit_{$chatId}");
        if (!$state || empty($state['slug']) || empty($state['field'])) {
            return false;
        }

        $inst = $this->resolveInstitutionForTelegram($state['slug']);
        if (!$inst) {
            \Illuminate\Support\Facades\Cache::forget("tg_inst_edit_{$chatId}");
            $this->sendMessage($botToken, $chatId, "❌ Institution no longer exists. Edit cancelled.");
            return true;
        }

        $res = $this->applyInstitutionFieldUpdate($inst, $state['field'], $text);
        if (!$res['ok']) {
            $this->sendMessage($botToken, $chatId, $res['message'] . "\n<i>Send a corrected value or <code>/cancel</code>.</i>", null, true);
            return true;
        }

        \Illuminate\Support\Facades\Cache::forget("tg_inst_edit_{$chatId}");
        $this->sendMessage(
            $botToken,
            $chatId,
            "✅ <b>Updated {$inst->short_name} → {$res['label']}</b>\nNew value: <code>" . htmlspecialchars((string) $res['value']) . "</code>",
            [
                [['text' => "⚙️ Back to {$inst->short_name} Panel", 'callback_data' => "inst_manage:{$inst->slug}"]],
            ]
        );
        return true;
    }

    protected function handleInstitutionToggleCallback(string $botToken, string $chatId, string $callbackId, string $targetSlug, ?int $messageId): void
    {
        $inst = $this->resolveInstitutionForTelegram($targetSlug);
        if (!$inst) {
            $this->answerCallbackQuery($botToken, $callbackId, '❌ Institution not found.', true);
            return;
        }
        if ($inst->is_default) {
            $this->answerCallbackQuery($botToken, $callbackId, '⚠️ Default institution cannot be deactivated.', true);
            return;
        }
        $inst->update(['is_active' => !$inst->is_active]);
        $stateLabel = $inst->is_active ? '🟢 Activated' : '🔴 Deactivated';
        $this->answerCallbackQuery($botToken, $callbackId, "{$inst->short_name} {$stateLabel}", false);
        $this->sendInstitutionControlPanel($botToken, $chatId, $inst->slug, $messageId);
    }

    protected function handleSetInstitutionDirectCommand(string $botToken, string $chatId, array $args): void
    {
        if (count($args) < 3) {
            $fieldsList = implode(', ', array_keys($this->institutionEditableFields()));
            $this->sendMessage(
                $botToken,
                $chatId,
                "⚠️ <b>Usage:</b> <code>/setinst &lt;csb|ffcu&gt; &lt;field&gt; &lt;value&gt;</code>\n"
                . "<i>Example:</i> <code>/setinst csb support_phone 662-843-9461</code>\n\n"
                . "<b>Fields:</b> <code>{$fieldsList}</code>\n"
                . "Or use <code>/inst csb</code> for click-based controls."
            );
            return;
        }

        $inst = $this->resolveInstitutionForTelegram($args[0]);
        if (!$inst) {
            $this->sendMessage($botToken, $chatId, "❌ Institution <code>" . htmlspecialchars($args[0]) . "</code> not found.");
            return;
        }

        $field = strtolower(trim($args[1]));
        $value = trim(implode(' ', array_slice($args, 2)));
        $res = $this->applyInstitutionFieldUpdate($inst, $field, $value);

        if (!$res['ok']) {
            $this->sendMessage($botToken, $chatId, $res['message']);
            return;
        }

        $this->sendMessage(
            $botToken,
            $chatId,
            "✅ <b>Updated {$inst->name} ({$inst->short_name})</b>\n"
            . "<b>{$res['label']}:</b> <code>" . htmlspecialchars((string) $res['value']) . "</code>",
            [
                [['text' => "⚙️ Open {$inst->short_name} Panel", 'callback_data' => "inst_manage:{$inst->slug}"]],
            ]
        );
    }
}
