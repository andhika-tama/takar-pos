@if ($state === 'voided')
    <span class="tk-badge tk-badge--danger"><x-icon.circle-x class="ic-xs" />{{ __('Voided') }}</span>
@else
    <span class="tk-badge tk-badge--warning"><x-icon.triangle-alert class="ic-xs" />{{ __('Has returns') }}</span>
@endif
