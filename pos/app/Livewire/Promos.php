<?php

namespace App\Livewire;

use App\Actions\SavePromo;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promo;
use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** PROMO-1..PROMO-3: scheduled promos. Times are typed in the shop's time zone; a percent is typed as "12,5". */
class Promos extends Component
{
    private const LOCAL_TIME = 'Y-m-d\TH:i';

    public string $name = '';

    public string $discount_type = 'percent';

    public $discount_value = '';

    public string $starts_at = '';

    public string $ends_at = '';

    public array $product_ids = [];

    public array $category_ids = [];

    #[Locked]
    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $confirmingId = null;

    #[Locked]
    public ?int $endingId = null;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    /** "Buat promo" on the slow movers list names a product: the form opens with it, if it is one that can be chosen. */
    public function mount(): void
    {
        $id = filter_var(request()->query('product'), FILTER_VALIDATE_INT);
        if ($id && Product::whereNull('deactivated_at')->whereKey($id)->exists()) {
            $this->create();
            $this->product_ids = [$id];
        }
    }

    public function create(): void
    {
        $this->cancel();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $promo = Promo::with('products:id', 'categories:id')->findOrFail($id);
        $zone = ShopSetting::current()->time_zone;

        $this->cancel();
        $this->fill([
            'name' => $promo->name,
            'discount_type' => $promo->discount_type,
            'discount_value' => $promo->discount_type === 'percent' ? Settings::percent($promo->discount_value) : (string) $promo->discount_value,
            'starts_at' => $promo->starts_at->setTimezone($zone)->format(self::LOCAL_TIME),
            'ends_at' => $promo->ends_at->setTimezone($zone)->format(self::LOCAL_TIME),
            'product_ids' => $promo->products->modelKeys(),
            'category_ids' => $promo->categories->modelKeys(),
        ]);
        $this->editingId = $promo->id;
        $this->showForm = true;
    }

    public function save(SavePromo $savePromo): void
    {
        $percent = function (string $attribute, mixed $value, Closure $fail) {
            if (! is_scalar($value) || ! Settings::basisPoints((string) $value)) {
                $fail(__('Enter a percentage above 0 and up to 100, such as 10 or 12,5.'));
            }
        };

        $data = $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'discount_type' => ['required', 'in:percent,nominal'],
            'discount_value' => $this->discount_type === 'percent' ? ['required', $percent] : ['required', 'integer', 'min:1', 'max:1000000000'],
            'starts_at' => ['required', 'date_format:'.self::LOCAL_TIME],
            'ends_at' => ['required', 'date_format:'.self::LOCAL_TIME, 'after:starts_at'],
            'product_ids' => ['array'],
            'product_ids.*' => ['integer', 'exists:products,id'],
            'category_ids' => ['array'],
            'category_ids.*' => ['integer', 'exists:categories,id'],
        ]);

        $zone = ShopSetting::current()->time_zone;
        $belowCost = $savePromo->handle(Auth::user(), [
            ...$data,
            'discount_value' => $data['discount_type'] === 'percent' ? Settings::basisPoints($data['discount_value']) : (int) $data['discount_value'],
            'starts_at' => CarbonImmutable::createFromFormat(self::LOCAL_TIME, $data['starts_at'], $zone)->startOfMinute(),
            'ends_at' => CarbonImmutable::createFromFormat(self::LOCAL_TIME, $data['ends_at'], $zone)->startOfMinute(),
        ], $this->editingId ? Promo::findOrFail($this->editingId) : null);

        $this->cancel();
        if ($belowCost !== []) {
            session()->flash('belowCost', __('Promo saved. The promo price is below cost for: :products.', ['products' => implode(', ', $belowCost)]));
        }
    }

    public function cancel(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    public function confirmEnd(int $id): void
    {
        $this->endingId = Promo::findOrFail($id)->id;
    }

    /** PROMO-2: ending early sets the end to now. */
    public function end(int $id): void
    {
        $promo = Promo::findOrFail($id);
        $this->cancel();

        if (! $promo->hasStarted() || $promo->hasEnded()) {
            $this->addError('promo', __('Only a running promo can be ended early.'));

            return;
        }

        $promo->update(['ends_at' => now()]);
    }

    public function confirmDelete(int $id): void
    {
        $this->confirmingId = Promo::findOrFail($id)->id;
    }

    public function delete(int $id): void
    {
        $promo = Promo::findOrFail($id);
        $this->cancel();

        if ($promo->saleItems()->exists()) {
            $this->addError('promo', __(':name has sales, so it cannot be deleted. You can end it early.', ['name' => $promo->name]));

            return;
        }

        $promo->delete();
    }

    public function render(): View
    {
        $editing = $this->editingId ? Promo::findOrFail($this->editingId) : null;

        return view('livewire.promos', [
            'promos' => Promo::withCount('products', 'categories')->withExists('saleItems')->orderByDesc('starts_at')->get(),
            'products' => $this->showForm ? Product::whereNull('deactivated_at')->orderBy('name')->get(['id', 'name']) : collect(),
            'categories' => $this->showForm ? Category::orderBy('name')->get(['id', 'name']) : collect(),
            'locked' => $editing?->hasStarted() ?? false,
            'confirming' => $this->confirmingId ? Promo::findOrFail($this->confirmingId) : null,
            'ending' => $this->endingId ? Promo::findOrFail($this->endingId) : null,
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Promos'));
    }
}
