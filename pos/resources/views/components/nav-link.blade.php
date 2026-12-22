@props(['active'])

{{-- shortcut: colour utilities copy `.tk-side a` / `.tk-bnav a`; drop them when the shell gets those classes (T3.3). --}}
<a {{ $attributes->class(['text-body-sm', 'bg-primary-subtle font-bold text-primary-strong' => $active, 'text-fg-muted' => ! $active]) }} @if ($active) aria-current="page" @endif>{{ $slot }}</a>
