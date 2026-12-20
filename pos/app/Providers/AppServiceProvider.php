<?php

namespace App\Providers;

use App\Enums\Role;
use App\Http\Middleware\EnsureUserIsActive;
use App\Livewire\Hooks\KeepTypedProperties;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\ComponentHookRegistry;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Before Livewire's boot() walks its hook list (once per process): in boot() this never attaches on a fresh request.
        // A crafted null must not unset a typed public property (a 500 on the next read).
        ComponentHookRegistry::register(KeepTypedProperties::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('owner', fn (User $user) => $user->role === Role::Owner && $user->active);

        // Livewire re-applies the page route's auth and can: middleware on every action request; add ours.
        Livewire::addPersistentMiddleware([EnsureUserIsActive::class]);
    }
}
