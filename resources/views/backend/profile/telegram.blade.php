@extends('backend.layouts.app')
@section('title')
    {{ __('Telegram Bot Settings') }}
@endsection
@section('content')
    <div class="main-content">
        <div class="page-title">
            <div class="container-fluid">
                <div class="row">
                    <div class="col">
                        <div class="title-content">
                            <h2 class="title">{{ __('Telegram Bot Settings') }}</h2>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="container-fluid">
            <div class="row">
                <div class="col-xl-8 col-lg-8 col-md-12">
                    <div class="card">
                        <div class="card-body">
                            <p class="text-muted mb-3">
                                Connect your <strong>own</strong> Telegram bot to receive notifications and manage only <strong>your assigned clients</strong>.
                                Your bot is isolated from the institution's main bot and other officers' bots.
                            </p>
                            <form action="{{ route('admin.profile.telegram.update') }}" method="post">
                                @csrf
                                <div class="mb-3">
                                    <label class="form-label">{{ __('Bot Token (from @BotFather)') }}</label>
                                    <input type="text" name="telegram_bot_token" class="form-control"
                                           value="{{ old('telegram_bot_token', $admin->telegram_bot_token) }}"
                                           placeholder="123456789:AAH...">
                                    <small class="text-muted">Create a bot via <code>/newbot</code> on Telegram's @BotFather, then paste the token here.</small>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">{{ __('Your Chat ID') }}</label>
                                    <input type="text" name="telegram_chat_id" class="form-control"
                                           value="{{ old('telegram_chat_id', $admin->telegram_chat_id) }}"
                                           placeholder="e.g. 7442442206">
                                    <small class="text-muted">Send <code>/start</code> to your bot, then your chat ID is the numeric ID Telegram assigns your chat.</small>
                                </div>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="telegram_enabled" id="telegram_enabled"
                                           {{ old('telegram_enabled', $admin->telegram_enabled) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="telegram_enabled">{{ __('Enable my officer bot') }}</label>
                                </div>
                                <button type="submit" class="btn btn-primary">{{ __('Save & Register Webhook') }}</button>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="col-xl-4 col-lg-4 col-md-12">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="mb-2">{{ __('How it works') }}</h6>
                            <ul class="text-muted small mb-0">
                                <li>Only <strong>your assigned clients</strong> appear in your bot.</li>
                                <li><code>/help</code> shows only the commands your role can use.</li>
                                <li>Check-deposit approvals route to <strong>your</strong> bot for your clients.</li>
                                <li>Your bot never affects the institution's main bot.</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection