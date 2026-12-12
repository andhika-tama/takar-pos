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
            body { width: 48mm; margin: 0; background: var(--takar-surface); }
        }
    </style>
</head>
<body class="bg-canvas font-sans text-body text-fg antialiased">
<main class="mx-auto flex min-h-dvh max-w-100 flex-col items-center gap-4 px-4 py-6 print:p-0">
    <h1 class="sr-only print:hidden">{{ __('Receipt') }}</h1>
    <div class="print:hidden flex w-full gap-2">
        <a href="{{ route('home') }}" class="flex h-12 flex-1 items-center justify-center gap-2 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">
            <x-icon.arrow-left class="size-5" />{{ __('Back') }}
        </a>
        <button type="button" data-print-receipt data-lines="{{ json_encode($lines) }}" class="flex h-12 flex-1 items-center justify-center gap-2 rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong">
            <x-icon.printer class="size-5" />{{ __('Print receipt') }}
        </button>
    </div>

    {{-- Border and padding sit on the wrapper: the <pre> must stay exactly 48 mm for 32 columns. --}}
    <div class="rounded-md border border-line bg-surface p-4 print:rounded-none print:border-0 print:p-0">
        @php($text = collect($lines)->map(fn ($line) => \App\Support\Receipt::isTotal($line) ? '<span class="receipt-total">'.e($line).'</span>' : e($line))->implode("\n"))
        <pre class="receipt bg-surface font-mono text-ink">{!! $text !!}</pre>
    </div>
</main>
</body>
</html>
