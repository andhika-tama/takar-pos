{{-- Any form sent with a token of an older session, such as from a tab left open while another one signed in. --}}
<x-layouts::guest :title="__('This page was open too long')" class="gap-8 pt-16">
    <div class="flex flex-col gap-3.5">
        <span class="tk-logo text-[34px]">{{ Str::lower(config('app.name')) }}</span>
        <h1 class="text-headline font-extrabold">{{ __('This page was open too long') }}</h1>
        <p class="text-body text-fg-muted">{{ __('Your last request was not carried out. Open a fresh page and try again.') }}</p>
    </div>

    <a href="{{ route('home') }}" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block">{{ __('Open a fresh page') }}</a>
</x-layouts::guest>
