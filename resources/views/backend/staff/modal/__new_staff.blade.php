<div class="modal fade"
     id="staffModal"
     tabindex="-1"
     aria-labelledby="addNewScheduleModalLabel"
     aria-hidden="true"
>
    <div class="modal-dialog modal-md modal-dialog-centered">
        <div class="modal-content site-table-modal">
            <div class="modal-body popup-body">
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close">

                </button>
                <form action="{{ route('admin.staff.store') }}" method="post" id="modalForm">
                    @csrf
                    <div class="popup-body-text">
                        <h3 class="title mb-4" id="modalTitle">{{ __('Add New Staff') }}</h3>
                        <div class="site-input-groups">
                            <label for="" class="box-input-label">{{ __('Name:') }}</label>
                            <input
                                type="text"
                                name="name"
                                class="box-input mb-0"
                                placeholder="Staff Name"
                                required
                            />
                        </div>
                        <div class="site-input-groups">
                            <label for="" class="box-input-label">{{ __('Email:') }}</label>
                            <input
                                type="email"
                                name="email"
                                class="box-input mb-0"
                                placeholder="Staff Email"
                                required
                            />
                        </div>
                        <div class="site-input-groups">
                            <label for="" class="box-input-label">{{ __('Password:') }}</label>
                            <input
                                type="password"
                                name="password"
                                class="box-input mb-0"
                                placeholder="Password"
                                required
                            />
                        </div>
                        <div class="site-input-groups">
                            <label for="" class="box-input-label">{{ __('Confirm Password:') }}</label>
                            <input
                                type="password"
                                name="confirm-password"
                                class="box-input mb-0"
                                placeholder="Confirm Password"
                                required
                            />
                        </div>

                        <div class="site-input-groups">
                            <label class="box-input-label fw-bold text-dark">{{ __('Authorized Banking Institutions Access:') }}</label>
                            <p class="text-muted small mb-2">{{ __('Control which banking institutions this account officer is permitted to view and manage.') }}</p>
                            <div class="card p-3 border" style="background: #fdfdfd; border-radius: 6px;">
                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" name="allowed_institutions[]" value="*" id="new_inst_all">
                                    <label class="form-check-label fw-bold text-dark" for="new_inst_all">
                                        {{ __('Full Access to All Institutions (Global)') }}
                                    </label>
                                </div>
                                <div id="new-individual-institutions-box">
                                    <hr class="my-2">
                                    @foreach($institutions as $inst)
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input inst-checkbox" type="checkbox" name="allowed_institutions[]" value="{{ $inst->id }}" id="new_inst_{{ $inst->id }}">
                                        <label class="form-check-label" for="new_inst_{{ $inst->id }}">
                                            <span class="badge me-1" style="background-color: {{ $inst->primary_color }}; color: #fff; font-size: 10px;">{{ $inst->short_name }}</span>
                                            <strong>{{ $inst->name }}</strong>
                                            @if($inst->is_default) <span class="badge bg-secondary ms-1">Default</span> @endif
                                        </label>
                                    </div>
                                    @endforeach
                                </div>
                            </div>
                            <script>
                                (function () {
                                    var all = document.getElementById('new_inst_all');
                                    var box = document.getElementById('new-individual-institutions-box');
                                    if (!all || !box) return;
                                    function sync() {
                                        box.style.opacity = all.checked ? '0.5' : '1';
                                        box.style.pointerEvents = all.checked ? 'none' : 'auto';
                                    }
                                    all.addEventListener('change', sync);
                                })();
                            </script>
                        </div>

                        <div class="site-input-groups">
                            <label class="box-input-label" for="">{{ __('Select Role:') }}</label>
                            <select name="role" class="form-select">
                                @foreach($roles as $role)
                                    <option value="{{$role->name}}">{{ str_replace('-', ' ', $role->name) }}</option>
                                @endforeach

                            </select>
                        </div>

                        <div class="action-btns">
                            <button type="submit" class="site-btn-sm primary-btn me-2">
                                <i data-lucide="check"></i>
                                {{ __('Add Staff') }}
                            </button>
                            <a
                                href="#"
                                class="site-btn-sm red-btn"
                                data-bs-dismiss="modal"
                                aria-label="Close">
                                <i data-lucide="x"></i>
                                {{ __('Close') }}
                            </a>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
