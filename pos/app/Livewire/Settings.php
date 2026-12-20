<?php

namespace App\Livewire;

use App\Models\DiscountLimitChange;
use App\Models\ShopSetting;
use App\Rules\WhatsAppNumber;
use App\Support\DiscountLimit;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;

/** The shop's settings. Percentages are typed as "11,5" and stored as basis points (1150). */
class Settings extends Component
{
    public const TIME_ZONES = ['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura'];

    public string $business_name = '';

    public string $address = '';

    public string $time_zone = 'Asia/Jakarta';

    public bool $tax_enabled = false;

    public string $tax_rate = '';

    public $service_level = 90;

    public $review_period_days = 7;

    public string $min_margin = '';

    public $default_opening_float = 0;

    public string $owner_whatsapp = '';

    public string $max_manual_discount = '';

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function mount(): void
    {
        $settings = ShopSetting::current();

        $this->fill($settings->only('business_name', 'time_zone', 'tax_enabled', 'service_level', 'review_period_days', 'default_opening_float'));
        $this->address = $settings->address ?? '';
        $this->owner_whatsapp = $settings->owner_whatsapp ?? '';
        $this->tax_rate = self::percent($settings->tax_rate_bp);
        $this->min_margin = self::percent($settings->min_margin_bp);
        $this->max_manual_discount = self::percent(DiscountLimit::at(now()));
    }

    public function save(): void
    {
        $percent = function (string $attribute, mixed $value, Closure $fail) {
            if (self::basisPoints((string) $value) === null) {
                $fail(__('Enter a percentage from 0 to 100, such as 11 or 11,5.'));
            }
        };

        $data = $this->validate([
            'business_name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'time_zone' => ['required', Rule::in(self::TIME_ZONES)],
            'tax_enabled' => ['boolean'],
            'tax_rate' => ['required', $percent],
            'service_level' => ['required', Rule::in([90, 95])],
            'review_period_days' => ['required', 'integer', 'min:1', 'max:90'],
            'min_margin' => ['required', $percent],
            'max_manual_discount' => ['required', $percent],
            'default_opening_float' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'owner_whatsapp' => ['nullable', 'string', new WhatsAppNumber],
        ]);

        DB::transaction(function () use ($data) {
            ShopSetting::current()->update([
                ...Arr::except($data, ['tax_rate', 'min_margin', 'max_manual_discount']),
                'service_level' => (int) $data['service_level'],
                'review_period_days' => (int) $data['review_period_days'],
                'default_opening_float' => (int) $data['default_opening_float'],
                'address' => $data['address'] ?: null,
                'owner_whatsapp' => $data['owner_whatsapp'] ? WhatsAppNumber::normalize($data['owner_whatsapp']) : null,
                'tax_rate_bp' => self::basisPoints($data['tax_rate']),
                'min_margin_bp' => self::basisPoints($data['min_margin']),
            ]);

            // PROMO-7: a changed limit adds a history row; the same value writes nothing.
            $limitBp = self::basisPoints($data['max_manual_discount']);
            if ($limitBp !== DiscountLimit::at(now())) {
                DiscountLimitChange::create(['limit_bp' => $limitBp, 'effective_at' => now(), 'created_by' => auth()->id()]);
            }
        });

        session()->flash('saved', __('Settings saved.'));
    }

    public function render(): View
    {
        $since = DiscountLimitChange::at(now())?->effective_at;

        return view('livewire.settings', [
            'limitSince' => $since ? waktu($since, ShopSetting::current()->time_zone) : null,
        ])->title(__('Shop settings'));
    }

    /** "11,5" or "11.5" to 1150, with integer maths only; null when not a percentage from 0 to 100. */
    public static function basisPoints(string $value): ?int
    {
        if (! preg_match('/^(\d{1,3})(?:[.,](\d{1,2}))?$/', trim($value), $m)) {
            return null;
        }
        $bp = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return $bp <= 10000 ? $bp : null;
    }

    /** 1150 to "11,5". */
    public static function percent(int $bp): string
    {
        $fraction = rtrim(str_pad((string) ($bp % 100), 2, '0', STR_PAD_LEFT), '0');

        return intdiv($bp, 100).($fraction === '' ? '' : ','.$fraction);
    }
}
