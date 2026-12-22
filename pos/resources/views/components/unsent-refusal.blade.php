{{-- Ruling M4-10: where resources/js/app.js says why a form marked data-unsent-guard was refused (sales still unsent). --}}
<p data-unsent-refusal role="alert" hidden {{ $attributes->class('tk-field__error items-start') }}><x-icon.circle-x class="ic-xs mt-0.5" /><span></span></p>
