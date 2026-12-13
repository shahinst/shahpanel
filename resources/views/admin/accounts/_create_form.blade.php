@php
    $packageOptions = $packageOptions ?? [];
    $purchasePreviewUrl = route('admin.accounts.purchase-preview');
    $packageOptionsUrl = route('admin.accounts.package-options');
    $clientOptionsUrl = route('admin.accounts.client-options');
    $serverCatalog = ($servers ?? collect())->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values();
@endphp

<x-form.group label="{{ __('ui.account_owner_label') }}" hint="{{ __('ui.account_owner_hint_admin') }}">
    <select name="owner_seller_id" id="admin-owner-id" required class="form-select">
        @foreach ($accountOwners as $owner)
            <option value="{{ $owner->id }}" @selected(old('owner_seller_id', $accountOwners->first()?->id) == $owner->id)>
                {{ $owner->full_name }} ({{ $owner->role->label() }})
            </option>
        @endforeach
    </select>
</x-form.group>

@php
    $accountPackageGroups = collect();
    if (($packages ?? collect())->isNotEmpty()) {
        if (class_exists(\App\Services\PackageCategoryService::class)) {
            $accountPackageGroups = app(\App\Services\PackageCategoryService::class)->groupPackages($packages);
        } else {
            $accountPackageGroups = collect([['label' => '', 'packages' => $packages]]);
        }
    }
@endphp

<x-form.group label="{{ __('accounts.package') }}">
    <select name="package_id" id="admin-package-id" required class="form-select">
        <option value="">—</option>
        @foreach ($accountPackageGroups as $group)
            @if (! empty($group['label']))
                <optgroup label="{{ $group['label'] }}">
                    @foreach ($group['packages'] as $package)
                        <option value="{{ $package->id }}" @selected(old('package_id') == $package->id)>{{ $package->name }}</option>
                    @endforeach
                </optgroup>
            @else
                @foreach ($group['packages'] as $package)
                    <option value="{{ $package->id }}" @selected(old('package_id') == $package->id)>{{ $package->name }}</option>
                @endforeach
            @endif
        @endforeach
    </select>
</x-form.group>

<x-form.group :label="__('packages.select_duration')" :hint="__('packages.select_duration_hint')">
    <select name="package_duration_id" id="admin-duration-id" required class="form-select">
        <option value="">—</option>
    </select>
</x-form.group>

<x-form.group :label="__('accounts.custom_days')" :hint="__('accounts.custom_days_hint')">
    <input type="number" name="custom_days" id="admin-custom-days" min="1" max="3650" step="1" class="form-control" value="{{ old('custom_days') }}" dir="ltr">
</x-form.group>

<div class="form-group col-md-12">
    <div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" role="switch" name="start_on_first_use" value="1" id="admin-first-use" @checked(old('start_on_first_use'))>
        <label class="form-check-label" for="admin-first-use">{{ __('accounts.start_on_first_use') }}</label>
    </div>
    <p class="help-block text-muted small mb-0">{{ __('accounts.start_on_first_use_hint') }}</p>
</div>

<div id="admin-data-gb-group" class="form-group col-md-12" hidden>
    <label class="form-label">{{ __('packages.choose_volume_gb') }}</label>
    <input type="number" name="data_gb" id="admin-data-gb" step="1" min="1" class="form-control" value="{{ old('data_gb') }}">
    <p class="help-block text-muted small mb-0" id="admin-data-gb-hint"></p>
</div>

@include('shared.accounts.partials.kyc-panel', [
    'kycIdPrefix' => 'admin',
])

<x-form.group label="{{ __('accounts.server') }}" hint="{{ __('ui.server_auto_hint') }}">
    <select name="server_id" id="admin-server-id" class="form-select">
        <option value="">{{ __('gift_accounts.server_auto') }}</option>
    </select>
</x-form.group>

@php
    $clientMode = old('client_mode', 'display_name');
@endphp

<x-form.group label="{{ __('ui.col_client') }}" wide>
    <div class="row g-2" role="group">
        <div class="col-sm-6">
            <input type="radio" class="btn-check" name="client_mode" id="admin-client-display" value="display_name" @checked($clientMode === 'display_name') autocomplete="off">
            <label class="btn btn-outline-primary w-100 py-2" for="admin-client-display">{{ __('accounts.client_mode_display_name') }}</label>
        </div>
        <div class="col-sm-6">
            <input type="radio" class="btn-check" name="client_mode" id="admin-client-existing" value="existing" @checked($clientMode === 'existing') autocomplete="off">
            <label class="btn btn-outline-primary w-100 py-2" for="admin-client-existing">{{ __('clients.client_mode_existing') }}</label>
        </div>
    </div>
