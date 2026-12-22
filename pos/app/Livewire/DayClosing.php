<?php

namespace App\Livewire;

use App\Actions\CloseDay;
use App\Actions\ReopenDay;
use App\Models\DayClosing as Closing;
use App\Models\RejectedSync;
use App\Models\ShopSetting;
use App\Models\StockGap;
use App\Support\ClosingDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * CLOSE-1..CLOSE-5, RPT-3: tutup kasir for Owner and Kasir. Blind: until the count is locked, no public property and
 * nothing rendered holds the expected cash or the day's totals. The Kasir closes today only; the Owner starts at the list of
 * the last seven days and opens a date from there.
 */
class DayClosing extends Component
{
    /** Empty: the Owner's list. */
    #[Url]
    public string $business_date = '';

    public $opening_float = 0;

    public $counted_cash = '';

    public string $note = '';

    public $qris_merchant_total = '';

    public bool $confirming = false;

    public bool $reopening = false;

    public string $reopen_reason = '';

    public function mount(): void
    {
        if (Gate::denies('owner')) {
            $this->business_date = $this->today();
        }
        $this->opening_float = ShopSetting::current()->default_opening_float;
    }

    public function updatedBusinessDate(): void
    {
        $this->resetErrorBag();
        $this->confirming = $this->reopening = false;
        // A count typed for one date must not be locked against another.
        $this->counted_cash = $this->qris_merchant_total = $this->note = '';
    }

    public function confirm(): void
    {
        $this->validateCount();
        $this->confirming = true;
    }

    public function cancel(): void
    {
        $this->confirming = $this->reopening = false;
    }

    public function close(): void
    {
        $this->confirming = false;
        $data = $this->validateCount();

        app(CloseDay::class)->handle(CarbonImmutable::parse($this->date()), (int) $data['opening_float'], (int) $data['counted_cash'],
            $data['note'], auth()->user(), filled($data['qris_merchant_total']) ? (int) $data['qris_merchant_total'] : null);
    }

    public function saveMerchantQris(): void
    {
        Gate::authorize('owner');
        $data = $this->validate(['qris_merchant_total' => ['required', 'integer', 'min:0', 'max:1000000000']]);

        $this->openClosing()->recordMerchantQris((int) $data['qris_merchant_total'], auth()->user());
    }

    public function confirmReopen(): void
    {
        Gate::authorize('owner');
        $this->resetErrorBag();
        $this->reopening = true;
    }

    public function reopen(): void
    {
        Gate::authorize('owner');
        $this->resetErrorBag();
        app(ReopenDay::class)->handle($this->openClosing(), $this->reopen_reason, auth()->user());
        $this->reset('reopening', 'reopen_reason', 'counted_cash', 'note', 'qris_merchant_total');
    }

    /** @return array<string, mixed> */
    private function validateCount(): array
    {
        return $this->validate([
            'opening_float' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'counted_cash' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'note' => ['nullable', 'string', 'max:500'],
            'qris_merchant_total' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ]);
    }

    private function today(): string
    {
        return now(ShopSetting::current()->time_zone)->toDateString();
    }

    /** A Kasir's date is always today, whatever the browser sends. An Owner's must be a real day, not after today; else today. */
    private function date(): string
    {
        $date = $this->business_date;
        $today = $this->today();
        // Carbon rolls 2026-02-30 over to March, hence the way back to the same text. PostgreSQL has no year 0.
        $valid = Gate::allows('owner') && CarbonImmutable::canBeCreatedFromFormat($date, 'Y-m-d')
            && CarbonImmutable::createFromFormat('!Y-m-d', $date)->toDateString() === $date
            && $date >= '0001-01-01' && $date <= $today;

        return $valid ? $date : $today;
    }

    private function closing(): ?Closing
    {
        return Closing::with(['countedBy:id,name', 'qrisRecordedBy:id,name'])->where('business_date', $this->date())->whereNull('reopened_at')->first();
    }

    /** The open closing of the date, or a refusal when someone reopened it while this page was open. */
    private function openClosing(): Closing
    {
        $closing = $this->closing();
        if (! $closing) {
            $this->reopening = false;
            // business_date: its notice shows on either step, and the result step is gone once the closing is reopened.
            throw ValidationException::withMessages(['business_date' => __('This closing is already reopened.')]);
        }

        return $closing;
    }

    public function render(): View
    {
        $settings = ShopSetting::current();
        if ($this->business_date === '' && Gate::allows('owner')) {
            return view('livewire.day-closing-list', [
                'days' => ClosingDays::lastSevenDays(),
                'unclosed' => ClosingDays::unclosedYesterday(),
                'today' => $this->today(),
            ])->title(__('Day closing'));
        }

        $closing = $this->closing();

        return view('livewire.day-closing', [
            'closing' => $closing,
            // Only once the count is locked: before that nothing about the day's money leaves the server (CLOSE-2).
            'totals' => $closing?->totals(),
            'late' => $closing?->lateTunai(),
            // Ruling M4-14: unresolved offline problems, whole-shop counts, shown only when above zero.
            'gaps' => $closing ? StockGap::openCount() : 0,
            'rejected' => $closing ? RejectedSync::openCount() : 0,
            'ownerWhatsapp' => $settings->owner_whatsapp,
            'date' => CarbonImmutable::parse($this->date()),
            'isToday' => $this->date() === $this->today(),
            'timeZone' => $settings->time_zone,
        ])->title(__('Day closing'));
    }
}
