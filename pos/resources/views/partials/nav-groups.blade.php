{{-- The grouped page list, shared by the sidebar (1024 px and up) and the Lainnya sheet on phones. Groups follow DESIGN.md. --}}
<p class="px-6 pt-6 pb-2 text-body-sm text-fg-muted">{{ __('Stock') }}</p>
<x-nav-link :href="route('products')" :active="request()->routeIs('products')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.package class="size-6" />{{ __('Products') }}
</x-nav-link>
<x-nav-link :href="route('categories')" :active="request()->routeIs('categories')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.tags class="size-6" />{{ __('Categories') }}
</x-nav-link>

<p class="px-6 pt-6 pb-2 text-body-sm text-fg-muted">{{ __('Settings') }}</p>
<x-nav-link :href="route('settings')" :active="request()->routeIs('settings')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.settings class="size-6" />{{ __('Shop') }}
</x-nav-link>
<x-nav-link :href="route('staff')" :active="request()->routeIs('staff')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.users class="size-6" />{{ __('Staff') }}
</x-nav-link>
<x-nav-link :href="route('suppliers')" :active="request()->routeIs('suppliers')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.truck class="size-6" />{{ __('Suppliers') }}
</x-nav-link>
