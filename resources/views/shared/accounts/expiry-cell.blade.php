@if ($account->expiry_at)
    <span @class(['d-block', 'text-danger fw-semibold' => $expiringSoon ?? false])>{{ jalali_date($account->expiry_at, 'Y/m/d') }}</span>
    <small @class(['d-block', 'text-muted' => !($expiringSoon ?? false), 'text-danger' => $expiringSoon ?? false])>{{ __('ui.at_time') }} {{ jalali_date($account->expiry_at, 'H:i') }}</small>
@elseif ($account->waitsForFirstUse())
    <span class="text-info">{{ __('accounts.starts_on_first_use') }}</span>
    <small class="d-block text-muted">{{ __('accounts.first_use_period', ['days' => locale_digits() === 'fa' ? persian_digits(round($account->first_use_hours / 24, 1)) : round($account->first_use_hours / 24, 1)]) }}</small>
@else
    <span class="text-muted">{{ __('accounts.no_expiry') }}</span>
@endif
