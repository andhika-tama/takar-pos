{{--
    The till (SELL-10, SELL-11, PAY-2, PAY-3, PROMO-5..PROMO-7). Under 640 px: one-column product list with a cart bar, and
    the cart, payment and finished sale as their own views. From 640 px: product tiles left, the cart or payment pane right.
    resources/js/till/app.js drives it; the catalog and every message it shows are embedded at the bottom.
--}}
<!doctype html>
<html lang="id">
<head>
    @include('partials.head', ['title' => __('Sell'), 'themed' => true])
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @livewireStyles
</head>
<body class="bg-canvas font-sans text-body text-fg antialiased">
<div x-data="till" data-checkout-url="{{ route('pos.checkout') }}" data-snapshot-url="{{ route('api.till.snapshot') }}"
    data-sync-url="{{ route('api.sync.sales') }}" data-devices-url="{{ route('api.devices.store') }}" class="flex h-dvh flex-col">
    {{-- One header for every view (OFF-11). Phones: cart and payment show Kembali, the title and a short status. --}}
    <header :class="{ 'max-sm:pl-2': inner, 'max-sm:short:h-11': view === 'pay' }" class="z-10 flex h-14 shrink-0 items-center gap-2 border-b border-line bg-surface pr-2 pl-3 sm:h-15 sm:short:h-11 sm:gap-3 sm:pr-3 sm:pl-4">
        <button type="button" x-show="inner" x-cloak @click="view === 'pay' ? back() : (view = 'sell')" :aria-disabled="(view === 'pay' && locked).toString()" aria-label="{{ __('Back') }}"
            x-ref="headerBack" class="tk-iconbtn tk-iconbtn--plain sm:hidden">
            <x-icon.chevron-left class="ic" />
        </button>
        <span class="tk-logo mr-2 text-[20px] max-sm:hidden">{{ Str::lower(config('app.name')) }}</span>
        <h1 :class="inner ? 'max-sm:min-w-0 max-sm:flex-1' : 'max-sm:sr-only'" class="line-clamp-2 text-title max-sm:text-label-lg sm:sr-only">
            <span x-show="!inner">{{ __('Cashier') }}</span>
            <span x-show="view === 'cart'" x-cloak>{{ __('Cart') }} <span class="font-semibold text-fg-muted">· <span x-text="totals.count"></span> {{ __('items') }}</span></span>
            <span x-show="view === 'pay' && !keypad" x-cloak>{{ __('Pay') }}</span>
            <span x-show="view === 'pay' && keypad" x-cloak>{{ __('Cash received') }}</span>
        </h1>
        {{-- One sync state, highest priority first; the unsent count is always in it. A live region gives its button no name, so the button points to it. --}}
        <button type="button" popovertarget="till-status" aria-labelledby="till-status-short" class="flex h-11 min-w-0 items-center">
            <span id="till-status-short" role="status" aria-atomic="true" class="flex min-w-0 items-center">
                <span x-show="status.kind === 'online'" class="tk-sync tk-sync--online"><span class="tk-sync__dot"></span><span x-text="status.text">{{ __('Online') }}</span></span>
                <span x-show="status.kind !== 'online'" x-cloak
                    :class="{ 'tk-sync--danger': status.kind === 'danger', 'tk-sync--warning': status.kind === 'warning', 'tk-sync--neutral': status.kind === 'neutral' }"
                    class="tk-sync min-w-0 text-left max-sm:h-auto max-sm:min-h-8 max-sm:py-0.5">
                    <x-icon.triangle-alert x-show="status.icon === 'insecure'" class="ic-xs" />
                    <x-icon.lock x-show="status.icon === 'signin'" class="ic-xs" />
                    <x-icon.circle-x x-show="status.icon === 'rejected'" class="ic-xs" />
                    <x-icon.clock x-show="status.icon === 'stale'" class="ic-xs" />
                    <x-icon.wifi-off x-show="status.icon === 'offline'" class="ic-xs" />
                    <x-icon.refresh-cw x-show="status.icon === 'sending'" class="ic-xs motion-safe:animate-spin" />
                    <span :class="inner ? 'max-sm:sr-only' : 'max-sm:whitespace-normal'" class="sm:truncate" x-text="status.text"></span>
                    {{-- The short form on the phone's cart and payment headers: the counts as figures. --}}
                    <template x-if="inner">
                        <span aria-hidden="true" class="flex items-center gap-2 sm:hidden">
                            <span x-show="status.icon === 'rejected'" x-text="counts.rejected"></span>
                            <span x-show="counts.unsent" class="flex items-center gap-1"><x-icon.send x-show="status.icon === 'rejected'" class="ic-xs" /><span x-text="counts.unsent"></span></span>
                        </span>
                    </template>
                </span>
            </span>
        </button>
        @if (config('takar.demo'))
            {{-- DEMO-2: next to the status, outside its live region; it never changes. --}}
            <span data-demo-badge class="tk-badge tk-badge--neutral shrink-0">{{ __('Demo') }}</span>
        @endif
        {{-- The name gives way first; then, on phones, the status takes a second line. It is never cut there. --}}
        {{-- Whom the till sells for: another user may sign in in a second tab, and the reloaded data follows. --}}
        <div :class="inner && 'max-sm:hidden'" class="ml-auto flex min-w-11 shrink-[999] items-center gap-1">
            <span class="min-w-0 truncate text-body-sm font-semibold"><span x-text="catalog.user.name">{{ auth()->user()->name }}</span><span class="max-sm:hidden"> · <span x-text="catalog.user.role === 'owner' ? text.owner : text.cashier">@can('owner'){{ __('Owner') }}@else{{ __('Cashier') }}@endcan</span></span></span>
            <button type="button" popovertarget="till-menu" aria-label="{{ __('Till menu') }}" class="tk-iconbtn tk-iconbtn--plain">
                <x-icon.ellipsis class="ic" />
            </button>
        </div>
    </header>

    {{-- One toast at a time, under the header: the bottom belongs to the cart bar. --}}
    {{-- The goods warning does not time out, so it takes its own room instead of covering the total. Over the camera it floats.
         From 640 px a floating one stays beside the right pane, which holds Kembali and the total: under 768 px that is
         narrow, so the buttons of a longer message go below it. --}}
    <div :class="gone.length && !cameraOn ? 'relative w-full shrink-0 px-3 pt-2 short:pt-1' : ['fixed inset-x-3 top-16 z-50 sm:top-17 sm:short:top-13', !cameraOn && 'sm:right-83 lg:right-98']" class="pointer-events-none mx-auto max-w-md">
        <div x-show="toast" x-cloak :role="toast?.kind === 'success' ? 'status' : 'alert'"
            :class="{ 'bg-danger-subtle text-danger': toast?.kind === 'danger', 'bg-warning-subtle text-warning': toast?.kind === 'warning', 'short:min-h-11 short:gap-2 short:py-0 short:pl-3 short:text-body-sm short:leading-[18px]': gone.length && view === 'pay', 'flex-wrap justify-end': gone.length, 'sm:max-md:flex-wrap sm:max-md:justify-end': toast?.kind !== 'success' }"
            class="tk-toast pointer-events-auto">
            <x-icon.circle-check x-show="toast?.kind === 'success'" class="ic-sm" />
            <x-icon.circle-x x-show="toast?.kind === 'danger'" class="ic-sm" />
            <x-icon.triangle-alert x-show="toast?.kind === 'warning'" class="ic-sm" />
            <span x-show="!gone.length" :class="toast?.kind !== 'success' && 'sm:max-md:basis-3/4'" class="min-w-0 flex-1" x-text="toast?.text"></span>
            {{-- SELL: every good that left the cart can be found, also where the line above has no room for all the names. --}}
            <details x-show="gone.length" x-effect="view, gone.length, ($el.open = false)" class="min-w-40 flex-1">
                <summary class="flex min-h-11 cursor-pointer items-center gap-1"><span class="min-w-0 flex-1 wrap-anywhere" x-text="gone.length ? toastText : ''"></span><x-icon.chevron-down class="ic-xs" /></summary>
                <ul class="max-h-[30dvh] list-disc overflow-y-auto pb-1.5 pl-4">
                    <template x-for="(item, i) in gone" :key="i"><li class="wrap-anywhere" x-text="item"></li></template>
                </ul>
            </details>
            {{-- !!: Alpine calls a function an expression returns, which would undo at once.
                 The toast's action colour is for the plain toast; on a tinted one it would be unreadable. --}}
            <button type="button" x-show="!!toast?.undo" @click="toast?.undo?.()" :class="toast?.kind !== 'success' && 'text-current'" class="tk-btn tk-btn--ghost focus-visible:outline-current">{{ __('Undo') }}</button>
            <button type="button" x-show="toast && toast.kind !== 'success'" @click="dismissToast()" class="tk-btn tk-btn--ghost h-11 text-current focus-visible:outline-current">{{ __('Close') }}</button>
        </div>
    </div>

    <div class="flex min-h-0 flex-1">
        <section :class="view === 'sell' ? 'flex' : 'hidden sm:flex'" class="min-w-0 flex-1 flex-col sm:gap-3 sm:p-4" aria-label="{{ __('Products') }}">
            {{-- Tablets only; on phones the header pill says it. --}}
            <div x-show="!online" x-cloak class="tk-banner tk-banner--warning shrink-0 px-3.5 py-2.5 max-sm:hidden">
                <x-icon.wifi-off class="ic-sm" />
                <span><b>{{ __('You are offline.') }}</b> {{ __('You can keep selling; sales are sent automatically when the connection returns. Do not clear the browser data.') }}</span>
            </div>
            <div class="flex shrink-0 flex-col gap-3 bg-surface px-4 py-3 sm:bg-transparent sm:p-0">
                <div class="flex gap-2">
                    <label class="tk-search">
                        <span class="sr-only">{{ __('Search or scan products') }}</span>
                        <x-icon.search class="ic-sm pointer-events-none" />
                        <input type="search" x-model="query" placeholder="{{ __('Search or scan products') }}" autocomplete="off">
                    </label>
                    {{-- SCAN-4: hidden where the browser has no BarcodeDetector. --}}
                    <button type="button" x-show="cameraOk" x-cloak @click="openCamera()" aria-label="{{ __('Scan with camera') }}" class="tk-iconbtn">
                        <x-icon.scan-barcode class="ic" />
                    </button>
                </div>

                <div class="tk-chips -my-1 py-1" role="group" aria-label="{{ __('Categories') }}">
                    <button type="button" @click="category = null" :aria-pressed="category === null" class="tk-chip">{{ __('All') }}</button>
                    @foreach ($catalog['categories'] as $category)
                        <button type="button" @click="category = {{ $category['id'] }}" :aria-pressed="category === {{ $category['id'] }}" class="tk-chip">{{ $category['name'] }}</button>
                    @endforeach
                </div>
            </div>

            <div class="min-h-0 flex-1 overflow-y-auto max-sm:border-t max-sm:border-line">
                <ul data-product-list class="tk-tiles flex flex-col max-sm:gap-0 sm:grid sm:grid-tiles">
                    <template x-for="product in products" :key="product.id">
                        {{-- A row on phones, a tile from 640 px. Two sibling buttons; on the tile the body's ::after makes all of it add the base unit. --}}
                        <li :class="{ 'tk-tile min-w-0': wide, 'tk-tile--out': wide && stockLevel(product) === 'out', 'tk-tile--incart': wide && productQty(product.id) > 0, 'tk-prow': !wide, 'tk-prow--out': !wide && stockLevel(product) === 'out' }">
                            {{-- An empty product explains itself in a toast. --}}
                            <button type="button" @click="addUnit(product.units[0].id)"
                                :class="wide ? 'flex min-h-11 min-w-0 flex-1 flex-col gap-2 text-left after:absolute after:inset-0 after:rounded-lg' : 'tk-prow__body min-h-11 justify-center'">
                                <span :class="wide ? 'tk-tile__name pr-7' : 'tk-prow__name'" class="wrap-anywhere" x-text="product.name"></span>
                                <span :class="wide ? 'flex flex-wrap items-center gap-x-1.5 gap-y-1' : 'tk-prow__meta'">
                                    <span :class="wide ? 'tk-tile__price' : 'tk-prow__price'" x-text="rupiah(unitPrice(product).price)"></span>
                                    <s x-show="unitPrice(product).promo" class="tk-prow__was" x-text="rupiah(unitPrice(product).normal)"></s>
                                    <span x-show="!wide" class="tk-prow__stock" :class="{ 'tk-prow__stock--low': stockLevel(product) === 'low', 'tk-prow__stock--out lowercase': stockLevel(product) === 'out' }" x-text="'· ' + stockText(product)"></span>
                                    <span x-show="wide && unitPrice(product).promo" class="tk-badge tk-badge--promo">{{ __('Promo') }}</span>
                                </span>
                                <span x-show="!wide && unitPrice(product).promo" class="tk-badge tk-badge--promo self-start"><x-icon.tag class="ic-xs" />{{ __('Promo') }}</span>
                                <span x-show="wide && productQty(product.id)" class="tk-count"><span x-text="productQty(product.id)"></span><span class="sr-only" x-text="' ' + text.in_cart"></span></span>
                            </button>
                            <div :class="wide ? 'tk-tile__foot flex-wrap' : 'tk-units max-w-[55%] flex-wrap justify-end'">
                                {{-- Phones: with the buttons gone, the count of a sold-out product still in the cart stands alone. --}}
                                <span x-show="!wide && stockLevel(product) === 'out' && productQty(product.id)" class="tk-count"><span x-text="productQty(product.id)"></span><span class="sr-only" x-text="' ' + text.in_cart"></span></span>
                                <span x-show="wide" class="tk-prow__stock" :class="{ 'tk-prow__stock--low': stockLevel(product) === 'low', 'tk-prow__stock--out': stockLevel(product) === 'out' }" x-text="stockText(product)"></span>
                                <div :class="wide ? 'ml-auto flex flex-wrap justify-end gap-1.5' : 'contents'">
                                    <template x-for="unit in stockLevel(product) === 'out' ? [] : product.units.slice(1)" :key="unit.id">
                                        <button type="button" @click="addUnit(unit.id)" class="tk-unit relative z-[1] whitespace-nowrap" :class="wide && 'px-2.5'">
                                            <span x-text="(wide ? '+ ' : '') + unit.name"></span>
                                            <span x-show="!wide && unitQty(unit.id)" class="tk-count absolute -top-[7px] -right-[7px] shadow-[0_0_0_2px_var(--takar-surface)]"><span x-text="unitQty(unit.id)"></span><span class="sr-only" x-text="' ' + text.in_cart"></span></span>
                                        </button>
                                    </template>
                                    <button type="button" x-show="!wide && stockLevel(product) !== 'out'" @click="addUnit(product.units[0].id)" class="tk-unit tk-unit--add relative"
                                        :aria-label="text.add_one.replace(':unit', () => baseName(product)).replace(':name', () => product.name) + (unitQty(product.units[0].id) ? ', ' + unitQty(product.units[0].id) + ' ' + text.in_cart : '')">
                                        <x-icon.plus class="ic-sm" />
                                        <span x-show="unitQty(product.units[0].id)" class="tk-count absolute -top-[7px] -right-[7px] shadow-[0_0_0_2px_var(--takar-surface)]" x-text="unitQty(product.units[0].id)"></span>
                                    </button>
                                </div>
                            </div>
                        </li>
                    </template>
                </ul>
                <div x-show="!products.length" x-cloak class="tk-empty">
                    <span class="tk-empty__icon"><x-icon.search class="ic" /></span>
                    <p class="text-label-lg wrap-anywhere" x-text="query.trim() ? text.no_match.replace(':query', () => query.trim()) : text.no_products"></p>
                    <p x-show="query.trim()" class="max-w-70 text-fg-muted">{{ __('Check the spelling, or scan its barcode. The Owner adds new products in the Stock menu.') }}</p>
                    <button type="button" x-show="cameraOk" @click="openCamera()" class="tk-btn tk-btn--secondary mt-1.5"><x-icon.scan-barcode class="ic-sm" />{{ __('Scan with camera') }}</button>
                </div>
            </div>

            {{-- Cart bar, phones only. --}}
            <div x-show="totals.count > 0" x-cloak class="tk-cartbar shrink-0 pb-[calc(var(--safe-bottom)+8px)] sm:hidden">
                <button type="button" @click="view = 'cart'" aria-labelledby="cart-bar-name cart-bar-count" class="tk-cartbar__count">
                    <span id="cart-bar-name" class="sr-only">{{ __('Cart') }}</span>
                    <span id="cart-bar-count" role="status" aria-atomic="true" class="flex items-center gap-2"><span class="tk-count" x-text="totals.count"></span> <span>{{ __('items') }}</span></span>
                    <x-icon.chevron-up class="ic-sm" />
                </button>
                <button type="button" @click="pay()" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--split min-w-0 flex-wrap content-center">
                    <span>{{ __('Pay') }}</span> <span x-text="rupiah(totals.grand_total)"></span>
                </button>
            </div>
        </section>

        <aside :class="view === 'sell' ? 'hidden sm:flex' : 'flex'" class="min-h-0 w-full flex-col bg-surface sm:w-80 sm:shrink-0 sm:border-l sm:border-line lg:w-95">
            {{-- Keranjang: its own view on phones, the right pane from 640 px. --}}
            {{-- It scrolls only when a goods warning on a very short screen (200% zoom) leaves no room for the totals and Bayar. --}}
            <div x-show="view === 'sell' || view === 'cart'" class="flex min-h-0 flex-1 flex-col overflow-y-auto">
                <div class="flex h-14 shrink-0 items-center justify-between border-b border-line pr-2 pl-4 max-sm:hidden short:h-11">
                    <h2 class="text-label-lg">{{ __('Cart') }} <span class="font-semibold text-fg-muted">· <span x-text="totals.count"></span> {{ __('items') }}</span></h2>
                    <button type="button" x-show="lines.length" @click="emptyCart()" class="tk-btn tk-btn--ghost text-danger sm:max-lg:px-2 short:h-11">{{ __('Empty') }}</button>
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto max-sm:bg-canvas">
                    <p x-show="!lines.length" class="p-4 text-body text-fg-muted">{{ __('The cart is empty. Tap a product to add it.') }}</p>
                    <ul>
                        <template x-for="line in lines" :key="line.unit.id">
                            <li class="tk-cline max-sm:bg-surface sm:py-3">
                                <span class="tk-cline__name line-clamp-2 wrap-anywhere sm:text-[15px]" x-text="line.product.name"></span>
                                <span class="tk-cline__total sm:text-[16px]" x-text="rupiah(line.line_value - line.item_discount)"></span>
                                <span class="tk-cline__calc col-span-full"
                                    x-text="line.quantity + ' ' + line.unit.name + (line.unit.factor > 1 ? ' (' + line.base_quantity + ' ' + baseName(line.product) + ')' : '') + ' × ' + angka(line.unit_price)"></span>
                                {{-- TIER-1: the grosir badge and the struck normal line value, like a promo tile. --}}
                                <p x-show="line.price_source === 'tier'" class="col-span-full flex items-center gap-2">
                                    <span class="tk-badge tk-badge--grosir"><x-icon.tags class="ic-xs" />{{ __('Grosir') }}</span>
                                    <s class="text-body-sm text-fg-muted" x-text="rupiah(line.unit.sell_price * line.quantity)"></s>
                                </p>
                                <p x-show="line.promo" class="tk-cline__promo gap-2">
                                    <span class="flex min-w-0 items-center gap-1.5"><x-icon.tag class="ic-xs" /><span class="min-w-0 wrap-anywhere" x-text="line.promo?.name"></span></span>
                                    <span class="shrink-0" x-text="'−' + rupiah(line.item_discount)"></span>
                                </p>
                                <p x-show="line.manual_discount && !line.discount_invalid" class="col-span-full flex justify-between gap-2 text-body-sm">
                                    <span>{{ __('Discount') }}</span>
                                    <span x-text="'−' + rupiah(line.item_discount)"></span>
                                </p>
                                <p x-show="line.discount_invalid" class="tk-field__error col-span-full"><x-icon.circle-x class="ic-xs" />{{ __('The discount is more than the amount it applies to.') }}</p>
                                <div class="tk-cline__row gap-2 sm:mt-1">
                                    <div class="tk-stepper shrink-0">
                                        <button type="button" @click="step(line, -1)" aria-label="{{ __('Decrease quantity') }}"><x-icon.minus class="ic-sm" /></button>
                                        <output x-text="line.quantity"></output>
                                        <button type="button" @click="step(line, 1)" aria-label="{{ __('Increase quantity') }}"><x-icon.plus class="ic-sm" /></button>
                                    </div>
                                    <button type="button" x-show="!line.promo" @click="openDiscount(line.unit.id, line.manual_discount)" class="tk-btn tk-btn--ghost"><x-icon.percent class="ic-sm" />{{ __('Discount') }}</button>
                                    <span x-show="line.promo" class="text-right text-body-sm text-fg-muted">{{ __('A promo takes no other discount') }}</span>
                                </div>
                            </li>
                        </template>
                        <li x-show="lines.length" class="flex justify-center p-2 sm:hidden">
                            <button type="button" @click="emptyCart()" class="tk-btn tk-btn--ghost text-danger">{{ __('Empty the cart') }}</button>
                        </li>
                    </ul>
                </div>

                <div x-show="lines.length" class="shrink-0 bg-surface pb-safe max-sm:shadow-sheet sm:border-t sm:border-line">
                    <div class="flex flex-col gap-3.5 px-4 pt-4 pb-3.5 short:gap-2 short:py-2 sm:gap-3">
                        <p x-show="totals.invalid" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ __('A discount no longer fits its price. Fix the marked discount first.') }}</p>
                        <div class="tk-totals short:gap-0.5">
                            <div class="tk-totals__row items-center gap-2">
                                <span>{{ __('Transaction discount') }}</span>
                                <span class="flex items-center gap-2">
                                    <span x-show="totals.transaction_discount_amount > 0" x-text="'−' + rupiah(totals.transaction_discount_amount)"></span>
                                    <button type="button" @click="openDiscount('tx', txDiscount)" class="tk-btn tk-btn--ghost -my-1.5 h-11 min-w-11 px-0">
                                        <x-icon.plus x-show="!txDiscount" class="ic-sm" /><span x-text="txDiscount ? text.edit : text.add"></span><span class="sr-only">{{ __('Transaction discount') }}</span>
                                    </button>
                                </span>
                            </div>
                            <p x-show="totals.tx_invalid" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ __('The discount is more than the amount it applies to.') }}</p>
                            <div class="tk-totals__row sm:hidden"><span>{{ __('Subtotal') }}</span><span x-text="rupiah(totals.gross_total)"></span></div>
                            <div x-show="savings.promo" class="tk-totals__row"><span>{{ __('Promo savings') }}</span><span x-text="'−' + rupiah(savings.promo)"></span></div>
                            <div x-show="savings.item" class="tk-totals__row"><span>{{ __('Item discount') }}</span><span x-text="'−' + rupiah(savings.item)"></span></div>
                            <div x-show="totals.tax_amount > 0" class="tk-totals__row"><span>{{ __('Tax') }}</span><span x-text="rupiah(totals.tax_amount)"></span></div>
                            <div class="tk-totals__grand"><span>{{ __('Total') }}</span><b aria-live="polite" x-text="rupiah(totals.grand_total)"></b></div>
                        </div>
                        @include('partials.till-unsettled', ['id' => 'cart-unsettled', 'class' => 'mb-2'])
                        {{-- The amount is the Total just above, so it is not read twice. --}}
                        <button type="button" @click="pay()" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block tk-btn--split"><span>{{ __('Pay') }}</span> <span aria-hidden="true" x-text="rupiah(totals.grand_total)"></span></button>
                    </div>
                </div>
            </div>

            {{-- Pembayaran (PAY-2, PAY-3). At 360 × 560 Tunai, the keypad and QRIS fit without scrolling: short: and tests/e2e/pay.spec.js. --}}
            <div x-show="view === 'pay'" x-cloak class="flex min-h-0 flex-1 flex-col bg-canvas">
                <div class="flex h-14 shrink-0 items-center gap-1 border-b border-line bg-surface px-2 max-sm:hidden short:h-11">
                    <button type="button" @click="back()" :aria-disabled="locked.toString()" aria-label="{{ __('Back') }}" class="tk-iconbtn tk-iconbtn--plain">
                        <x-icon.chevron-left class="ic" />
                    </button>
                    <h2 class="px-2 text-label-lg"><span x-show="!keypad">{{ __('Pay') }}</span><span x-show="keypad">{{ __('Cash received') }}</span></h2>
                </div>

                <div class="flex min-h-0 flex-1 flex-col overflow-y-auto">
                    <fieldset :disabled="locked || unsettled" :class="{ 'short:gap-2 short:py-2': !gone.length, 'short:gap-1 short:py-1': gone.length, 'gap-5 pb-5': method === 'tunai' && !keypad, 'gap-4': method === 'tunai' && keypad, 'gap-4.5 pb-5': method === 'qris' }"
                        class="flex min-w-0 shrink-0 grow flex-col px-4 pt-5">
                        <p x-show="totals.invalid" x-cloak class="tk-banner tk-banner--danger" role="alert">
                            <x-icon.circle-x class="ic-sm" />{{ __('A discount no longer fits its price. Fix the marked discount first.') }}
                        </p>
                        <p x-show="!keypad" :class="method === 'qris' ? 'items-center' : 'items-baseline'"
                            class="flex flex-wrap justify-between gap-x-2 rounded-xl border border-line bg-surface px-5 py-4 short:px-3 short:py-1.5">
                            <span class="font-semibold text-fg-muted"><span>{{ __('Total') }}</span><span x-show="method === 'tunai'"> · <span x-text="totals.count"></span> {{ __('items') }}</span></span>
                            <span :class="method === 'qris' ? (rupiah(totals.grand_total).length > 11 ? 'text-money-lg' : 'text-money-xl') : figureClass" class="ml-auto min-w-0 wrap-anywhere" aria-live="polite" x-text="rupiah(totals.grand_total)"></span>
                        </p>

                        <div x-show="!keypad" class="flex flex-col gap-2.5">
                            <p id="pay-method" x-show="method === 'tunai'" class="text-[15px] font-bold short:sr-only">{{ __('Payment method') }}</p>
                            <div :class="unsettled && 'opacity-85'" class="tk-paymethods" role="group" aria-labelledby="pay-method">
                                <button type="button" @click="method = 'tunai'" :aria-pressed="method === 'tunai'" class="tk-paymethod"><x-icon.banknote class="ic" />{{ __('Cash') }}</button>
                                <button type="button" @click="showQris()" :aria-pressed="method === 'qris'" class="tk-paymethod"><x-icon.qr-code class="ic" />{{ __('QRIS') }}</button>
                            </div>
                        </div>

                        <template x-if="method === 'tunai' && !keypad">
                            <div class="flex flex-col gap-2.5">
                                <p id="pay-cash" class="text-[15px] font-bold short:sr-only">{{ __('Cash received') }}</p>
                                <div :class="unsettled && 'opacity-85'" class="tk-cashgrid grid-cols-2 short:grid-cols-3" role="group" aria-labelledby="pay-cash">
                                    <template x-for="(amount, i) in suggestions" :key="amount">
                                        <button type="button" @click="paid = amount" :aria-pressed="paid === amount" class="tk-cash" x-text="i === 0 ? text.exact : angka(amount)"></button>
                                    </template>
                                    <button type="button" @click="keypad = true; keyed = ''; paid = null" class="tk-cash">{{ __('Other amount') }}</button>
                                </div>
                            </div>
                        </template>

                        <template x-if="method === 'tunai' && keypad">
                            <p class="flex justify-between gap-2 text-[15px]"><span class="text-fg-muted">{{ __('Purchase total') }}</span><b x-text="rupiah(totals.grand_total)"></b></p>
                        </template>
                        <template x-if="method === 'tunai' && keypad">
                            <div class="block rounded-lg border-2 border-primary bg-surface px-4.5 py-3.5 short:flex short:items-center short:justify-between short:gap-2 short:px-3 short:py-1.5">
                                <span class="block text-body-sm font-semibold text-fg-muted">{{ __('Customer pays') }}</span>
                                <output :class="figureClass" class="block text-right short:text-money-md" x-text="rupiah(paid ?? 0)"></output>
                            </div>
                        </template>

                        <p x-show="method === 'tunai'" :class="short && 'tk-change--short'" class="tk-change tk-change--big short:flex-wrap short:gap-x-2" aria-live="polite">
                            <span class="flex items-center gap-2"><x-icon.circle-check x-show="!short" class="ic-sm" /><x-icon.circle-x x-show="short" class="ic-sm" />{{ __('Change given') }}</span>
                            <b x-show="!short" class="ml-auto wrap-anywhere leading-11" :class="changeClass(change)" x-text="rupiah(change)"></b>
                            <b x-show="short" class="ml-auto text-right text-money-lg leading-11 short:text-money-md short:leading-11" x-text="short"></b>
                        </p>

                        <template x-if="method === 'tunai' && keypad">
                            <div class="tk-keypad mt-auto">
                                <template x-for="key in ['1', '2', '3', '4', '5', '6', '7', '8', '9', '000', '0']" :key="key">
                                    <button type="button" @click="press(key)" x-text="key" :class="key === '000' && 'alt'" class="sm:short:h-12"></button>
                                </template>
                                <button type="button" @click="press('back')" aria-label="{{ __('Delete digit') }}" class="alt grid sm:short:h-12 place-items-center"><x-icon.delete class="ic" /></button>
                            </div>
                        </template>

                        <template x-if="method === 'qris'">
                            <div class="flex flex-col gap-4.5 short:gap-2">
                                {{-- Short screens: an unsettled sale has been paid, so its message takes the room of the steps and the reference. --}}
                                <ol :class="unsettled && 'short:hidden'" class="flex flex-col gap-3 short:gap-1">
                                    <li class="flex gap-3 short:gap-2"><span aria-hidden="true" class="tk-steps"><span class="on"><b>1</b></span></span><span class="min-w-0 short:text-body-sm">{!! __('The customer scans the shop QRIS and pays :amount.', ['amount' => '<b x-text="rupiah(totals.grand_total)"></b>']) !!}</span></li>
                                    <li class="flex gap-3 short:gap-2"><span aria-hidden="true" class="tk-steps"><span class="on"><b>2</b></span></span><span class="min-w-0 short:text-body-sm">{{ __('Check the money-in notification on the shop phone or in the merchant app.') }}</span></li>
                                </ol>
                                <p class="tk-banner tk-banner--warning short:px-3 short:py-2">
                                    <x-icon.triangle-alert class="ic-sm" />
                                    <span>{!! __(':warning as proof of payment. Wait for the notification.', ['warning' => '<b>'.e(__('Do not accept a screenshot')).'</b>']) !!}</span>
                                </p>
                                <div :class="unsettled && 'short:hidden'" class="tk-field short:gap-1">
                                    <label for="pay-reference" class="short:text-body-sm">{{ __('Reference or last 4 digits (optional)') }}</label>
                                    <input id="pay-reference" type="text" x-model="reference" maxlength="32" autocomplete="off" placeholder="{{ __('e.g. 4821') }}" class="tk-input placeholder:text-fg-muted">
                                </div>
                            </div>
                        </template>
                    </fieldset>
                </div>

                <div :class="!keypad && 'bg-surface shadow-sheet'" class="shrink-0 pb-safe">
                    <div class="flex flex-col gap-1 px-4 pt-3 pb-3.5 short:py-2">
                        <p x-show="blocked && !busy" x-cloak id="finish-reason" x-text="blocked" class="text-center text-body-sm text-fg-muted"></p>
                        @include('partials.till-unsettled', ['id' => 'finish-unsettled', 'class' => 'mb-3'])
                        <button type="button" @click="method === 'qris' ? finishQris() : finish()" :aria-disabled="(blocked !== null || busy).toString()" :aria-describedby="unsettled ? 'finish-unsettled' : 'finish-reason'" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block">
                            <x-icon.check x-show="!busy" class="ic-sm" />
                            <span x-show="!busy && method === 'tunai'">{{ __('Finish') }}</span>
                            <span x-show="!busy && method === 'qris'" x-cloak>{{ __('The money is in the bank app') }}</span>
                            <span x-show="busy" class="flex items-center gap-2"><x-icon.refresh-cw class="ic-sm motion-safe:animate-spin" />{{ __('Sending…') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            {{-- Transaksi berhasil. --}}
            <div x-show="view === 'done'" x-cloak class="flex min-h-0 flex-1 flex-col bg-canvas">
                <div class="flex min-h-0 flex-1 flex-col items-center gap-3 overflow-y-auto px-6 pt-10 pb-3 text-center short:gap-2 short:pt-3">
                    <span class="grid size-22 shrink-0 place-items-center rounded-full bg-success-subtle text-success short:size-14"><x-icon.check class="size-12 short:size-8" /></span>
                    <h2 class="mt-2 text-[24px] leading-[30px] font-extrabold short:mt-0">{{ __('Sale complete') }}</h2>
                    <div class="text-fg-muted">
                        <p class="text-[15px]" x-text="doneSummary"></p>
                        <p class="text-body-sm" x-text="done?.number"></p>
                    </div>
                    <template x-if="done?.method === 'tunai'">
                        <div class="mt-5 w-full rounded-xl border border-line bg-surface p-5 short:mt-0 short:p-2">
                            <p class="text-[15px] font-semibold text-fg-muted">{{ __('Change for the customer') }}</p>
                            <p :class="changeClass(done.change)" class="mt-1 wrap-anywhere short:mt-0" x-text="rupiah(done.change)"></p>
                        </div>
                    </template>
                    <div class="mt-2 grid w-full grid-cols-2 gap-2.5 short:mt-0">
                        <button type="button" @click="print()" class="tk-btn tk-btn--secondary tk-btn--lg px-2 text-[16px]"><x-icon.printer class="ic-sm" />{{ __('Print receipt') }}</button>
                        <button type="button" popovertarget="till-share" class="tk-btn tk-btn--secondary tk-btn--lg px-2 text-[16px]"><x-icon.message-circle class="ic-sm" />{{ __('Send WA') }}</button>
                    </div>
                    <p x-show="done?.offline" x-cloak class="mt-1 flex items-center gap-1.5 text-body-sm font-semibold text-warning short:mt-0"><x-icon.clock class="ic-xs" />{{ __('Not sent yet') }}</p>
                    <p x-show="!done?.offline" class="mt-1 flex items-center gap-1.5 text-body-sm text-fg-muted short:mt-0"><x-icon.circle-check class="ic-xs text-success" />{{ __('Saved and sent to the server') }}</p>
                </div>
                <div class="shrink-0 pb-safe">
                    <div class="px-4 pt-3 pb-3.5">
                        <button type="button" @click="nextSale()" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block"><x-icon.plus class="ic-sm" />{{ __('New sale') }}</button>
                    </div>
                </div>
            </div>
        </aside>
    </div>

    @include('partials.till-discount')

    {{-- SCAN-4: the camera, full screen. Not a <dialog> or popover, so scans through it follow the till's own rules. --}}
    <div x-show="cameraOn" x-cloak x-trap.noscroll="cameraOn" @keydown.escape.window="closeCamera()" role="dialog" aria-modal="true" aria-label="{{ __('Scan with camera') }}"
        class="fixed inset-0 z-40 flex flex-col bg-surface">
        {{-- The viewfinder is dark in both themes; the panel under it follows the till. --}}
        <div data-theme="dark" class="flex min-h-0 flex-1 flex-col bg-canvas text-fg">
        <div class="flex shrink-0 items-center justify-between gap-2 p-3 short:py-1">
            <button type="button" @click="closeCamera()" aria-label="{{ __('Close camera') }}" class="tk-iconbtn border-transparent bg-fg/12 text-fg">
                <x-icon.x class="ic" />
            </button>
            <h2 class="text-[15px] font-semibold">{{ __('Scan barcode') }}</h2>
            <button type="button" @click="toggleSound()" :aria-label="muted ? text.sound_unmute : text.sound_mute" class="tk-iconbtn border-transparent bg-fg/12 text-fg">
                <x-icon.volume-2 x-show="!muted" class="ic" /><x-icon.volume-x x-show="muted" x-cloak class="ic" />
            </button>
        </div>
        <div class="relative min-h-0 flex-1 overflow-hidden">
            <video x-ref="cameraVideo" muted playsinline class="absolute inset-0 size-full object-cover"></video>
            <div aria-hidden="true" class="pointer-events-none absolute inset-0 grid place-items-center">
                <div class="relative h-[170px] w-[280px] rounded-lg border-3 border-accent shadow-[0_0_0_999px_var(--takar-scrim)]">
                    <div class="absolute inset-x-4 top-1/2 h-0.5 bg-accent"></div>
                </div>
            </div>
        </div>
        <p class="shrink-0 px-8 pt-3 pb-8 text-center text-[15px] short:pt-2 short:pb-7">{{ __('Point the camera at a barcode. The product goes straight into the cart.') }}</p>
        </div>
        <div class="relative -mt-5 shrink-0 rounded-t-xl bg-surface pb-safe text-fg">
            <div class="mx-auto flex max-w-md flex-col gap-3 px-4 pt-4">
                <div role="status">
                    <div x-show="lastScan" class="tk-banner tk-banner--success items-center">
                        <x-icon.circle-check class="ic-sm" />
                        <span class="min-w-0 flex-1 wrap-anywhere"><b x-text="lastScan?.name"></b> <span x-text="'· ' + text.scan_last.replace(':unit', () => lastScan?.unit.name)"></span> <span x-text="'· ' + text.scan_total.replace(':count', unitQty(lastScan?.unit.id)).replace(':unit', () => lastScan?.unit.name)"></span></span>
                        <button type="button" @click="undoScan()" class="tk-btn tk-btn--ghost -my-1 h-11 text-success">{{ __('Undo') }}</button>
                    </div>
                </div>
                {{-- No role=status on the count: the cart bar behind already announces it. --}}
                <div x-show="totals.count > 0" class="tk-cartbar p-0 pb-3.5 shadow-none">
                    <button type="button" @click="closeCamera(); view = 'cart'" class="tk-cartbar__count">
                        <span class="tk-count" x-text="totals.count"></span> <span>{{ __('items') }}</span><x-icon.chevron-up class="ic-sm" />
                    </button>
                    <button type="button" @click="closeCamera(); pay()" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--split min-w-0 flex-wrap content-center">
                        <span>{{ __('Pay') }}</span> <span x-text="rupiah(totals.grand_total)"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- OFF-9, OFF-11: the sales on this device, opened from the status in the app bar and from the menu. Sent sales are not kept, so none is listed. --}}
    <div id="till-status" popover role="dialog" aria-modal="true" aria-labelledby="till-status-title" x-data="{ open: false }" @toggle="open = $event.newState === 'open'; open && refreshOutbox()" x-trap.noscroll.noreturn="open"
        class="tk-sheet inset-x-0 top-auto bottom-0 m-0 h-auto max-h-sheet w-full max-w-full scroll-pb-32 overflow-y-auto border-0 pb-0 text-fg backdrop:bg-scrim sm:inset-0 sm:m-auto sm:h-fit sm:w-120 sm:rounded-xl">
        <div class="tk-sheet__handle short:mb-1 sm:hidden"></div>
        <div class="mb-3 flex items-center justify-between gap-2 short:mb-1">
            <h2 id="till-status-title" tabindex="-1" class="tk-sheet__title">{{ __('Sales on this device') }}</h2>
            <button type="button" popovertarget="till-status" popovertargetaction="hide" aria-label="{{ __('Close') }}" class="tk-iconbtn tk-iconbtn--plain">
                <x-icon.x class="ic" />
            </button>
        </div>
        <div class="flex flex-col gap-3 short:gap-2">
            <p x-show="!window.isSecureContext" x-cloak role="alert" class="tk-banner tk-banner--danger">
                <x-icon.triangle-alert class="ic-sm" />{{ __('This page is not open over HTTPS, so offline selling, the camera scanner and Bluetooth printing are off. Open the till with an https:// address.') }}
            </p>
            <div x-show="syncState === 'signin'" x-cloak role="alert" class="tk-banner tk-banner--danger">
                <x-icon.lock class="ic-sm" />
                <div class="min-w-0">
                    <p>{{ __('The session has ended. Sign in again so the sales can be sent.') }}</p>
                    {{-- A new tab while there are goods in the cart: leaving this page would lose them, and an unsettled sale with its key (SELL-4). --}}
                    <a href="{{ route('login') }}" :target="lines.length ? '_blank' : null" rel="noopener" class="flex h-11 items-center font-semibold underline underline-offset-4">{{ __('Sign in again') }}</a>
                </div>
            </div>
            <p x-show="!persisted" x-cloak class="tk-banner tk-banner--warning">
                <x-icon.triangle-alert class="ic-sm" />{{ __('The browser did not allow lasting storage. Unsent sales can be lost when the phone runs short of space.') }}
            </p>
            <div x-show="counts.rejected" x-cloak class="tk-banner tk-banner--danger">
                <x-icon.circle-x class="ic-sm" />
                <p><b x-text="text.rejected_banner.replace(':count', counts.rejected)"></b> {{ __('The Owner will follow up. Its goods are not counted in reports.') }}</p>
            </div>

            <div>
                <ul x-show="unsentList.length" x-cloak aria-label="{{ __('Not sent yet') }}">
                    <template x-for="sale in unsentList" :key="sale.key">
                        <li class="flex justify-between gap-3 border-t border-line py-3 short:py-1.5">
                            <span class="min-w-0"><span class="block font-semibold" x-text="receiptNumber(sale.key)"></span><span class="block text-body-sm text-fg-muted" x-text="saleMeta(sale)"></span></span>
                            <span class="flex shrink-0 flex-col items-end gap-1"><b class="text-money-sm" x-text="rupiah(sale.body.client_total)"></b><span class="tk-badge tk-badge--warning"><x-icon.clock class="ic-xs" />{{ __('Not sent yet') }}</span></span>
                        </li>
                    </template>
                </ul>
                <ul x-show="rejectedList.length" x-cloak aria-label="{{ __('Rejected') }}">
                    <template x-for="sale in rejectedList" :key="sale.key">
                        <li class="border-t border-line py-3">
                            <div class="flex justify-between gap-3">
                                <span class="min-w-0"><span class="block font-semibold" x-text="receiptNumber(sale.key)"></span><span class="block text-body-sm text-fg-muted" x-text="saleMeta(sale)"></span></span>
                                <span class="flex shrink-0 flex-col items-end gap-1"><b class="text-money-sm" x-text="rupiah(sale.body.client_total)"></b><span class="tk-badge tk-badge--danger"><x-icon.circle-x class="ic-xs" />{{ __('Rejected') }}</span></span>
                            </div>
                            <p class="mt-1 text-body-sm text-danger" x-text="text['rejected_' + sale.reason] ?? text.rejected_invalid_payload"></p>
                            {{-- Confirmed in place: the row is already inside a sheet, so no second sheet opens over it. --}}
                            <button type="button" x-show="dismissing !== sale.key" @click="dismissing = sale.key; $nextTick(() => $el.nextElementSibling.querySelector('button').focus())"
                                class="tk-btn tk-btn--ghost h-11 px-0 text-danger">
                                <x-icon.trash-2 class="ic-sm" />{{ __('Remove from this device') }}
                            </button>
                            <div x-show="dismissing === sale.key" x-cloak role="group" :aria-label="receiptNumber(sale.key)" class="mt-2 flex flex-col gap-2 rounded-md bg-danger-subtle p-3">
                                <p class="text-body text-danger">{{ __('Remove this sale from this device? It stays rejected and is not counted in reports.') }}</p>
                                <div class="flex gap-2">
                                    <button type="button" @click="dismissing = null" class="tk-btn tk-btn--secondary flex-1">{{ __('Cancel') }}</button>
                                    <button type="button" @click="dismissRejected(sale.key)" class="tk-btn tk-btn--danger flex-1">{{ __('Delete') }}</button>
                                </div>
                            </div>
                        </li>
                    </template>
                </ul>
            </div>

            <p class="text-body-sm text-fg-muted"><span>{{ __('Product data') }}</span> · <span x-text="when(catalog.generated_at)"></span></p>
            <p x-show="staleHours" x-cloak class="tk-banner tk-banner--warning"><x-icon.clock class="ic-sm" />{{ __('More than 24 hours old: prices and stock may have changed. Selling is still allowed.') }}</p>
            <p class="tk-banner tk-banner--neutral"><x-icon.info class="ic-sm" />{{ __('Do not clear the browser data: unsent sales are kept only on this device.') }}</p>
        </div>
        {{-- Stuck to the foot of the sheet: with a few sales waiting it would otherwise be out of sight on a short phone. --}}
        <div :class="counts.unsent && 'border-t border-line'" class="sticky bottom-0 -mx-4 mt-3 flex flex-col gap-2 bg-surface px-4 pt-3 short:mt-2 short:pt-2 pb-[calc(12px+var(--safe-bottom))]">
            <p id="send-reason" x-show="counts.unsent && !online" x-cloak class="text-center text-body-sm text-fg-muted" x-text="counts.unsent && !online ? text.needs_connection : ''"></p>
            <button type="button" x-show="counts.unsent" x-cloak @click="sendNow()" :disabled="!canSend" aria-describedby="send-reason" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block">
                <x-icon.refresh-cw class="ic-sm" />{{ __('Send now') }}
            </button>
        </div>
    </div>

    {{-- RCPT-4: the receipt as WhatsApp text. The number is optional, has no name or x-model, and is cleared when the sheet closes (PRIV-1). --}}
    <div id="till-share" popover role="dialog" aria-modal="true" aria-labelledby="till-share-title" x-data="{ open: false }" @toggle="open = $event.newState === 'open'; open || clearShare()" x-trap.noscroll.noreturn="open"
        class="tk-sheet inset-x-0 top-auto bottom-0 m-0 h-auto max-h-sheet w-full max-w-full overflow-y-auto border-0 pb-[calc(20px+var(--safe-bottom))] text-fg backdrop:bg-scrim sm:inset-0 sm:m-auto sm:h-fit sm:w-120 sm:rounded-xl">
        <div class="tk-sheet__handle sm:hidden"></div>
        <div class="mb-3 flex items-center justify-between gap-2">
            <h2 id="till-share-title" class="tk-sheet__title">{{ __('Send receipt by WhatsApp') }}</h2>
            <button type="button" popovertarget="till-share" popovertargetaction="hide" aria-label="{{ __('Close') }}" class="tk-iconbtn tk-iconbtn--plain">
                <x-icon.x class="ic" />
            </button>
        </div>
        <div class="flex flex-col gap-3.5">
            <div class="tk-field">
                <label for="share-number">{{ __('Buyer WA number (optional)') }}</label>
                <input id="share-number" x-ref="shareNumber" type="tel" inputmode="tel" autocomplete="off" placeholder="0812 3456 7890" @input="shareError = false" :aria-invalid="shareError.toString()" aria-describedby="share-hint" class="tk-input placeholder:text-fg-muted">
                <p id="share-hint" :class="shareError ? 'text-danger font-semibold' : 'tk-field__hint'" class="text-body-sm" role="status"
                    x-text="shareError ? text.share_invalid : text.share_hint"></p>
            </div>
            <button type="button" @click="share()" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block"><x-icon.message-circle class="ic-sm" />{{ __('Open WhatsApp') }}</button>
        </div>
    </div>

    {{-- Menu: Tutup kasir and sign-out stay reachable from the till; the Owner also gets back to Beranda. --}}
    <div id="till-menu" popover role="dialog" aria-modal="true" aria-labelledby="till-menu-title" x-data="{ open: false }" @toggle="open = $event.newState === 'open'; refreshResult = null" x-trap.noscroll.noreturn="open"
        class="tk-sheet inset-x-0 top-auto bottom-0 m-0 h-auto max-h-sheet w-full max-w-full overflow-y-auto border-0 pb-[calc(20px+var(--safe-bottom))] short:pb-[calc(8px+var(--safe-bottom))] text-fg backdrop:bg-scrim sm:inset-0 sm:m-auto sm:h-fit sm:w-120 sm:rounded-xl">
        <div class="tk-sheet__handle short:mb-1 sm:hidden"></div>
        <div class="mb-3 flex items-center justify-between gap-2 short:mb-1">
            <h2 id="till-menu-title" class="tk-sheet__title">{{ __('Till menu') }}</h2>
            <button type="button" popovertarget="till-menu" popovertargetaction="hide" aria-label="{{ __('Close') }}" class="tk-iconbtn tk-iconbtn--plain">
                <x-icon.x class="ic" />
            </button>
        </div>
        <div class="flex items-center gap-3 px-1 pb-3.5 short:pb-1">
            <span class="tk-avatar size-11" x-text="catalog.user.name.trim().split(/\s+/, 2).map((word) => word[0].toUpperCase()).join('')">{{ auth()->user()->initials() }}</span>
            <span class="min-w-0"><b class="block text-[17px] wrap-anywhere" x-text="catalog.user.name">{{ auth()->user()->name }}</b><span class="text-body-sm text-fg-muted" x-text="catalog.user.role === 'owner' ? text.owner : text.cashier">@can('owner'){{ __('Owner') }}@else{{ __('Cashier') }}@endcan</span></span>
        </div>
        <nav aria-label="{{ __('Menu') }}">
            @can('owner')
            <a href="{{ route('home') }}" @click="needsConnection($event, 'owner')" class="tk-row w-full px-1 py-3.5 short:py-0.5 text-left">
                <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.house class="ic-sm" /></span>
                <span class="tk-row__text"><span class="tk-row__title">{{ __('Home') }}</span></span>
                <x-icon.chevron-right class="ic-sm text-fg-muted" />
            </a>
            @endcan
            <a href="{{ route('closing') }}" @click="needsConnection($event, 'closing')" class="tk-row w-full px-1 py-3.5 short:py-0.5 text-left">
                <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.wallet class="ic-sm" /></span>
                <span class="tk-row__text"><span class="tk-row__title">{{ __('Day closing') }}</span><span class="tk-row__sub">{{ __('Count the money in the drawer') }}</span></span>
                <x-icon.chevron-right class="ic-sm text-fg-muted" />
            </a>
            {{-- Closed and opened by hand: with popovertarget the sheet would stack on this menu. --}}
            <button type="button" @click="document.getElementById('till-menu').hidePopover(); document.getElementById('till-status').showPopover()" class="tk-row w-full px-1 py-3.5 short:py-0.5 text-left">
                <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.receipt class="ic-sm" /></span>
                <span class="tk-row__text"><span class="tk-row__title">{{ __('Sales on this device') }}</span>
                    <span class="tk-row__sub" x-text="[counts.unsent && text.status_unsent.replace(':count', counts.unsent), counts.rejected && text.status_rejected.replace(':count', counts.rejected)].filter(Boolean).join(' · ') || text.nothing_waiting"></span></span>
                <x-icon.chevron-right class="ic-sm text-fg-muted" />
            </button>
            {{-- SCAN-3: scan sounds, per device. The whole row is the switch. --}}
            <button type="button" role="switch" @click="toggleSound()" :aria-checked="(!muted).toString()" class="tk-row w-full px-1 py-3.5 short:py-0.5 text-left">
                <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.volume-2 class="ic-sm" /></span>
                <span class="tk-row__text"><span class="tk-row__title">{{ __('Scan sound') }}</span><span class="tk-row__sub">{{ __('Beep when a barcode is read') }}</span></span>
                <span aria-hidden="true" class="tk-switch"></span>
            </button>
            {{-- KasirGelap: the till only, off until chosen on this device. --}}
            <button type="button" role="switch" @click="toggleDark()" :aria-checked="dark.toString()" class="tk-row w-full px-1 py-3.5 short:py-0.5 text-left">
                <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.moon class="ic-sm" /></span>
                <span class="tk-row__text"><span class="tk-row__title">{{ __('Dark theme') }}</span></span>
                <span aria-hidden="true" class="tk-switch"></span>
            </button>
            <div class="tk-row px-1 py-3.5 short:py-0.5">
                <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.refresh-cw class="ic-sm" /></span>
                <span class="tk-row__text">
                    <span class="tk-row__title">{{ __('Product data') }}</span>
                    <span class="tk-row__sub" :class="!!staleHours && 'text-warning'" x-text="dataAge"></span>
                    <span role="status" class="tk-row__sub" :class="refreshResult === 'ok' ? 'text-success' : 'text-danger'" x-text="refreshResult ? text['refresh_' + refreshResult] : ''"></span>
                </span>
                <button type="button" @click="refreshData()" :disabled="refreshing" class="tk-btn tk-btn--ghost h-11">{{ __('Update') }}</button>
            </div>
        </nav>
        {{-- The unsent guard (capture phase) speaks first; with nothing unsent, offline sign-out is refused like other server actions. --}}
        <form method="POST" action="{{ route('logout') }}" data-unsent-guard="{{ __('Cannot sign out: :count sales not sent yet.') }}" @submit="needsConnection($event, 'signout')" class="border-t border-line pt-3.5 short:pt-2">
            @csrf
            <p x-show="counts.unsent" x-cloak class="mb-2 flex items-center gap-1.5 text-body-sm text-warning"><x-icon.triangle-alert class="ic-xs" /><span id="signout-unsent" x-text="counts.unsent ? text.signout_unsent.replace(':count', counts.unsent) : ''"></span></p>
            <button type="submit" aria-describedby="signout-unsent" class="tk-btn tk-btn--secondary tk-btn--block">
                <x-icon.log-out class="ic-sm" />{{ __('Sign out') }}
            </button>
            <x-unsent-refusal class="mt-2" />
        </form>
    </div>
</div>

<script type="application/json" id="till-catalog">@json($catalog)</script>
@php
    $tillText = [
        'stock' => __('Not enough stock for :name.'),
        'quantity' => __('Quantities are whole numbers.'),
        'promo' => __('A promo item cannot get another discount.'),
        'discount_limit' => __('The maximum discount is :percent.'),
        'invalid_discount' => __('The discount is more than the amount it applies to.'),
        'invalid_number' => __('Enter a number.'),
        'short' => __('Short :amount'),
        'qris_unconfirmed' => __('Tick that the money is in the bank app first.'),
        'owner' => __('Owner'),
        'cashier' => __('Cashier'),
        'maybe_recorded' => __('The server has not answered. The sale may already be recorded. Tap again, do not change the cart.'),
        'kept_in_cart' => __('The goods are still in the cart. Empty it if this is another customer.'),
        'signin_retry' => __('Sign in again in a new tab, come back here, then tap again.'),
        'total_changed' => __('The total is now :amount. Compare it with the money received.'),
        'not_sent' => __('The sale was not saved. Try again.'),
        'not_sent_signin' => __('The sale was not saved. Try again.').' '.__('The session has ended. Sign in again so the sales can be sent.'),
        'no_connection' => __('No connection to the server. The sale is still in the cart; try again.'),
        'removed' => __('Removed'),
        'emptied' => __('Cart emptied'),
        'stock_adjusted' => __('Not enough stock, now in the cart: :items.'),
        'not_sold' => __('No longer sold: :items.'),
        'discount_newer' => __('The newer discount is kept.'),
        'discount_dropped' => __('A discount that no longer applies was removed.'),
        'discount_max' => __('At most :percent for a Kasir (:amount).'),
        'price_after' => __('Price after discount'),
        'total_after' => __('Total after discount'),
        'add' => __('Add'),
        'edit' => __('Edit'),
        'exact' => __('Exact cash'),
        'locked' => __('The sale is being sent. The cart cannot change now.'),
        'fix_discount' => __('A discount no longer fits its price. Fix the marked discount first.'),
        'scan_added' => __(':name · 1 :unit added'),
        'scan_last' => __('1 :unit added'),
        'sound_mute' => __('Turn scan sound off'),
        'sound_unmute' => __('Turn scan sound on'),
        'cash' => __('Cash'),
        'qris' => __('QRIS'),
        'items_count' => __(':count items'),
        'scan_unknown' => __('Barcode :code is not registered'),
        'scan_inactive' => __('Product is inactive'),
        'scan_out_of_stock' => __('No stock left'),
        'scan_dialog' => __('Close the open window first. The scan was ignored.'),
        'scan_locked' => __('The cart cannot change now. The scan was ignored.'),
        'camera_error' => __('The camera could not be opened. Check the camera permission.'),
        'no_match' => __('No “:query” found'),
        'no_products' => __('No products match.'),
        'stock_low' => __('Left :count'),
        'stock_out' => __('Out of stock'),
        'add_one' => __('Add 1 :unit :name'),
        'in_cart' => __('in the cart'),
        'nothing_waiting' => __('Nothing waiting'),
        'signout_unsent' => __('You cannot sign out yet: :count sales not sent.'),
        'rejected_banner' => __(':count sales rejected by the server.'),
        'data_now' => __('Updated just now'),
        'data_minutes' => __('Updated :count minutes ago'),
        'data_hours' => __('Updated :count hours ago'),
        'data_at' => __('Data updated :time'),
        'refresh_ok' => __('Product data updated.'),
        'refresh_failed' => __('Could not update. Check the connection.'),
        'refresh_gone' => __('Product data updated. Some goods left the cart.'),
        'refresh_locked' => __('The sale is being sent. The cart cannot change now.'),
        'refresh_unsettled' => __('The server has not answered. The sale may already be recorded. Tap again, do not change the cart.'),
        'refresh_signin' => __('The session has ended. Sign in again so the sales can be sent.'),
        'more' => __('+:count more'),
        'lines_gone' => __('No longer sold, taken out of the cart: :items.'),
        'scan_total' => __('now :count :unit'),
        'online' => __('Online'),
        'offline' => __('Offline'),
        'status_unsent' => __(':count not sent yet'),
        'status_sending' => __('Sending :count…'),
        'status_retrying' => __(':count not sent, retrying…'),
        'status_rejected' => __(':count rejected'),
        'status_stale' => __('Data :hours hours old'),
        'status_signin' => __('Sign in again'),
        'status_insecure' => __('Offline off: open with https'),
        'needs_connection' => __('This needs a connection. Try again when you are online.'),
        'share_hint' => __('Leave it blank to choose the contact in WhatsApp. The number is not saved.'),
        'share_invalid' => __('Enter a valid mobile number, for example 0812 3456 7890.'),
        'print_offline' => __('Until it is sent, this sale prints over Bluetooth only.'),
        // OFF-9: why the server rejected a sale, by its reason_code.
        ...collect(\App\Http\Controllers\Api\SyncSalesController::MESSAGES)->mapWithKeys(fn ($message, $code) => ["rejected_$code" => __($message)])->all(),
    ];
@endphp
<script type="application/json" id="till-text">@json($tillText)</script>
@livewireScripts
</body>
</html>
