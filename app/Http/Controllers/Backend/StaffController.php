<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Arr;
use DB;
use Hash;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class StaffController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('permission:staff-list|staff-create|staff-edit', ['only' => ['index', 'store']]);
        $this->middleware('permission:staff-create', ['only' => ['store']]);
        $this->middleware('permission:staff-edit', ['only' => ['edit', 'update']]);
    }

    /**
     * Display a listing of the resource.
     *
     * @return Application|Factory|View
     */
    public function index()
    {
        $roles = Role::whereNotIn('name', ['Super-Admin', 'Super Admin'])->get();
        $institutions = \App\Models\Institution::orderBy('is_default', 'desc')->get();

        $activeInstitution = $this->activeInstitution();
        $globalMode = ! $activeInstitution;

        $allStaff = Admin::with('roles')->get();

        if ($activeInstitution) {
            // Scoped view: staff explicitly authorized for this institution
            // (global staff are always included).
            $staffs = staff_institution_scope(
                $allStaff,
                $activeInstitution->id,
                (bool) ($activeInstitution->is_default ?? false)
            );
        } else {
            // Global view: show every staff the current admin is allowed to see.
            $current = auth('admin')->user();

            if ($current && ! $current->isSuperAdmin()) {
                $mine = array_values(array_filter(
                    array_map('strval', (array) $current->getAllowedInstitutionsList()),
                    fn ($v) => $v !== '' && $v !== '*' && $v !== 'all'
                ));

                if (! empty($mine)) {
                    $allStaff = $allStaff->filter(function ($staff) use ($mine) {
                        $theirs = array_map('strval', (array) $staff->getAllowedInstitutionsList());

                        if (in_array('*', $theirs, true) || in_array('all', $theirs, true)) {
                            return true;
                        }

                        return count(array_intersect($mine, $theirs)) > 0;
                    })->values();
                }
            }

            $staffs = $allStaff;
        }

        return view('backend.staff.index', compact(
            'roles',
            'staffs',
            'activeInstitution',
            'globalMode',
            'institutions'
        ));
    }

    /**
     * Resolve the institution currently active in the admin portal.
     * Returns null when the portal is in "All Institutions (Global)" mode.
     */
    protected function activeInstitution(): ?\App\Models\Institution
    {
        try {
            $switched = session('admin_institution_id');
            if (! empty($switched)) {
                $inst = \App\Models\Institution::find($switched);
                if ($inst) {
                    return $inst;
                }
            }
        } catch (\Throwable $e) {
        }

        return null; // Global mode
    }

    /**
     * Whether the current admin may manage the given staff record.
     */
    protected function canManageStaff(Admin $staff): bool
    {
        $current = auth('admin')->user();

        if (! $current) {
            return false;
        }

        $activeInstitution = $this->activeInstitution();

        if ($activeInstitution) {
            return staff_institution_scope(
                [$staff],
                $activeInstitution->id,
                (bool) ($activeInstitution->is_default ?? false)
            )->isNotEmpty();
        }

        // Global mode: super admins manage everyone.
        if ($current->isSuperAdmin()) {
            return true;
        }

        $mine = array_values(array_filter(
            array_map('strval', (array) $current->getAllowedInstitutionsList()),
            fn ($v) => $v !== '' && $v !== '*' && $v !== 'all'
        ));

        if (empty($mine)) {
            return true;
        }

        $theirs = array_map('strval', (array) $staff->getAllowedInstitutionsList());

        if (in_array('*', $theirs, true) || in_array('all', $theirs, true)) {
            return true;
        }

        return count(array_intersect($mine, $theirs)) > 0;
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return RedirectResponse
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required',
            'email' => 'required|email|unique:admins,email',
            'password' => 'required|same:confirm-password',
            'role' => ['required', Rule::notIn(['Super-Admin', 'Super Admin'])],
            'status' => 'boolean',
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first(), 'Error');

            return redirect()->back();
        }

        $input = $request->all();

        $input['password'] = Hash::make($input['password']);

        // Normalise institution access exactly like update() does. A new staff member
        // must never silently receive platform-wide ['*'] access.
        $activeInstitution = $this->activeInstitution();
        $allowed = $request->input('allowed_institutions');

        if (is_array($allowed)) {
            if (in_array('*', $allowed, true)) {
                $input['allowed_institutions'] = json_encode(['*']);
            } else {
                $allowed = array_values(array_filter($allowed, fn ($v) => $v !== '' && $v !== null));
                $input['allowed_institutions'] = json_encode($allowed);
            }
        } elseif (is_null($allowed) || $allowed === '') {
            // Default to the creator's active institution (never ['*']).
            $input['allowed_institutions'] = json_encode(
                $activeInstitution ? [(string) $activeInstitution->id] : []
            );
        }

        $admin = Admin::create($input);
        $admin->assignRole($request->input('role'));
        notify()->success('Staff created successfully');

        return redirect()->route('admin.staff.index');
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return string
     */
    public function edit($id)
    {
        $roles = Role::whereNotIn('name', ['Super-Admin', 'Super Admin'])->get();
        $staff = Admin::with('permissions')->find($id);

        if (! $staff || ! $this->canManageStaff($staff)) {
            abort(404);
        }

        $permissions = \Spatie\Permission\Models\Permission::get()->groupBy('category');

        return view('backend.staff.include.__edit_form', compact('staff', 'roles', 'permissions'))->render();
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  int  $id
     * @return RedirectResponse
     */
    public function update(Request $request, $id)
    {

        $validator = Validator::make($request->all(), [
            'name' => 'required',
            'email' => 'required|email|unique:admins,email,'.$id,
            'password' => 'same:confirm-password',
            'role' => ['required', Rule::notIn(['Super-Admin', 'Super Admin'])],
            'status' => 'boolean',
        ]);

        if ($validator->fails()) {
            notify()->error($validator->errors()->first(), 'Error');

            return redirect()->back();
        }

        $input = $request->all();

        if (! empty($input['password'])) {
            $input['password'] = Hash::make($input['password']);
        } else {
            $input = Arr::except($input, ['password']);
        }

        $staff = Admin::find($id);

        if (! $staff || ! $this->canManageStaff($staff)) {
            abort(403);
        }

        if ($staff->hasAnyRole(['Super-Admin', 'Super Admin'], 'admin')) {
            notify()->warning('Super admin not changeable');

            return redirect()->back();
        }

        if ($request->has('allowed_institutions')) {
            $allowed = $request->input('allowed_institutions', []);
            if (in_array('*', $allowed)) {
                $input['allowed_institutions'] = json_encode(['*']);
            } else {
                $input['allowed_institutions'] = json_encode(array_values($allowed));
            }
        }

        $staff->update($input);
        DB::table('model_has_roles')->where('model_id', $id)->delete();

        $staff->assignRole($request->input('role'));

        // Sync Individual Permissions
        $staff->syncPermissions($request->input('permissions', []));

        notify()->success('Staff updated successfully');

        return redirect()->route('admin.staff.index');
    }
    // Super Admin: Login As Staff
    public function loginAs($id)
    {
        $currentAdmin = auth('admin')->user();
        if (!$currentAdmin->isSuperAdmin()) {
            notify()->error('Unauthorized access');
            return redirect()->back();
        }

        $staff = Admin::findOrFail($id);
        
        // Log in as the staff member
        auth('admin')->login($staff);

        // Set session bypass key
        session(['admin_login_as_bypass' => true]);

        notify()->success('Now logged in as ' . $staff->name);
        return redirect()->route('admin.dashboard');
    }

    // Super Admin: Update Staff PIN
    public function updateStaffPin(Request $request, $id)
    {
        $currentAdmin = auth('admin')->user();
        if (!$currentAdmin->isSuperAdmin()) {
            notify()->error('Unauthorized access');
            return redirect()->back();
        }

        $request->validate([
            'passcode' => 'required|numeric|digits:4',
        ]);

        $staff = Admin::findOrFail($id);
        $staff->update([
            'passcode' => Hash::make($request->passcode),
            'passcode_status' => 1 // Automatically enable if Super Admin changes it? Or keep as is? 
                                   // Usually better to enable it if the Super Admin sets it.
        ]);

        notify()->success('PIN updated successfully for ' . $staff->name);
        return redirect()->back();
    }
}
