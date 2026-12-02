@extends('backend.layouts.app')
@section('title')
    {{ __('Manage Staff') }}
@endsection
@section('content')
    <div class="main-content">
        <div class="page-title">
            <div class="container-fluid">
                <div class="row">
                    <div class="col">
                        <div class="title-content">
                            <h2 class="title">{{ __('Manage Staffs') }}</h2>
                            @can('staff-create')
                                <a href="" class="title-btn" type="button" data-bs-toggle="modal"
                                   data-bs-target="#staffModal"><i data-lucide="plus-circle"></i>{{ __('Add New Staff') }}
                                </a>
                            @endcan
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="container-fluid">
            @if(!empty($globalMode))
                <div class="alert alert-info d-flex align-items-center mb-3" role="alert">
                    <i data-lucide="globe" style="width:16px;height:16px;" class="me-2"></i>
                    {{ __('Global view — showing staff from all banking institutions. Use the institution switcher to filter; the Institutions column shows what each staff member can access.') }}
                </div>
            @endif
            <div class="row">

                <div class="col-xl-12">
                    <div class="site-card">
                        <div class="site-card-body">
                            <div class="site-table table-responsive">
                                <table class="table">
                                    <thead>
                                    <tr>
                                        <th scope="col">{{ __('Name') }}</th>
                                        <th scope="col">{{ __('Email') }}</th>
                                        <th scope="col">{{ __('Role') }}</th>
                                        <th scope="col">{{ __('Institutions') }}</th>
                                        <th scope="col">{{ __('Onboarding Link') }}</th>
                                        <th scope="col">{{ __('Security Gate') }}</th>
                                        <th scope="col">{{ __('Action') }}</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    @forelse($staffs as $staff)
                                        <tr>
                                            <td>
                                                <strong>{{$staff->name}}</strong>
                                            </td>
                                            <td>{{ $staff->email }}</td>
                                            <td><strong
                                                    class="site-badge primary">{{ $staff->getRoleNames()->first() }}</strong>
                                            </td>
                                            <td>
                                                @php
                                                    $stfAllowed = array_map('strval', (array) $staff->getAllowedInstitutionsList());
                                                    $stfGlobal = in_array('*', $stfAllowed, true) || in_array('all', $stfAllowed, true);
                                                    $stfInstIds = $stfGlobal ? [] : array_values(array_filter($stfAllowed, 'is_numeric'));
                                                    $stfInsts = !empty($stfInstIds)
                                                        ? \App\Models\Institution::whereIn('id', $stfInstIds)->get()
                                                        : collect();
                                                @endphp
                                                @if($stfGlobal)
                                                    <span class="site-badge success">{{ __('Global') }}</span>
                                                @elseif($stfInsts->isNotEmpty())
                                                    @foreach($stfInsts as $si)
                                                        <span class="site-badge primary" style="background-color: {{ $si->primary_color }};">{{ $si->short_name }}</span>
                                                    @endforeach
                                                @else
                                                    <span class="text-muted" style="font-size: 11px;">&mdash;</span>
                                                @endif
                                            </td>
                                            <td>
                                                @if($staff->hasAnyRole(['Account Officer', 'Account-Officer']))
                                                    <div class="d-flex align-items-center gap-1">
                                                        <code style="font-size: 11px; background: #f1f5f9; padding: 2px 6px; border-radius: 4px; border: 1px solid #e2e8f0;">{{ $staff->onboarding_url }}</code>
                                                        <button class="round-icon-btn blue-btn py-0 px-1" style="width: 26px; height: 26px;" type="button" 
                                                                onclick="navigator.clipboard.writeText('{{ $staff->onboarding_url }}'); if (typeof notify !== 'undefined') { notify('Link copied!', 'success'); } else { alert('Copied!'); }" 
                                                                data-bs-toggle="tooltip" title="{{ __('Copy Onboarding Link') }}">
                                                            <i data-lucide="copy" style="width: 13px; height: 13px;"></i>
                                                        </button>
                                                    </div>
                                                    <div class="text-muted mt-1" style="font-size: 10px;">
                                                        <strong>{{ $staff->onboarding_signups_count ?? 0 }}</strong> signups ({{ $staff->onboarding_views_count ?? 0 }} clicks)
                                                    </div>
                                                @else
                                                    <span class="text-muted" style="font-size: 11px;">N/A (Admin)</span>
                                                @endif
                                            </td>
                                            <td>
                                                @if($staff->passcode_status)
                                                    <div class="site-badge success">{{ __('Active') }}</div>
                                                @else
                                                    <div class="site-badge danger">{{ __('InActive') }}</div>
                                                @endif

                                            </td>
                                            <td>
                                                @if(auth('admin')->user()->isSuperAdmin())
                                                    <a href="{{ route('admin.staff.login_as', $staff->id) }}" class="round-icon-btn green-btn" 
                                                       data-bs-toggle="tooltip" title="{{ __('Login As') }}" data-bs-placement="top">
                                                        <i data-lucide="user-plus"></i>
                                                    </a>
                                                    
                                                    <button class="round-icon-btn blue-btn edit-pin" data-id="{{$staff->id}}" data-name="{{$staff->name}}"
                                                            type="button" data-bs-toggle="tooltip" title="{{ __('Update PIN') }}" data-bs-placement="top">
                                                        <i data-lucide="key"></i>
                                                    </button>
                                                @endif

                                                @if($staff->getRoleNames()->first() === 'Super-Admin')
                                                    <button class="round-icon-btn red-btn" type="button"
                                                            data-bs-toggle="tooltip" title="" data-bs-placement="top"
                                                            data-bs-original-title="Not Editable">
                                                        <i data-lucide="edit-3"></i>
                                                    </button>
                                                @else
                                                    @can('staff-edit')
                                                        <button class="round-icon-btn primary-btn"
                                                                data-id="{{$staff->id}}" type="button" id="edit"
                                                                data-bs-toggle="tooltip" title=""
                                                                data-bs-placement="top"
                                                                data-bs-original-title="Edit Staff">
                                                            <i data-lucide="edit-3"></i>
                                                        </button>
                                                    @endcan
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                    <td colspan="7" class="text-cener">{{ __('No Data Found!') }}</td>
                                    @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal for Add New Staff -->
        @can('staff-create')
            @include('backend.staff.modal.__new_staff')
        @endcan
        <!-- Modal for Add New Staff-->

        <!-- Modal for Edit Staff -->
        @can('staff-edit')
            @include('backend.staff.modal.__edit_staff')
        @endcan
        <!-- Modal for Edit Staff-->

        <!-- Modal for Update PIN -->
        <div class="modal fade" id="updatePinModal" tabindex="-1" aria-labelledby="updatePinModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="updatePinModalLabel">{{ __('Update Staff PIN') }} - <span id="pin-staff-name"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form action="" method="POST" id="updatePinForm">
                        @csrf
                        <div class="modal-body">
                            <div class="form-group">
                                <label for="passcode" class="form-label">{{ __('New 4-Digit PIN') }}</label>
                                <input type="password" name="passcode" class="form-control" placeholder="****" maxlength="4" pattern="\d{4}" required oninput="this.value = this.value.replace(/[^0-9]/g, '')">
                                <small class="text-muted">{{ __('Enter exactly 4 numeric digits.') }}</small>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="site-btn-sm btn-secondary" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                            <button type="submit" class="site-btn-sm primary-btn">{{ __('Update PIN Now') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    </div>
@endsection

@section('script')
    <script>
        let loader = '<div class="text-center"><img src="{{ asset('assets/front/images/loader.gif') }}" width="100"><h5>{{ __('Please wait') }}...</h5></div>';

        $('body').on('click', '#edit', function (event) {
            "use strict";
            event.preventDefault();
            $('#edit-staff-body').html(loader);
            $('#editModal').modal('show');
            var id = $(this).data('id');

            $.get('staff/' + id + '/edit', function (data) {

                $('#edit-staff-body').html(data);

            })
        })

        // Update PIN Modal
        $('body').on('click', '.edit-pin', function () {
            var id = $(this).data('id');
            var name = $(this).data('name');
            $('#pin-staff-name').text(name);
            
            var url = '{{ route("admin.staff.update-pin", ":id") }}';
            url = url.replace(':id', id);
            $('#updatePinForm').attr('action', url);
            $('#updatePinModal').modal('show');
        });

    </script>
@endsection
