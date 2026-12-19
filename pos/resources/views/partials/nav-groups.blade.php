{{-- The grouped page list, shared by the sidebar (1024 px and up) and the Lainnya sheet on phones. Groups follow DESIGN.md. --}}
<p class="px-6 pt-6 pb-2 text-body-sm text-fg-muted">{{ __('Sales') }}</p>
<x-nav-link :href="route('sales.index')" :active="request()->routeIs('sales.*') && ! request()->routeIs('sales.rejected')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.receipt class="size-6" />{{ __('Sales list') }}
</x-nav-link>
<x-nav-link :href="route('sales.rejected')" :active="request()->routeIs('sales.rejected')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.triangle-alert class="size-6" />{{ __('Rejected sales') }}
</x-nav-link>
<x-nav-link :href="route('closing')" :active="request()->routeIs('closing')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.wallet class="size-6" />{{ __('Day closing') }}
</x-nav-link>

<p class="px-6 pt-6 pb-2 text-body-sm text-fg-muted">{{ __('Stock') }}</p>
<x-nav-link :href="route('products')" :active="request()->routeIs('products')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.package class="size-6" />{{ __('Products') }}
</x-nav-link>
<x-nav-link :href="route('categories')" :active="request()->routeIs('categories')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.tags class="size-6" />{{ __('Categories') }}
</x-nav-link>
<x-nav-link :href="route('stock.receipts')" :active="request()->routeIs('stock.receipts')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.package-plus class="size-6" />{{ __('Goods received') }}
</x-nav-link>
<x-nav-link :href="route('stock.adjustments')" :active="request()->routeIs('stock.adjustments')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.arrow-up-down class="size-6" />{{ __('Adjustments') }}
</x-nav-link>
<x-nav-link :href="route('stock.gaps')" :active="request()->routeIs('stock.gaps')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.triangle-alert class="size-6" />{{ __('Stock gaps') }}
</x-nav-link>
<x-nav-link :href="route('stock.movements')" :active="request()->routeIs('stock.movements')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.history class="size-6" />{{ __('Stock history') }}
</x-nav-link>
<x-nav-link :href="route('stock.counts')" :active="request()->routeIs('stock.counts')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.clipboard-list class="size-6" />{{ __('Stock count') }}
</x-nav-link>

<p class="px-6 pt-6 pb-2 text-body-sm text-fg-muted">{{ __('Restock') }}</p>
<x-nav-link :href="route('restock')" :active="request()->routeIs('restock')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.truck class="size-6" />{{ __('Restock advice') }}
</x-nav-link>
<x-nav-link :href="route('restock.orders')" :active="request()->routeIs('restock.orders')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.package-plus class="size-6" />{{ __('Supplier orders') }}
</x-nav-link>
<x-nav-link :href="route('restock').'#slow'" :active="false" class="flex h-12 items-center gap-3 px-6">
    <x-icon.clock class="size-6" />{{ __('Slow movers') }}
</x-nav-link>

{{-- Promo is a group of its own with one page (DESIGN.md), so it is a single top-level entry. --}}
<x-nav-link :href="route('promos')" :active="request()->routeIs('promos')" class="mt-6 flex h-12 items-center gap-3 px-6">
    <x-icon.tag class="size-6" />{{ __('Promos') }}
</x-nav-link>

<p class="px-6 pt-6 pb-2 text-body-sm text-fg-muted">{{ __('Reports') }}</p>
<x-nav-link :href="route('reports.omzet')" :active="request()->routeIs('reports.*')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.chart-column class="size-6" />{{ __('Omzet') }}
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
<x-nav-link :href="route('data')" :active="request()->routeIs('data')" class="flex h-12 items-center gap-3 px-6">
    <x-icon.database class="size-6" />{{ __('Data & backups') }}
</x-nav-link>
