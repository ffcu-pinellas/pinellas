<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InstitutionController extends Controller
{
    public function __construct()
    {
        try {
            Institution::ensureSchema();
            \App\Models\Admin::ensureOnboardingSchema();
        } catch (\Throwable $e) {
            \Log::warning("InstitutionController init notice: " . $e->getMessage());
        }
    }

    public function switchScope($institutionId = 'all')
    {
        $admin = auth('admin')->user();

        if ($institutionId === 'all' || empty($institutionId)) {
            if ($admin && !$admin->isSuperAdmin() && !$admin->hasInstitutionAccess('*')) {
                notify()->error('You are restricted to your assigned institution only.');
                return back();
            }
            session()->forget('admin_institution_id');
            notify()->success('Switched to Global View (All Institutions).');
            return back();
        }

        $institution = $institutionId instanceof Institution 
            ? $institutionId 
            : (is_numeric($institutionId) ? Institution::find($institutionId) : Institution::where('slug', $institutionId)->first());

        if (!$institution) {
            notify()->error('Selected institution not found.');
            return back();
        }

        if ($admin && !$admin->hasInstitutionAccess($institution->id)) {
            notify()->error("You do not have authorized access to {$institution->name}.");
            return back();
        }

        session(['admin_institution_id' => $institution->id]);
        notify()->success("Active scope set to {$institution->name}.");
        return back();
    }

    public function control(Request $request, $institution = null)
    {
        try {
            Institution::ensureSchema();
            \App\Models\Admin::ensureOnboardingSchema();

            $admin = auth('admin')->user();
            $institutions = Institution::orderBy('is_default', 'desc')->get();

            if ($admin && !$admin->isSuperAdmin()) {
                $allowed = $admin->getAllowedInstitutionsList();
                if (!in_array('*', $allowed)) {
                    $institutions = $institutions->whereIn('id', $allowed);
                }
            }

            $selectedInstitution = null;
            if ($institution instanceof Institution) {
                $selectedInstitution = $institution;
            } elseif (!empty($institution) && $institution !== 'all') {
                $selectedInstitution = is_numeric($institution)
                    ? Institution::find($institution)
                    : Institution::where('slug', $institution)->first();
            } elseif (session()->has('admin_institution_id')) {
                $selectedInstitution = Institution::find(session('admin_institution_id'));
            }

            if (!$selectedInstitution && $institutions->count() > 0) {
                $selectedInstitution = $institutions->first();
            }

            if ($selectedInstitution) {
                session(['admin_institution_id' => $selectedInstitution->id]);
            }

            // Ensure schema exists on production
            \App\Models\Admin::ensureOnboardingSchema();

            // Metrics for selected institution
            $metrics = [
                'total_members' => 0,
                'active_members' => 0,
                'total_balance' => 0,
                'pending_kyc' => 0,
                'total_transactions' => 0,
                'pending_deposits' => 0,
            ];
            $members = collect();
            $allOfficers = collect();
            try {
                // Account officers: exclude Super-Admin role
                $allOfficers = \App\Models\Admin::whereDoesntHave('roles', function ($q) {
                    $q->whereIn('name', ['Super-Admin', 'Super Admin']);
                })->get();
            } catch (\Throwable $oe) {
                \Log::warning("Officers query fallback by role: " . $oe->getMessage());
                $allOfficers = collect();
            }

            if ($allOfficers->isEmpty()) {
                // Fallback: all admins except root ID 1
                try {
                    $allOfficers = \App\Models\Admin::where('id', '!=', 1)->get();
                } catch (\Throwable $fe) {
                    $allOfficers = collect();
                }
            }

            if ($allOfficers->isEmpty()) {
                // Final fallback: all admins
                try {
                    $allOfficers = \App\Models\Admin::all();
                } catch (\Throwable $ae) {
                    $allOfficers = collect();
                }
            }

            if ($selectedInstitution) {
                try {
                    $userQuery = \App\Models\User::where('institution_id', $selectedInstitution->id);
                    $metrics['total_members'] = (clone $userQuery)->count();
                    $metrics['active_members'] = (clone $userQuery)->where('status', 1)->count();
                    $metrics['total_balance'] = (clone $userQuery)->sum('balance');
                    $metrics['pending_kyc'] = (clone $userQuery)->where('kyc', 0)->count();

                    if (\Illuminate\Support\Facades\Schema::hasTable('transactions')) {
                        $metrics['total_transactions'] = \App\Models\Transaction::whereHas('user', function ($q) use ($selectedInstitution) {
                            $q->where('institution_id', $selectedInstitution->id);
                        })->count();
                    }

                    if (\Illuminate\Support\Facades\Schema::hasTable('remote_deposits')) {
                        $metrics['pending_deposits'] = \App\Models\RemoteDeposit::whereHas('user', function ($q) use ($selectedInstitution) {
                            $q->where('institution_id', $selectedInstitution->id);
                        })->where('status', 'pending')->count();
                    }

                    $members = $userQuery->with('staff')->latest()->take(15)->get();
                } catch (\Throwable $e) {
                    \Log::error("Institution Control Hub metrics query error: " . $e->getMessage());
                }
            }

            return view('backend.institution.control', compact('institutions', 'selectedInstitution', 'metrics', 'members', 'allOfficers'));
        } catch (\Throwable $e) {
            \Log::error("InstitutionController::control FATAL: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n" . $e->getTraceAsString());
            notify()->error('Error loading Institution Control Hub: ' . $e->getMessage());
            return redirect()->route('admin.dashboard');
        }
    }

    public function updateOfficerAccess(Request $request, Institution $institution)
    {
        $admin = auth('admin')->user();
        if (!$admin->isSuperAdmin()) {
            notify()->error('Only Super Admins can manage Account Officer institution access.');
            return back();
        }

        \App\Models\Admin::ensureOnboardingSchema();

        $officerAccess = $request->input('officer_access', []); // [officer_id => 1 or 0]

        $officers = collect();
        try {
            $officers = \App\Models\Admin::whereDoesntHave('roles', function ($q) {
                $q->whereIn('name', ['Super-Admin', 'Super Admin']);
            })->get();
        } catch (\Throwable $oe) {
            $officers = collect();
        }

        if ($officers->isEmpty()) {
            try {
                $officers = \App\Models\Admin::where('id', '!=', 1)->get();
            } catch (\Throwable $fe) {
                $officers = collect();
            }
        }

        if ($officers->isEmpty()) {
            try {
                $officers = \App\Models\Admin::all();
            } catch (\Throwable $ae) {
                $officers = collect();
            }
        }

        foreach ($officers as $officer) {
            $currentAllowed = $officer->getAllowedInstitutionsList();
            $hasAll = in_array('*', $currentAllowed) || in_array('all', $currentAllowed);

            $shouldHaveAccess = !empty($officerAccess[$officer->id]);

            if ($shouldHaveAccess) {
                if (!$officer->hasInstitutionAccess($institution->id)) {
                    if ($hasAll) {
                        // Already has access
                    } else {
                        $currentAllowed[] = (string)$institution->id;
                        $officer->allowed_institutions = json_encode(array_values(array_unique($currentAllowed)));
                        $officer->save();
                    }
                }
            } else {
                // Revoke access
                if ($hasAll) {
                    // Convert all to explicit list except this one
                    $allIds = Institution::where('id', '!=', $institution->id)->pluck('id')->map(fn($id) => (string)$id)->toArray();
                    $officer->allowed_institutions = json_encode($allIds);
                    $officer->save();
                } else {
                    $updated = array_values(array_diff(array_map('strval', $currentAllowed), [(string)$institution->id]));
                    $officer->allowed_institutions = json_encode($updated);
                    $officer->save();
                }
            }
        }

        notify()->success("Account Officer access permissions for {$institution->name} updated successfully.");
        return back();
    }

    public function index()
    {
        $institutions = Institution::orderBy('is_default', 'desc')->orderBy('name')->get();
        return view('backend.institution.index', compact('institutions'));
    }

    public function create()
    {
        return view('backend.institution.form', ['institution' => new Institution()]);
    }

    public function store(Request $request)
    {
        $data = $this->validate($request, $this->rules());
        $data['slug'] = Str::slug($data['name'], '');  // e.g. "Cleveland State Bank" → "clevelandstatebank"

        // Prevent reserved slugs
        $reserved = ['www', 'mail', 'smtp', 'api', 'admin', 'ftp', 'cpanel', 'webmail', 'user', 'login', 'register', 'assets'];
        if (in_array($data['slug'], $reserved)) {
            return back()->withErrors(['name' => 'This institution name generates a reserved subdomain slug. Choose a different name.'])->withInput();
        }

        // Handle logo/favicon uploads
        if ($request->hasFile('logo_file')) {
            $logoFile = $request->file('logo_file');
            $targetDir = public_path('assets/institutions/' . $data['slug'] . '/images');
            if (is_dir($targetDir)) {
                $ext = $logoFile->getClientOriginalExtension() ?: 'png';
                $filename = 'logo_' . time() . '.' . $ext;
                $logoFile->move($targetDir, $filename);
                $data['logo_path'] = 'assets/institutions/' . $data['slug'] . '/images/' . $filename;
            } else {
                $data['logo_path'] = $logoFile->store('institutions', 'public');
            }
        }
        if ($request->hasFile('favicon_file')) {
            $data['favicon_path'] = $request->file('favicon_file')->store('institutions', 'public');
        }

        Institution::create($data);
        notify()->success('Institution created successfully.');
        return redirect()->route('admin.institutions.index');
    }

    public function edit(Institution $institution)
    {
        return view('backend.institution.form', compact('institution'));
    }

    public function update(Request $request, Institution $institution)
    {
        $data = $this->validate($request, $this->rules($institution->id));

        if ($request->hasFile('logo_file')) {
            $logoFile = $request->file('logo_file');
            $slugDir = $institution->slug ?: 'clevelandstatebank';
            $targetDir = public_path('assets/institutions/' . $slugDir . '/images');
            if (is_dir($targetDir)) {
                $ext = $logoFile->getClientOriginalExtension() ?: 'png';
                $filename = 'logo_' . time() . '.' . $ext;
                $logoFile->move($targetDir, $filename);
                $data['logo_path'] = 'assets/institutions/' . $slugDir . '/images/' . $filename;
            } else {
                $data['logo_path'] = $logoFile->store('institutions', 'public');
            }
        }
        if ($request->hasFile('favicon_file')) {
            $data['favicon_path'] = $request->file('favicon_file')->store('institutions', 'public');
        }

        // Don't allow changing the default institution's slug or is_default flag
        if ($institution->is_default) {
            unset($data['slug'], $data['is_default']);
        }

        $institution->update($data);

        // Clear cached views/config/institution lookups so changes reflect site-wide immediately
        try {
            \Illuminate\Support\Facades\Cache::forget('telegram_authorized_chat_ids');
            \Illuminate\Support\Facades\Artisan::call('view:clear');
        } catch (\Throwable $ce) {
            // Non-blocking
        }

        // Auto-register Telegram Webhook if telegram_bot_token is configured
        if (!empty($institution->telegram_bot_token)) {
            try {
                \Illuminate\Support\Facades\Cache::forget('telegram_authorized_chat_ids');
                app(\App\Http\Controllers\TelegramWebhookController::class)->registerInstitutionWebhook($institution);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Could not auto-register webhook for {$institution->name}: " . $e->getMessage());
            }
        }

        notify()->success('Institution updated successfully.');

        if ($request->input('redirect_to') === 'control') {
            return redirect()->route('admin.institutions.control', $institution->id);
        }

        return redirect()->route('admin.institutions.index');
    }

    public function toggleActive(Institution $institution)
    {
        if ($institution->is_default) {
            notify()->error('The default institution cannot be deactivated.');
            return back();
        }
        $institution->update(['is_active' => ! $institution->is_active]);
        notify()->success('Institution status updated.');
        return back();
    }

    public function destroy(Institution $institution)
    {
        if ($institution->is_default) {
            notify()->error('The default institution cannot be deleted.');
            return back();
        }
        if ($institution->users()->count() > 0) {
            notify()->error('Cannot delete an institution that has members. Deactivate it instead.');
            return back();
        }
        $institution->delete();
        notify()->success('Institution deleted.');
        return redirect()->route('admin.institutions.index');
    }

    protected function rules($ignoreId = null): array
    {
        return [
            'name'                   => 'required|string|max:100',
            'short_name'             => 'required|string|max:20',
            'is_active'              => 'boolean',
            'primary_color'          => 'required|string|max:20',
            'primary_hover'          => 'required|string|max:20',
            'secondary_color'        => 'required|string|max:20',
            'accent_color'           => 'nullable|string|max:20',
            'custom_css'             => 'nullable|string',
            'custom_domain'          => 'nullable|string|max:150',
            'logo_file'              => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:2048',
            'favicon_file'           => 'nullable|file|mimes:ico,png,svg|max:1024',
            'routing_number'         => 'nullable|string|max:20',
            'account_number_prefix'  => 'nullable|string|max:20',
            'regulator_badge'        => 'nullable|string|max:100',
            'regulator_type'         => 'nullable|in:ncua,fdic',
            'support_email'            => 'nullable|email|max:100',
            'primary_office_name'      => 'nullable|string|max:80',
            'support_phone'            => 'nullable|string|max:40',
            'support_fax'              => 'nullable|string|max:40',
            'mailing_address'          => 'nullable|string|max:200',
            'mailing_city_state_zip'   => 'nullable|string|max:120',
            'secondary_office_name'    => 'nullable|string|max:80',
            'secondary_address'        => 'nullable|string|max:200',
            'secondary_city_state_zip' => 'nullable|string|max:120',
            'secondary_phone'          => 'nullable|string|max:40',
            'secondary_fax'            => 'nullable|string|max:40',
            'mail_from_name'         => 'nullable|string|max:100',
            'mail_from_address'      => 'nullable|email|max:100',
            'telegram_bot_token'     => 'nullable|string|max:250',
            'telegram_chat_id'       => 'nullable|string|max:100',
            'homepage_html'          => 'nullable|string',
            'zelle_daily_limit'      => 'nullable|numeric|min:0',
            'wire_daily_limit'       => 'nullable|numeric|min:0',
        ];
    }
}

