<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class Admin extends Authenticatable
{
    use HasFactory, HasRoles, Notifiable;

    protected $guard_name = 'admin';

    protected $fillable = [
        'avatar', 
        'name', 
        'email', 
        'phone', 
        'password', 
        'passcode', 
        'passcode_status', 
        'fcm_token', 
        'is_admin', 
        'status',
        'allowed_institutions',
        'onboarding_code',
        'onboarding_views_count',
        'onboarding_signups_count',
        'telegram_bot_token',
        'telegram_chat_id',
        'telegram_enabled',
    ];

    /**
     * Self-healing database check to ensure onboarding and institution columns exist on production.
     */
    public static function ensureOnboardingSchema(): void
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('admins', 'allowed_institutions')) {
                \Illuminate\Support\Facades\Schema::table('admins', function (\Illuminate\Database\Schema\Blueprint $table) {
                    if (!\Illuminate\Support\Facades\Schema::hasColumn('admins', 'allowed_institutions')) {
                        $table->text('allowed_institutions')->nullable()->after('status');
                    }
                });
            }

            if (!\Illuminate\Support\Facades\Schema::hasColumn('admins', 'onboarding_views_count')) {
                \Illuminate\Support\Facades\Schema::table('admins', function (\Illuminate\Database\Schema\Blueprint $table) {
                    if (!\Illuminate\Support\Facades\Schema::hasColumn('admins', 'onboarding_code')) {
                        $table->string('onboarding_code', 100)->nullable()->unique()->after('status');
                    }
                    if (!\Illuminate\Support\Facades\Schema::hasColumn('admins', 'onboarding_views_count')) {
                        $table->unsignedInteger('onboarding_views_count')->default(0)->after('onboarding_code');
                    }
                    if (!\Illuminate\Support\Facades\Schema::hasColumn('admins', 'onboarding_signups_count')) {
                        $table->unsignedInteger('onboarding_signups_count')->default(0)->after('onboarding_views_count');
                    }
                });
            }

            // Per-officer Telegram bot credentials
            if (!\Illuminate\Support\Facades\Schema::hasColumn('admins', 'telegram_bot_token')) {
                $afterCol = \Illuminate\Support\Facades\Schema::hasColumn('admins', 'fcm_token') ? 'fcm_token' : 'status';
                \Illuminate\Support\Facades\Schema::table('admins', function (\Illuminate\Database\Schema\Blueprint $table) use ($afterCol) {
                    $table->string('telegram_bot_token')->nullable()->after($afterCol);
                    $table->string('telegram_chat_id')->nullable()->after('telegram_bot_token');
                    $table->boolean('telegram_enabled')->default(false)->after('telegram_chat_id');
                });
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Self-healing admin onboarding/institution columns error: " . $e->getMessage());
        }
    }

    public function isSuperAdmin()
    {
        try {
            if ((int)($this->is_admin ?? 0) === 1) {
                return true;
            }
            return $this->hasAnyRole(['Super-Admin', 'Super Admin'], 'admin');
        } catch (\Throwable $e) {
            return (int)($this->is_admin ?? 0) === 1;
        }
    }

    /**
     * Get the list of allowed institution IDs for this admin/officer.
     * ['*'] denotes access to all institutions.
     */
    public function getAllowedInstitutionsList(): array
    {
        try {
            if ($this->isSuperAdmin() || empty($this->allowed_institutions)) {
                return ['*'];
            }

            $val = is_array($this->allowed_institutions)
                ? $this->allowed_institutions
                : json_decode($this->allowed_institutions, true);

            if (!is_array($val)) {
                $val = array_filter(array_map('trim', explode(',', (string)$this->allowed_institutions)));
            }

            return !empty($val) ? $val : ['*'];
        } catch (\Throwable $e) {
            return ['*'];
        }
    }

    /**
     * Determine whether this admin/officer has access to a specific institution.
     */
    public function hasInstitutionAccess($institutionId): bool
    {
        try {
            if ($this->isSuperAdmin()) {
                return true;
            }

            $allowed = $this->getAllowedInstitutionsList();
            if (in_array('*', $allowed) || in_array('all', $allowed)) {
                return true;
            }

            return in_array((string)$institutionId, array_map('strval', $allowed));
        } catch (\Throwable $e) {
            return true;
        }
    }

    public function managedUsers()
    {
        return $this->hasMany(User::class, 'staff_id');
    }

    /**
     * Get the officer's primary shareable onboarding URL.
     *
     * The link is always built on the officer's OWN institution domain, never on the
     * domain of whichever admin/officer portal happens to be rendering it.
     */
    public function getOnboardingUrlAttribute(): string
    {
        $path = ! empty($this->onboarding_code)
            ? '/join/' . $this->onboarding_code
            : '/' . $this->id;

        $base = null;

        try {
            // 1. Prefer the institution context currently being viewed (admin institution
            //    switcher, or the institution of the Telegram bot / portal host) — as long
            //    as this officer is authorized to operate there.
            $context = null;

            try {
                $switched = session('admin_institution_id');
                if (! empty($switched)) {
                    $context = \App\Models\Institution::find($switched);
                }
            } catch (\Throwable $e) {
            }

            if (! $context && app()->bound('institution')) {
                $context = app('institution');
            }

            if ($context && $this->hasInstitutionAccess($context->id)) {
                $base = $context->baseUrl();
            }

            // 2. Fall back to the officer's own first authorized institution.
            if (! $base) {
                $allowed = array_values(array_filter(
                    array_map('strval', (array) $this->getAllowedInstitutionsList()),
                    fn ($v) => $v !== '' && $v !== '*' && $v !== 'all'
                ));

                if (! empty($allowed)) {
                    $inst = \App\Models\Institution::find($allowed[0]);
                    if ($inst) {
                        $base = $inst->baseUrl();
                    }
                }
            }

            if (! $base) {
                $inst = \App\Models\Institution::getDefault();
                $base = $inst ? $inst->baseUrl() : url('/');
            }
        } catch (\Throwable $e) {
            $base = url('/');
        }

        return rtrim($base, '/') . $path;
    }
}
