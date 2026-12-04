<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Actions\Repairs\ConfirmCustomerRepairHandover;
use App\Actions\Repairs\RecordRepairCardApproval;
use App\Actions\Repairs\ResolveRepairTerminalPayment;
use App\Actions\Repairs\SaveCustomerRepairCosts;
use App\Actions\Repairs\SaveCustomerRepairEstimate;
use App\Actions\Repairs\StartRepairCashIntake;
use App\Actions\Repairs\StartRepairTerminalPayment;
use App\Actions\Repairs\TransitionCustomerRepair;
use App\Enums\CustomerRepairPaymentMethod;
use App\Enums\CustomerRepairStatus;
use App\Exceptions\Inventory\IdempotencyConflictException;
use App\Exceptions\Purchasing\InvalidAmountException;
use App\Livewire\Pos\Concerns\UsesPosLocale;
use App\Models\CashboxSession;
use App\Models\CashIntake;
use App\Models\CustomerRepair;
use App\Models\Store;
use App\Services\Purchasing\LocalizedMoney;
use App\Services\Purchasing\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One customer repair job: custody actions, costs, and fee collection at handover.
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

    #[Locked]
    public string $requestKey = '';

    #[Locked]
    public string $cashRequestKey = '';

    #[Locked]
    public string $terminalRequestKey = '';

    #[Locked]
    public ?int $displayedCashIntakeId = null;

    public string $estimatedAmount = '';

    public string $partsCost = '';

    public string $technicianCost = '';

    public string $finalFee = '';

    public string $method = 'cash';

    public string $cardTerminalId = '';

    public string $cardReference = '';

    public string $terminalOutcome = '';

    public string $voidReference = '';

    public string $voidNote = '';

    public function mount(Store $store, CustomerRepair $repair): void
    {
        abort_unless($repair->store_id === $store->id, 404);

        $this->storeId = $store->id;
        $this->repairId = $repair->id;
        $this->requestKey = (string) Str::uuid();
        $this->cashRequestKey = (string) Str::uuid();
        $this->terminalRequestKey = (string) Str::uuid();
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

    public function saveCosts(SaveCustomerRepairCosts $save): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $this->resetValidation();

        try {
            $updated = $save(auth()->user(), $store, $repair, $this->partsCost, $this->technicianCost, $this->revision);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->syncFrom($updated);
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.costs_saved')]);
    }

    public function advance(TransitionCustomerRepair $transition): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $next = $repair->status->nextAction();

        if ($next === null || $next === CustomerRepairStatus::HANDED_OVER) {
            $this->addError('status', __('pos.repairs.errors.handover_requires_payment'));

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

    public function startCashIntake(StartRepairCashIntake $start): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);

        try {
            $amount = LocalizedMoney::toCanonical($this->finalFee);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.fee_invalid')]);
        }

        try {
            $intake = $start(auth()->user(), $store, $repair, $amount, $this->cashRequestKey);
        } catch (ValidationException $exception) {
            $this->displayedCashIntakeId = self::pendingIntakeId($repair);
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->cashRequestKey = (string) Str::uuid();
        $this->displayedCashIntakeId = $intake->isPending() ? $intake->id : self::pendingIntakeId($repair);
        $this->method = CustomerRepairPaymentMethod::CASH->value;
        $this->resetValidation();
        $this->dispatch('notify', [
            'type' => 'info',
            'message' => __('pos.repairs.cash_intake_title', ['amount' => LocalizedMoney::format($intake->amountMinor())]),
        ]);
    }

    public function startCard(StartRepairTerminalPayment $start): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);

        try {
            $amount = LocalizedMoney::toCanonical($this->finalFee);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.fee_invalid')]);
        }

        try {
            $result = $start(
                auth()->user(),
                $store,
                $repair,
                $this->revision,
                $this->terminalRequestKey,
                (int) $this->cardTerminalId,
                $amount,
            );
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->terminalRequestKey = (string) Str::uuid();
        $this->method = CustomerRepairPaymentMethod::CARD->value;
        $this->syncFrom($result['repair']);
        $this->dispatch('notify', [
            'type' => 'info',
            'message' => __('pos.payment.terminal_pending_title'),
        ]);
    }

    public function recordCard(RecordRepairCardApproval $record): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);

        try {
            $amount = LocalizedMoney::toCanonical($this->finalFee);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.fee_invalid')]);
        }

        try {
            $record(
                auth()->user(),
                $store,
                $repair,
                $this->revision,
                (string) $repair->terminal_payment_key,
                (int) ($repair->terminal_payment_terminal_id ?? $this->cardTerminalId),
                $this->cardReference,
                $amount,
            );
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->syncFrom($repair->fresh());
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.payment.record_card')]);
    }

    public function confirmHandover(ConfirmCustomerRepairHandover $confirm): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);

        try {
            $amount = LocalizedMoney::toCanonical($this->finalFee);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.fee_invalid')]);
        }

        try {
            $confirm(auth()->user(), $store, $repair, [
                'method' => $this->method,
                'final_fee' => $amount,
                'cash_intake_id' => $this->displayedCashIntakeId,
            ], $this->requestKey, $this->revision);
        } catch (IdempotencyConflictException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.request_conflict')]);
        } catch (ValidationException $exception) {
            $this->displayedCashIntakeId = self::pendingIntakeId($repair);
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->requestKey = (string) Str::uuid();
        $this->displayedCashIntakeId = null;
        $this->syncFrom($repair->fresh());
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.handover_saved')]);
    }

    public function resolveTerminalPayment(ResolveRepairTerminalPayment $resolve): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);

        try {
            $updated = $resolve(
                auth()->user(),
                $store,
                $repair,
                (string) $repair->terminal_payment_key,
                $this->terminalOutcome,
                $this->voidReference,
                $this->voidNote,
            );
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->terminalOutcome = '';
        $this->voidReference = '';
        $this->voidNote = '';
        $this->syncFrom($updated);
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.recovery.terminal_cleared')]);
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
            'payment.receiver:id,name',
            'cardApproval',
            'terminalPaymentTerminal:id,label',
        ]);
        $this->displayedCashIntakeId = $repair->status === CustomerRepairStatus::READY
            ? ($this->displayedCashIntakeId ?? self::pendingIntakeId($repair))
            : null;
        $cashIntake = $this->displayedCashIntakeId === null
            ? null
            : CashIntake::query()->whereKey($this->displayedCashIntakeId)->first();
        $feeMinor = null;

        try {
            if (Str::trim($this->finalFee) !== '') {
                $feeMinor = Money::parse(LocalizedMoney::toCanonical($this->finalFee), Money::MAX_TOTAL_AMOUNT);
            }
        } catch (InvalidAmountException) {
            $feeMinor = null;
        }

        return view('livewire.pos.repair-detail', [
            'store' => $store,
            'repair' => $repair,
            'cashIntake' => $cashIntake,
            'cashTracking' => CashboxSession::trackingStarted($store),
            'canResolveTerminal' => auth()->user()->can('manageCashbox', $store),
            'terminals' => $store->cardTerminals()->active()->orderBy('label')->get(['id', 'label']),
            'previewProfitMinor' => $repair->directProfitMinor($feeMinor ?? $repair->payment?->amountMinor()),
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
        $this->partsCost = $repair->parts_cost === null
            ? ''
            : LocalizedMoney::input($repair->partsCostMinor());
        $this->technicianCost = $repair->technician_cost === null
            ? ''
            : LocalizedMoney::input($repair->technicianCostMinor());

        $pendingIntakeId = self::pendingIntakeId($repair);
        $approval = $repair->cardApproval ?? $repair->cardApproval()->first();

        if ($repair->payment !== null) {
            $this->finalFee = LocalizedMoney::input($repair->payment->amountMinor());
            $this->method = $repair->payment->method->value;
        } elseif ($pendingIntakeId !== null) {
            $intakeAmount = CashIntake::query()->whereKey($pendingIntakeId)->value('amount');
            $this->finalFee = $intakeAmount === null ? $this->finalFee : LocalizedMoney::input(Money::fromDecimal($intakeAmount));
            $this->method = CustomerRepairPaymentMethod::CASH->value;
        } elseif ($approval !== null) {
            $this->finalFee = LocalizedMoney::input($approval->amountMinor());
            $this->method = CustomerRepairPaymentMethod::CARD->value;
            $this->cardTerminalId = (string) $approval->card_terminal_id;
            $this->cardReference = $approval->reference;
        } elseif ($repair->hasStartedTerminalPayment() && $repair->terminalPaymentAmountMinor() !== null) {
            $this->finalFee = LocalizedMoney::input((int) $repair->terminalPaymentAmountMinor());
            $this->method = CustomerRepairPaymentMethod::CARD->value;
        } elseif ($this->finalFee === '' && $repair->estimated_amount !== null) {
            $this->finalFee = LocalizedMoney::input($repair->estimatedAmountMinor());
        }

        if ($repair->terminal_payment_terminal_id !== null) {
            $this->cardTerminalId = (string) $repair->terminal_payment_terminal_id;
        }

        $this->displayedCashIntakeId = $pendingIntakeId ?? $this->displayedCashIntakeId;
    }

    private static function pendingIntakeId(CustomerRepair $repair): ?int
    {
        return CashIntake::query()->where('pending_source', CashIntake::repairSource($repair))->value('id');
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
