<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Enums\CustomerRepairStatus;
use App\Livewire\Pos\Concerns\UsesPosLocale;
use App\Models\Customer;
use App\Models\CustomerRepair;
use App\Models\Store;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Branch list of customer phones in custody. Open jobs need action; closed jobs are history.
 */
class RepairList extends Component
{
    use UsesPosLocale;
    use WithPagination;

    public const PER_PAGE = 20;

    #[Locked]
    public int $storeId;

    #[Url(except: 'open')]
    public string $tab = 'open';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function mount(Store $store): void
    {
        $this->storeId = $store->id;
        $this->authorizePage();
        $this->tab = $this->tab === 'closed' ? 'closed' : 'open';
    }

    public function updatedTab(): void
    {
        $this->tab = $this->tab === 'closed' ? 'closed' : 'open';
        $this->resetPage();
    }

    public function applySearch(): void
    {
        $this->authorizePage();
        $this->search = mb_substr(Str::squish($this->search), 0, 80);
        $this->resetPage();
    }

    public function clearSearch(): void
    {
        $this->authorizePage();
        $this->search = '';
        $this->resetPage();
    }

    public function render(): View
    {
        $store = $this->authorizePage();
        $open = $this->tab !== 'closed';
        $term = mb_substr(Str::squish($this->search), 0, 80);

        $openStatuses = [
            CustomerRepairStatus::RECEIVED->value,
            CustomerRepairStatus::IN_PROGRESS->value,
            CustomerRepairStatus::READY->value,
        ];
        $closedStatuses = [
            CustomerRepairStatus::HANDED_OVER->value,
            CustomerRepairStatus::RETURNED_UNREPAIRED->value,
        ];

        $query = CustomerRepair::query()
            ->with(['customer:id,name,phone,phone_normalized'])
            ->when(! $open, fn (Builder $builder) => $builder->with(['payment.latestSettlementCorrection']))
            ->where('store_id', $store->id)
            ->whereIn('status', $open ? $openStatuses : $closedStatuses);

        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $phone = Customer::normalizePhone($term);

            $query->where(function (Builder $builder) use ($like, $phone, $term): void {
                $builder->where('reference', 'like', $like)
                    ->orWhere('phone_model', 'like', $like)
                    ->orWhere('imei', 'like', $like)
                    ->orWhere('contact_name', 'like', $like)
                    ->orWhere(function (Builder $fallbackName) use ($like): void {
                        $fallbackName->whereNull('contact_name')
                            ->whereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $like));
                    });

                if ($phone !== null) {
                    $builder->orWhere('contact_phone_normalized', $phone)
                        ->orWhere(function (Builder $fallbackPhone) use ($phone): void {
                            $fallbackPhone->whereNull('contact_phone_normalized')
                                ->whereHas('customer', fn (Builder $customer) => $customer->where('phone_normalized', $phone));
                        });
                }

                if (preg_match('/\p{L}/u', $term) !== 1 && $phone === null) {
                    $builder->orWhere('imei', 'like', $like);
                }
            });
        }

        $repairs = $query
            ->orderByDesc($open ? 'received_at' : 'closed_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        $counts = CustomerRepair::query()
            ->where('store_id', $store->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('livewire.pos.repair-list', [
            'store' => $store,
            'repairs' => $repairs,
            'open' => $open,
            'openCount' => (int) collect($openStatuses)->sum(fn (string $status): int => (int) ($counts[$status] ?? 0)),
            'closedCount' => (int) collect($closedStatuses)->sum(fn (string $status): int => (int) ($counts[$status] ?? 0)),
            ...$this->localeViewData(),
        ])->layout('layouts.pos', ['title' => __('pos.repairs.title'), 'posStore' => $store]);
    }

    private function authorizePage(): Store
    {
        $store = Store::query()->findOrFail($this->storeId);
        $this->authorize('manageCustomerRepairs', $store);

        return $store;
    }
}
