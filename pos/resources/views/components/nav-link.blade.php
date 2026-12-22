@props(['active'])

{{-- A menu link: `.tk-side a` and `.tk-bnav a` colour it from aria-current. --}}
<a {{ $attributes }} @if ($active) aria-current="page" @endif>{{ $slot }}</a>
