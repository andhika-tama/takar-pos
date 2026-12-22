{{-- RCPT-1: the 58 mm receipt. The lines come from App\Support\Receipt, padded in PHP, never in HTML tables. --}}
<!doctype html>
<html lang="id">
<head>
    @include('partials.head', ['title' => __('Receipt')])
    <style>
        @page { size: 58mm auto; margin: 0; }
        .receipt { width: 48mm; margin: 0; font-size: 9px; font-weight: 700; line-height: 1.35; }
        .receipt-total { font-size: 18px; line-height: 1.2; }
        @media print {
            body { width: 48mm; margin: 0; background: #fff; }
            .receipt-paper, .receipt { background: #fff; }
        }
    </style>
</head>
<body class="bg-canvas font-sans text-body text-fg antialiased">
<main class="mx-auto flex min-h-dvh max-w-100 flex-col items-center print:p-0">
    <header class="print:hidden sticky top-0 z-20 flex h-14 w-full flex-none items-center gap-1 border-b border-line bg-surface px-2">
        <a href="{{ route('home') }}" aria-label="{{ __('Back') }}" class="tk-iconbtn tk-iconbtn--plain"><x-icon.chevron-left class="ic" /></a>
        <h1 class="min-w-0 flex-1 truncate text-title">{{ __('Receipt') }} {{ $number }}</h1>
    </header>

    {{-- Border and padding sit on the wrapper: the <pre> must stay exactly 48 mm for 32 columns. --}}
    <div class="receipt-paper my-6 border border-line bg-surface p-4 print:my-0 print:border-0 print:p-0">
        @php($text = collect($lines)->map(fn ($line) => \App\Support\Receipt::isTotal($line) ? '<span class="receipt-total">'.e($line).'</span>' : e($line))->implode("\n"))
        <pre class="receipt bg-surface font-mono text-ink">{!! $text !!}</pre>
    </div>

    <div class="print:hidden sticky bottom-0 mt-auto w-full bg-surface px-4 pt-3 pb-[calc(14px+var(--safe-bottom))] shadow-sheet">
        <button type="button" data-print-receipt data-lines="{{ json_encode($lines) }}" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block">
            <x-icon.printer class="ic-sm" />{{ __('Print (Bluetooth)') }}
        </button>
    </div>
</main>
</body>
</html>
