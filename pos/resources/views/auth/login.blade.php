<x-layouts::guest :title="__('Sign in')" class="gap-8 pt-16">
    <div class="flex flex-col gap-3.5">
        <span class="tk-logo text-[34px]">{{ Str::lower(config('app.name')) }}</span>
        <h1 class="text-headline font-extrabold">{{ __('Sign in to the till') }}</h1>
        {{-- The shop and the address of this install, so a Kasir sees they are on the right one. --}}
        <p class="text-body text-fg-muted">{{ implode(' · ', array_filter([\App\Models\ShopSetting::current()->business_name, parse_url(config('app.url'), PHP_URL_HOST)])) }}</p>
    </div>

    @if (session('status'))
        <x-banner :tone="'warning'" role="alert">{{ session('status') }}</x-banner>
    @endif

    <form method="POST" action="{{ route('login') }}" class="flex flex-col gap-4.5">
        @csrf

        <x-field name="username" :label="__('Username')" :value="old('username')"
            required autofocus autocomplete="username" autocapitalize="none" />

        <x-field name="password" type="password" :label="__('Password')" required autocomplete="current-password">
            <button type="button" data-password-toggle aria-controls="password" aria-pressed="false" aria-label="{{ __('Show password') }}"
                class="group tk-iconbtn tk-iconbtn--plain absolute top-0.5 right-0.5">
                <x-icon.eye class="ic-sm group-aria-pressed:hidden" />
                <x-icon.eye-off class="ic-sm hidden group-aria-pressed:block" />
            </button>
        </x-field>

        <button type="submit" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block mt-1.5">{{ __('Sign in') }}</button>
    </form>

    <div class="tk-banner tk-banner--neutral mt-auto">
        <x-icon.lock class="ic-sm" />
        <span>{!! __('Forgot your password? Ask the shop Owner to set a new one in :place.', ['place' => '<b>'.e(__('Settings').' › '.__('Staff')).'</b>']) !!}</span>
    </div>
</x-layouts::guest>