</x-form.group>

<div id="admin-display-name-fields" @if($clientMode !== 'display_name') hidden @endif>
    <x-form.group label="{{ __('accounts.display_label') }}" hint="{{ __('accounts.display_label_hint') }}">
        <input name="account_display_name" id="admin-display-name" value="{{ old('account_display_name') }}" class="form-control" maxlength="255">
    </x-form.group>
    <p class="text-muted small">{{ __('accounts.admin_auto_credentials_hint') }}</p>
</div>

<div id="admin-existing-client-fields" @if($clientMode !== 'existing') hidden @endif>
    <x-form.group :label="__('clients.select_existing_client')">
        <select name="client_user_id" id="admin-client-user-id" class="form-select">
            <option value="">—</option>
        </select>
        <p class="form-text text-muted mb-0 mt-1" id="admin-client-list-empty" hidden>{{ __('clients.no_clients_yet') }}</p>
    </x-form.group>
</div>

<x-form.group label="{{ __('accounts.admin_custom_charge') }}" hint="{{ __('accounts.admin_custom_charge_hint') }}">
    <input
        type="text"
        name="admin_custom_charge"
        id="admin-custom-charge"
        class="form-control"
        inputmode="decimal"
        autocomplete="off"
        value="{{ old('admin_custom_charge') }}"
        placeholder="{{ __('accounts.admin_custom_charge_placeholder') }}"
    >
    <div class="form-check mt-2">
        <input type="checkbox" class="form-check-input" name="admin_free_account" id="admin-free-account" value="1" @checked(old('admin_free_account'))>
        <label class="form-check-label" for="admin-free-account">{{ __('accounts.admin_free_account') }}</label>
    </div>
</x-form.group>

