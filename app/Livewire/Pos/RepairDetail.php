<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Actions\Repairs\SaveCustomerRepairEstimate;
use App\Actions\Repairs\TransitionCustomerRepair;
use App\Enums\CustomerRepairStatus;
use App\Livewire\Pos\Concerns\UsesPosLocale;
use App\Models\CustomerRepair;
use App\Models\Store;
use App\Services\Purchasing\LocalizedMoney;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One customer repair job: intake facts, optional estimate, and the next custody action.
 */
class RepairDetail extends Component
{
    use UsesPosLocale;

    #[Locked]
    public int $storeId;

    #[Locked]
    public int $repairId;

    #[Locked]
    public int $revision = 0;

    public string $estimatedAmount = '';

    public function mount(Store $store, CustomerRepair $repair): void
    {
        abort_unless($repair->store_id === $store->id, 404);

        $this->storeId = $store->id;
        $this->repairId = $repair->id;
        $this->authorizePage();
        $this->syncFrom($repair);
    }

    public function saveEstimate(SaveCustomerRepairEstimate $save): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $this->resetValidation();

        try {
            $updated = $save(auth()->user(), $store, $repair, $this->estimatedAmount, $this->revision);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->syncFrom($updated);
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.estimate_saved')]);
    }

    public function advance(TransitionCustomerRepair $transition): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $next = $repair->status->nextAction();

        if ($next === null) {
            $this->addError('status', __('pos.repairs.errors.closed'));

            return;
        }

        $this->applyTransition($transition, $store, $repair, $next);
    }

    public function returnUnrepaired(TransitionCustomerRepair $transition): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $this->applyTransition($transition, $store, $repair, CustomerRepairStatus::RETURNED_UNREPAIRED);
    }

    public function render(): View
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store)->load([
            'customer:id,name,phone,phone_normalized',
            'receiver:id,name',
            'starter:id,name',
            'readyBy:id,name',
            'closer:id,name',
        ]);

        return view('livewire.pos.repair-detail', [
            'store' => $store,
            'repair' => $repair,
            ...$this->localeViewData(),
        ])->layout('layouts.pos', [
            'title' => __('pos.repairs.detail_title', ['reference' => $repair->reference]),
            'posStore' => $store,
        ]);
    }

    private function applyTransition(
        TransitionCustomerRepair $transition,
        Store $store,
        CustomerRepair $repair,
        CustomerRepairStatus $to,
    ): void {
        $this->resetValidation();

        try {
            $updated = $transition(auth()->user(), $store, $repair, $to, $this->revision);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->syncFrom($updated);
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.status_updated', [
            'status' => $updated->status->label(),
        ])]);
    }

    private function syncFrom(CustomerRepair $repair): void
    {
        $this->revision = $repair->revision;
        $this->estimatedAmount = $repair->estimated_amount === null
            ? ''
            : LocalizedMoney::input($repair->estimatedAmountMinor());
    }

    private function repair(Store $store): CustomerRepair
    {
        return CustomerRepair::query()
            ->where('store_id', $store->id)
            ->whereKey($this->repairId)
            ->firstOrFail();
    }

    private function authorizePage(): Store
    {
        $store = Store::query()->findOrFail($this->storeId);
        $this->authorize('manageCustomerRepairs', $store);

        return $store;
    }
}
