{{-- Ruling M4-10: where resources/js/app.js says why a form marked data-unsent-guard was refused (sales still unsent). --}}
<p data-unsent-refusal role="alert" hidden {{ $attributes->merge(['class' => 'flex items-start gap-2 text-body-sm text-danger']) }}><x-icon.circle-x class="mt-0.5 size-4 shrink-0" /><span></span></p>