<div id="admin-purchase-pricing" class="col-12 mb-3" hidden>
    <div class="card border border-success">
        <div class="card-body py-3">
            <h6 class="card-title mb-3">{{ __('accounts.admin_pricing_preview') }}</h6>
            <div class="row g-2 small">
                <div class="col-md-4">
                    <span class="text-muted d-block">{{ __('accounts.wholesale_reference') }}</span>
                    <strong id="admin-pricing-wholesale">—</strong>
                </div>
                <div class="col-md-4">
                    <span class="text-muted d-block">{{ __('accounts.charged_amount') }}</span>
                    <strong id="admin-pricing-charge" class="text-primary">—</strong>
                </div>
                <div class="col-md-4">
                    <span class="text-muted d-block">{{ __('accounts.agent_margin_preview') }}</span>
                    <strong id="admin-pricing-margin">—</strong>
                </div>
            </div>
            <p class="mb-0 mt-2 text-danger small" id="admin-pricing-error" hidden></p>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    const packageOptionsUrl = @json($packageOptionsUrl);
    const purchasePreviewUrl = @json($purchasePreviewUrl);
    const clientOptionsUrl = @json($clientOptionsUrl);
    const serverCatalog = @json($serverCatalog);
    let packageOptions = @json($packageOptions);
    let optionsById = Object.fromEntries((packageOptions || []).map(function (p) { return [String(p.id), p]; }));

    const ownerSelect = document.getElementById('admin-owner-id');
    const packageSelect = document.getElementById('admin-package-id');
    const durationSelect = document.getElementById('admin-duration-id');
    const serverSelect = document.getElementById('admin-server-id');
    const gbGroup = document.getElementById('admin-data-gb-group');
    const gbInput = document.getElementById('admin-data-gb');
    const gbHint = document.getElementById('admin-data-gb-hint');
    const customChargeInput = document.getElementById('admin-custom-charge');
    const freeAccountInput = document.getElementById('admin-free-account');
    const pricingBox = document.getElementById('admin-purchase-pricing');
    const pricingWholesale = document.getElementById('admin-pricing-wholesale');
    const pricingCharge = document.getElementById('admin-pricing-charge');
    const pricingMargin = document.getElementById('admin-pricing-margin');
    const pricingError = document.getElementById('admin-pricing-error');
    const modeDisplay = document.getElementById('admin-client-display');
    const modeExisting = document.getElementById('admin-client-existing');
    const displayFields = document.getElementById('admin-display-name-fields');
    const existingFields = document.getElementById('admin-existing-client-fields');
    const displayNameInput = document.getElementById('admin-display-name');
    const clientSelect = document.getElementById('admin-client-user-id');
    const clientListEmpty = document.getElementById('admin-client-list-empty');

    let packageRequestId = 0;
    let previewRequestId = 0;
    let clientRequestId = 0;

    function formatMoney(value, currencyMeta) {
        const meta = currencyMeta || {};
        const decimals = Number.isFinite(Number(meta.decimals)) ? Number(meta.decimals) : 0;
        const symbol = meta.symbol || meta.label || @json(__('packages.toman'));
        const amount = Number(value);
        if (!Number.isFinite(amount)) {
            return '—';
        }
        return amount.toLocaleString(@json(locale_tag()), {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals,
        }) + ' ' + symbol;
    }

    function packageCurrencyMeta(pkg) {
        if (!pkg) {
            return { symbol: @json(__('packages.toman')), label: @json(__('packages.toman')), decimals: 0 };
        }
        return {
            code: pkg.currency || 'IRT',
            symbol: pkg.currency_symbol || pkg.currency_label || @json(__('packages.toman')),
            label: pkg.currency_label || pkg.currency_symbol || @json(__('packages.toman')),
            decimals: Number.isFinite(Number(pkg.currency_decimals)) ? Number(pkg.currency_decimals) : 0,
        };
    }

    function formatToman(value) {
        return formatMoney(value, { symbol: @json(__('packages.toman')), decimals: 0 });
    }

    function toggleClientMode() {
        const existing = modeExisting && modeExisting.checked;
        if (displayFields) displayFields.hidden = existing;
        if (existingFields) existingFields.hidden = !existing;
        if (displayNameInput) {
            if (existing) displayNameInput.removeAttribute('required');
            else displayNameInput.setAttribute('required', 'required');
        }
        if (clientSelect) {
            if (existing) clientSelect.setAttribute('required', 'required');
            else clientSelect.removeAttribute('required');
        }
    }

    function loadClients() {
        if (!clientSelect) return;
        const params = new URLSearchParams();
        if (ownerSelect && ownerSelect.value) params.set('owner_seller_id', ownerSelect.value);
        const requestId = ++clientRequestId;
        fetch(clientOptionsUrl + '?' + params.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (payload) {
                if (requestId !== clientRequestId) return;
                clientSelect.innerHTML = '<option value="">—</option>';
                const clients = payload.clients || [];
                clients.forEach(function (c) {
                    const opt = document.createElement('option');
                    opt.value = c.id;
                    opt.textContent = c.label;
                    if (String(c.id) === @json(old('client_user_id'))) opt.selected = true;
                    clientSelect.appendChild(opt);
                });
                if (clientListEmpty) clientListEmpty.hidden = clients.length > 0;
            })
            .catch(function () {});
    }

    function rebuildPackageSelect(groups) {
        packageSelect.innerHTML = '<option value="">—</option>';
        (groups || []).forEach(function (group) {
            const optgroup = document.createElement('optgroup');
            optgroup.label = group.label || '';
            (group.packages || []).forEach(function (p) {
                const opt = document.createElement('option');
                opt.value = p.id;
                opt.textContent = p.name;
                if (String(p.id) === @json(old('package_id'))) opt.selected = true;
                optgroup.appendChild(opt);
            });
            packageSelect.appendChild(optgroup);
        });
    }

    function loadPackageOptions() {
        const params = new URLSearchParams();
        if (ownerSelect && ownerSelect.value) params.set('owner_seller_id', ownerSelect.value);
        const requestId = ++packageRequestId;
        fetch(packageOptionsUrl + '?' + params.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (payload) {
                if (requestId !== packageRequestId) return;
                packageOptions = payload.packageOptions || [];
                optionsById = Object.fromEntries(packageOptions.map(function (p) { return [String(p.id), p]; }));
                rebuildPackageSelect(payload.packageGroups || []);
                refreshPackageFields();
            })
            .catch(function () {});
    }

    function hidePricing() {
        if (pricingBox) pricingBox.hidden = true;
        if (pricingError) pricingError.hidden = true;
    }

    function loadPricingPreview() {
        const durationId = durationSelect.value;
        const pkg = optionsById[String(packageSelect.value)] || null;
        if (!durationId) { hidePricing(); return; }

        const params = new URLSearchParams({ package_duration_id: durationId });
        if (ownerSelect && ownerSelect.value) params.set('owner_seller_id', ownerSelect.value);
        if (pkg && pkg.is_elastic && gbInput) {
            const minGb = pkg.min_gb || 1;
            params.set('data_gb', gbInput.value && Number(gbInput.value) > 0 ? gbInput.value : String(minGb));
        }
        if (freeAccountInput && freeAccountInput.checked) {
            params.set('admin_free_account', '1');
        } else if (customChargeInput && customChargeInput.value.trim() !== '') {
            params.set('admin_custom_charge', customChargeInput.value.trim());
        }

        const requestId = ++previewRequestId;
        fetch(purchasePreviewUrl + '?' + params.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) {
                return response.json().then(function (payload) {
                    return { ok: response.ok, payload: payload };
                });
            })
            .then(function (result) {
                if (requestId !== previewRequestId) return;
                if (!result.ok) {
                    pricingBox.hidden = false;
                    pricingError.hidden = false;
                    pricingError.textContent = result.payload.error || @json(__('accounts.purchase_preview_failed'));
                    return;
                }
                pricingBox.hidden = false;
                pricingError.hidden = true;
                const currencyMeta = {
                    code: result.payload.currency,
                    symbol: result.payload.currency_symbol || result.payload.currency_label,
                    label: result.payload.currency_label || result.payload.currency_symbol,
                    decimals: result.payload.currency_decimals,
                };
                pricingWholesale.textContent = formatMoney(result.payload.wholesale_price, currencyMeta);
                pricingCharge.textContent = formatMoney(result.payload.final_charge, currencyMeta);
                pricingMargin.textContent = Number(result.payload.agent_margin) > 0
                    ? formatMoney(result.payload.agent_margin, currencyMeta)
                    : '—';
            })
            .catch(function () { hidePricing(); });
    }

    function refreshPackageFields() {
        const pkg = optionsById[String(packageSelect.value)] || null;
        durationSelect.innerHTML = '<option value="">—</option>';
        if (serverSelect) serverSelect.innerHTML = '<option value="">' + @json(__('gift_accounts.server_auto')) + '</option>';
        hidePricing();

        if (window.__kycPanel_admin) {
            window.__kycPanel_admin.syncPackage(pkg, optionsById);
        }

        if (gbGroup) {
            gbGroup.hidden = !(pkg && pkg.is_elastic);
            if (pkg && pkg.is_elastic && gbInput) {
                const min = pkg.min_gb || 1;
                const max = pkg.max_gb;
                gbInput.min = min;
                if (max) gbInput.max = max; else gbInput.removeAttribute('max');
                if (!gbInput.value || Number(gbInput.value) < min) gbInput.value = min;
                if (gbHint) {
                    gbHint.textContent = max
                        ? '{{ __('packages.gb_range_hint') }}'.replace(':min', min).replace(':max', max)
                        : '{{ __('packages.gb_min_hint') }}'.replace(':min', min);
                }
            }
        }

        if (!pkg) return;

        pkg.durations.forEach(function (d) {
            const opt = document.createElement('option');
            opt.value = d.id;
            opt.textContent = d.label + (d.is_test ? ' ({{ __('packages.test_badge') }})' : '');
            if (String(d.id) === @json(old('package_duration_id'))) opt.selected = true;
            durationSelect.appendChild(opt);
        });

        if (serverSelect) {
            serverCatalog.forEach(function (s) {
                if (!pkg.server_ids.includes(s.id)) return;
                const opt = document.createElement('option');
                opt.value = s.id;
                opt.textContent = s.name;
                if (String(s.id) === @json(old('server_id'))) opt.selected = true;
                serverSelect.appendChild(opt);
            });
        }

        loadPricingPreview();
    }

    if (modeDisplay) modeDisplay.addEventListener('change', toggleClientMode);
    if (modeExisting) modeExisting.addEventListener('change', toggleClientMode);
    if (ownerSelect) {
        ownerSelect.addEventListener('change', function () {
            loadPackageOptions();
            loadClients();
        });
    }
    if (packageSelect) packageSelect.addEventListener('change', refreshPackageFields);
    if (durationSelect) durationSelect.addEventListener('change', loadPricingPreview);
    if (gbInput) gbInput.addEventListener('change', loadPricingPreview);
    if (customChargeInput) customChargeInput.addEventListener('input', loadPricingPreview);
    if (freeAccountInput) {
        freeAccountInput.addEventListener('change', function () {
            if (freeAccountInput.checked && customChargeInput) {
                customChargeInput.value = '';
                customChargeInput.disabled = true;
            } else if (customChargeInput) {
                customChargeInput.disabled = false;
            }
            loadPricingPreview();
        });
        if (freeAccountInput.checked && customChargeInput) {
            customChargeInput.disabled = true;
        }
    }

    toggleClientMode();
    loadClients();
    refreshPackageFields();
})();
</script>
@include('shared.accounts.partials.kyc-panel-script', [
    'kycIdPrefix' => 'admin',
    'kycSubmitUrl' => route('admin.accounts.kyc.submit'),
    'kycVerifyUrlTemplate' => str_replace('999999', '__ID__', route('admin.accounts.kyc.verify', ['kycVerification' => 999999])),
    'kycResetUrlTemplate' => str_replace('999999', '__ID__', route('admin.accounts.kyc.request-reset', ['kycVerification' => 999999])),
    'kycSubmitButtonId' => 'admin-create-submit',
])
@endpush
