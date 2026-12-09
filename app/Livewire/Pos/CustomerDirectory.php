<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Actions\Customers\SetCustomerArchived;
use App\Actions\Customers\UpdateCustomerDetails;
use App\Livewire\Pos\Concerns\UsesPosLocale;
use App\Models\Customer;
use App\Models\Store;
use App\Policies\CustomerPolicy;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Customers of every branch the user can sell in, with counts per branch. Employees correct
 * names and phones in their branches; the owner also archives and restores, and sees older
 * customers without a branch read-only. Every action re-checks CustomerPolicy.
 */
class CustomerDirectory extends Component
{
    use UsesPosLocale;
    use WithPagination;

    public const PER_PAGE = 25;

    public const UNASSIGNED = 'none';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: 'active')]
    public string $status = 'active';

    /** A branch id, self::UNASSIGNED for customers without a branch, or blank for all. */
    #[Url(except: '')]
    public string $branch = '';

    public ?int $editingId = null;

    public string $editName = '';

    public string $editPhone = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Customer::class);
        $this->status = $this->status === 'archived' ? 'archived' : 'active';
    }

    public function showStatus(string $status): void
    {
        $this->status = $status === 'archived' ? 'archived' : 'active';
        $this->cancelEdit();
        $this->resetPage();
    }

    public function showBranch(string $branch): void
    {
        $this->branch = $branch;
        $this->cancelEdit();
        $this->resetPage();
    }

    public function applySearch(): void
    {
        $this->search = mb_substr(Str::squish($this->search), 0, 80);
        $this->cancelEdit();
        $this->resetPage();
    }

    public function clearSearch(): void
    {
        $this->reset('search');
        $this->resetPage();
    }

    public function startEdit(int $customerId): void
    {
        $customer = $this->visibleCustomer($customerId);
        $this->authorize('update', $customer);

        $this->editingId = $customer->id;
        $this->editName = $customer->name;
        $this->editPhone = (string) $customer->phone;
        $this->resetValidation();
    }

    public function cancelEdit(): void
    {
        $this->reset('editingId', 'editName', 'editPhone');
        $this->resetValidation();
    }

    public function saveEdit(UpdateCustomerDetails $update): void
    {
        if ($this->editingId === null) {
            return;
        }

        $customer = $update(auth()->user(), $this->visibleCustomer($this->editingId), $this->editName, $this->editPhone);

        $this->cancelEdit();
        $this->notify('success', __('pos.customer_directory.saved', ['name' => $customer->name]));
    }

    public function archive(int $customerId, SetCustomerArchived $setArchived): void
    {
        $customer = $setArchived(auth()->user(), $this->visibleCustomer($customerId), true);

        $this->cancelEdit();
        $this->notify('success', __('pos.customer_directory.archived_done', ['name' => $customer->name]));
    }

    public function restore(int $customerId, SetCustomerArchived $setArchived): void
    {
        $customer = $setArchived(auth()->user(), $this->visibleCustomer($customerId), false);

        $this->notify('success', __('pos.customer_directory.restored_done', ['name' => $customer->name]));
    }

    public function render(): View
    {
        $this->authorize('viewAny', Customer::class);

        $user = auth()->user();
        $stores = CustomerPolicy::directoryStores($user);
        $isOwner = $user->can('viewUnassigned', Customer::class);
        $archived = $this->status === 'archived';
        $branchTotals = $this->branchTotals($stores, $isOwner);
        $branch = $this->selectedBranch($stores, $isOwner);

        $query = $this->visibleQuery($stores, $isOwner)
            ->with(['store:id,code,name', 'creator:id,name'])
            ->when($archived, fn (Builder $builder) => $builder->whereNotNull('archived_at'), fn (Builder $builder) => $builder->whereNull('archived_at'))
            ->when($branch === self::UNASSIGNED, fn (Builder $builder) => $builder->whereNull('store_id'))
            ->when($branch !== '' && $branch !== self::UNASSIGNED, fn (Builder $builder) => $builder->where('store_id', (int) $branch));

        $this->applyTerm($query, mb_substr(Str::squish($this->search), 0, 80));

        $statusKey = $archived ? 'archived' : 'active';

        return view('livewire.pos.customer-directory', [
            'customers' => $query->orderBy('name')->orderBy('id')->paginate(self::PER_PAGE),
            'stores' => $stores,
            'storeIds' => $stores->modelKeys(),
            'isOwner' => $isOwner,
            'archived' => $archived,
            'selectedBranch' => $branch,
            'branchCounts' => $branchTotals->map(fn (array $totals): int => $totals[$statusKey]),
            'totalActive' => $branchTotals->sum('active'),
            'totalArchived' => $branchTotals->sum('archived'),
            ...$this->localeViewData(),
        ])->layout('layouts.pos', [
            'title' => __('pos.customer_directory.title'),
            // Keep Counter/Sales/More for the operator’s last (or first) branch; the list itself stays cross-branch.
            'posStore' => $this->navStore($stores),
        ]);
    }

    /**
     * Branch used only for the POS header while this page lists every visible branch.
     *
     * @param  Collection<int, Store>  $stores
     */
    private function navStore(Collection $stores): ?Store
    {
        if ($stores->isEmpty()) {
            return null;
        }

        $rememberedId = session('pos.last_store_id');
        if (is_numeric($rememberedId)) {
            $remembered = $stores->firstWhere('id', (int) $rememberedId);
            if ($remembered instanceof Store) {
                return $remembered;
            }
        }

        return $stores->first();
    }

    /**
     * Active and archived counts keyed by branch id, and self::UNASSIGNED for the owner.
     *
     * @param  Collection<int, Store>  $stores
     * @return Collection<int|string, array{active: int, archived: int}>
     */
    private function branchTotals(Collection $stores, bool $isOwner): Collection
    {
        $rows = $this->visibleQuery($stores, $isOwner)
            ->selectRaw('store_id, SUM(CASE WHEN archived_at IS NULL THEN 1 ELSE 0 END) AS active_total, SUM(CASE WHEN archived_at IS NULL THEN 0 ELSE 1 END) AS archived_total')
            ->groupBy('store_id')
            ->get()
            ->keyBy(fn (Customer $row): int|string => $row->store_id ?? self::UNASSIGNED);

        $totals = $stores->mapWithKeys(fn (Store $store): array => [$store->id => [
            'active' => (int) ($rows[$store->id]->active_total ?? 0),
            'archived' => (int) ($rows[$store->id]->archived_total ?? 0),
        ]]);

        if ($isOwner && isset($rows[self::UNASSIGNED])) {
            $totals[self::UNASSIGNED] = [
                'active' => (int) $rows[self::UNASSIGNED]->active_total,
                'archived' => (int) $rows[self::UNASSIGNED]->archived_total,
            ];
        }

        return $totals;
    }

    /**
     * @param  Collection<int, Store>  $stores
     * @return Builder<Customer>
     */
    private function visibleQuery(Collection $stores, bool $isOwner): Builder
    {
        return Customer::query()->where(function (Builder $visible) use ($stores, $isOwner): void {
            $visible->whereIn('store_id', $stores->modelKeys());

            if ($isOwner) {
                $visible->orWhereNull('store_id');
            }
        });
    }

    /**
     * The branch filter if the user may see it, otherwise all branches.
     *
     * @param  Collection<int, Store>  $stores
     */
    private function selectedBranch(Collection $stores, bool $isOwner): string
    {
        if ($this->branch === self::UNASSIGNED) {
            return $isOwner ? self::UNASSIGNED : '';
        }

        return ctype_digit($this->branch) && in_array((int) $this->branch, $stores->modelKeys(), true) ? $this->branch : '';
    }

    /**
     * Names match by substring; a complete phone number matches its normalized form, and three
     * or more digits match part of a stored number.
     *
     * @param  Builder<Customer>  $query
     */
    private function applyTerm(Builder $query, string $term): void
    {
        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';
        $normalized = Customer::normalizePhone($term);
        $digits = preg_match('/\p{L}/u', $term) === 1 ? '' : ltrim((string) preg_replace('/\D/', '', $term), '0');

        $query->where(function (Builder $builder) use ($like, $normalized, $digits): void {
            $builder->where('name', 'like', $like)->orWhere('phone', 'like', $like);

            if ($normalized !== null) {
                $builder->orWhere('phone_normalized', $normalized);
            }

            if (strlen($digits) >= 3) {
                $builder->orWhere('phone_normalized', 'like', '%'.$digits.'%');
            }
        });
    }

    private function visibleCustomer(int $customerId): Customer
    {
        $customer = Customer::query()->with('store')->findOrFail($customerId);
        $this->authorize('view', $customer);

        return $customer;
    }

    private function notify(string $type, string $message): void
    {
        $this->dispatch('notify', ['type' => $type, 'message' => $message]);
    }
}
