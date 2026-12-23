{{-- SELL-4: the last try may be recorded. Tapping again sends that same sale; only this button lets go of it.
    class: with the gap around it, at least 16 px to the button below, against a mis-tap. --}}
<div x-show="unsettled" x-cloak class="{{ $class }} flex flex-col items-center text-center">
    <p id="{{ $id }}" class="text-body-sm font-semibold text-danger">{{ __('The server has not answered. The sale may already be recorded. Tap again, do not change the cart.') }}<span x-text="syncState === 'signin' ? ' ' + text.signin_retry : ''"></span></p>
    <div class="flex flex-wrap justify-center gap-4 short:gap-x-2">
        <a x-show="syncState === 'signin'" href="{{ route('login') }}" target="_blank" rel="noopener" class="tk-btn tk-btn--ghost h-11 short:px-2">{{ __('Sign in again') }}</a>
        <button type="button" @click="release()" class="tk-btn tk-btn--ghost h-11 short:px-2">{{ __('Start a new sale') }}</button>
    </div>
</div>
