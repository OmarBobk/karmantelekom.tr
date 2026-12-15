<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Actions\Repairs\CompleteCustomerRepairCosts;
use App\Actions\Repairs\ConfirmCustomerRepairHandover;
use App\Actions\Repairs\CorrectCustomerRepairSettlement;
use App\Actions\Repairs\RecordRepairCardApproval;
use App\Actions\Repairs\ResolveRepairTerminalPayment;
use App\Actions\Repairs\SaveCustomerRepairContact;
use App\Actions\Repairs\SaveCustomerRepairCosts;
use App\Actions\Repairs\SaveCustomerRepairDetails;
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

    /** The terminal payment start the approval and recovery forms show and are bound to. */
    #[Locked]
    public ?string $displayedPaymentKey = null;

    /** The one start this page confirmed as new; only then may staff be told to charge. */
    #[Locked]
    public ?string $chargeInstructedFor = null;

    /** The terminal payment start the owner's recovery form is bound to. */
    #[Locked]
    public ?string $resolvePaymentKey = null;

    /** The one cash intake this page confirmed as new; only then is staff told to take the cash. */
    #[Locked]
    public ?int $cashInstructedFor = null;

    #[Locked]
    public ?int $displayedCashIntakeId = null;

    public bool $editingContact = false;

    public string $contactName = '';

    public string $contactPhone = '';

    public bool $editingDetails = false;

    public string $phoneModel = '';

    public string $imei = '';

    public string $reportedFault = '';

    public string $physicalCondition = '';

    public string $accessoriesReceived = '';

    public string $detailsEstimate = '';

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

    public bool $editingSettlement = false;

    public string $settlementPartsCost = '';

    public string $settlementTechnicianCost = '';

    public string $receivedAmount = '';

    public string $correctionReason = '';

    #[Locked]
    public string $settlementRequestKey = '';

    public function mount(Store $store, CustomerRepair $repair): void
    {
        abort_unless($repair->store_id === $store->id, 404);

        $this->storeId = $store->id;
        $this->repairId = $repair->id;
        $this->requestKey = (string) Str::uuid();
        $this->cashRequestKey = (string) Str::uuid();
        $this->terminalRequestKey = (string) Str::uuid();
        $this->settlementRequestKey = (string) Str::uuid();
        $this->authorizePage();
        $this->syncFrom($repair);
    }

    public function editSettlement(): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store)->load('payment.latestSettlementCorrection');
        $this->resetValidation();

        if (! $this->canCorrectSettlement($repair)) {
            $this->addError('status', __('pos.repairs.errors.settlement_owner_only'));

            return;
        }

        $this->settlementPartsCost = $repair->parts_cost === null
            ? ''
            : LocalizedMoney::input($repair->partsCostMinor());
        $this->settlementTechnicianCost = $repair->technician_cost === null
            ? ''
            : LocalizedMoney::input($repair->technicianCostMinor());
        $this->receivedAmount = LocalizedMoney::input((int) $repair->payment?->effectiveAmountMinor());
        $this->correctionReason = '';
        $this->editingSettlement = true;
    }

    public function cancelSettlementEdit(): void
    {
        $this->authorizePage();
        $this->resetValidation();
        $this->editingSettlement = false;
        $this->clearSettlementForm();
    }

    public function saveSettlement(CorrectCustomerRepairSettlement $correct): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $this->resetValidation();

        try {
            $updated = $correct(
                auth()->user(),
                $store,
                $repair,
                $this->settlementPartsCost,
                $this->settlementTechnicianCost,
                $this->receivedAmount,
                $this->correctionReason,
                $this->settlementRequestKey,
                $this->revision,
            );
        } catch (IdempotencyConflictException) {
            throw ValidationException::withMessages(['correction_reason' => __('pos.repairs.errors.request_conflict')]);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh(['payment.latestSettlementCorrection']));
                $this->editingSettlement = false;
                $this->clearSettlementForm();
            }

            throw $exception;
        }

        $this->settlementRequestKey = (string) Str::uuid();
        $this->editingSettlement = false;
        $this->clearSettlementForm();
        $this->syncFrom($updated);
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.settlement_corrected')]);
    }

    public function editContact(): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store)->load('customer:id,name,phone,phone_normalized');
        $this->resetValidation();

        $this->contactName = $repair->contactName();
        $this->contactPhone = '';
        $this->editingContact = true;
    }

    public function cancelContactEdit(): void
    {
        $this->authorizePage();
        $this->resetValidation();
        $this->editingContact = false;
        $this->contactName = '';
        $this->contactPhone = '';
    }

    /**
     * Saves only the contact details. Pending estimate, cost, and handover inputs stay as the
     * employee typed them: on success only the revision moves forward.
     */
    public function saveContact(SaveCustomerRepairContact $save): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $this->resetValidation();

        try {
            $updated = $save(auth()->user(), $store, $repair, $this->contactName, $this->contactPhone, $this->revision);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
                $this->editingContact = false;
            }

            throw $exception;
        }

        $this->revision = $updated->revision;
        $this->editingContact = false;
        $this->contactName = '';
        $this->contactPhone = '';
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.contact_saved')]);
    }

    public function editRepairDetails(): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $this->resetValidation();

        if (! $this->canCorrectDetails($repair)) {
            $this->addError('status', __('pos.repairs.errors.closed_details'));

            return;
        }

        $this->phoneModel = $repair->phone_model;
        $this->imei = (string) $repair->imei;
        $this->reportedFault = $repair->reported_fault;
        $this->physicalCondition = $repair->physical_condition;
        $this->accessoriesReceived = (string) $repair->accessories_received;
        $this->detailsEstimate = $repair->estimated_amount === null
            ? ''
            : LocalizedMoney::input($repair->estimatedAmountMinor());
        $this->editingDetails = true;
    }

    public function cancelRepairDetailsEdit(): void
    {
        $this->authorizePage();
        $this->resetValidation();
        $this->editingDetails = false;
        $this->clearDetailsForm();
    }

    /**
     * Saves only the device fields and estimate. Pending handover inputs stay as typed, except
     * an automatically prefilled final fee, which follows a changed estimate.
     */
    public function saveRepairDetails(SaveCustomerRepairDetails $save): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $previousEstimate = $repair->estimated_amount;
        $this->resetValidation();

        try {
            $updated = $save(auth()->user(), $store, $repair, [
                'phone_model' => $this->phoneModel,
                'imei' => $this->imei,
                'reported_fault' => $this->reportedFault,
                'physical_condition' => $this->physicalCondition,
                'accessories_received' => $this->accessoriesReceived,
            ], $this->detailsEstimate, $this->revision);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
                $this->editingDetails = false;
                $this->clearDetailsForm();
            }

            throw $exception;
        }

        $this->revision = $updated->revision;
        $this->estimatedAmount = $updated->estimated_amount === null
            ? ''
            : LocalizedMoney::input($updated->estimatedAmountMinor());
        $this->refreshFinalFeeAfterEstimateChange($previousEstimate, $updated);
        $this->editingDetails = false;
        $this->clearDetailsForm();
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.details_saved')]);
    }

    public function saveEstimate(SaveCustomerRepairEstimate $save): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $previousEstimate = $repair->estimated_amount;
        $this->resetValidation();

        try {
            $updated = $save(auth()->user(), $store, $repair, $this->estimatedAmount, $this->revision);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->syncFrom($updated, $previousEstimate);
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

    public function completeCosts(CompleteCustomerRepairCosts $complete): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);
        $this->resetValidation();

        try {
            $updated = $complete(auth()->user(), $store, $repair, $this->partsCost, $this->technicianCost, $this->revision);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['revision'])) {
                $this->syncFrom($repair->fresh());
            }

            throw $exception;
        }

        $this->syncFrom($updated);
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.costs_completed')]);
    }

    public function markNoPartsCost(): void
    {
        $this->partsCost = LocalizedMoney::input(0);
    }

    public function markNoTechnicianCost(): void
    {
        $this->technicianCost = LocalizedMoney::input(0);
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
            $this->syncFrom($repair->fresh());

            throw $exception;
        }

        $this->cashRequestKey = (string) Str::uuid();
        $this->method = CustomerRepairPaymentMethod::CASH->value;
        $this->resetValidation();
        $this->syncFrom($repair->fresh());
        $this->displayedCashIntakeId = $intake->isPending() ? $intake->id : self::pendingIntakeId($repair);

        if ($intake->wasRecentlyCreated) {
            $this->cashInstructedFor = $intake->id;
            $this->dispatch('notify', [
                'type' => 'info',
                'message' => __('pos.repairs.cash_intake_title', ['amount' => LocalizedMoney::format($intake->amountMinor())]),
            ]);
        }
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
            $this->syncFrom($repair->fresh());

            throw $exception;
        }

        $this->terminalRequestKey = (string) Str::uuid();
        $this->method = CustomerRepairPaymentMethod::CARD->value;
        $this->syncFrom($result['repair']);
        $this->displayedPaymentKey = $result['repair']->terminal_payment_key;
        $this->resolvePaymentKey = $result['repair']->terminal_payment_key;

        if ($result['is_new']) {
            $this->chargeInstructedFor = $result['repair']->terminal_payment_key;
            $this->dispatch('notify', [
                'type' => 'info',
                'message' => __('pos.payment.terminal_started', [
                    'amount' => LocalizedMoney::format((int) $result['repair']->terminalPaymentAmountMinor()),
                ]),
            ]);

            return;
        }

        $this->chargeInstructedFor = null;
        $this->dispatch('notify', [
            'type' => 'warning',
            'message' => __('pos.payment.terminal_start_replayed'),
        ]);
    }

    public function recordCard(RecordRepairCardApproval $record): void
    {
        $store = $this->authorizePage();
        $repair = $this->repair($store);

        if (! $repair->hasStartedTerminalPayment() || $this->displayedPaymentKey === null) {
            $this->syncFrom($repair->fresh());
            $this->addError('method', __('pos.errors.terminal_payment_not_started'));

            return;
        }

        try {
            $record(
                auth()->user(),
                $store,
                $repair,
                $this->revision,
                $this->displayedPaymentKey,
                (int) $repair->terminal_payment_terminal_id,
                $this->cardReference,
                (string) $repair->terminal_payment_amount,
            );
        } catch (ValidationException $exception) {
            $this->syncFrom($repair->fresh());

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

        if ($this->resolvePaymentKey === null) {
            $this->syncFrom($repair->fresh());
            $this->addError('method', __('pos.errors.no_terminal_payment'));

            return;
        }

        try {
            $updated = $resolve(
                auth()->user(),
                $store,
                $repair,
                $this->resolvePaymentKey,
                $this->terminalOutcome,
                $this->voidReference,
                $this->voidNote,
            );
        } catch (ValidationException $exception) {
            $this->syncFrom($repair->fresh());

            throw $exception;
        }

        $this->terminalOutcome = '';
        $this->voidReference = '';
        $this->voidNote = '';
        $this->resolvePaymentKey = null;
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
            'payment.latestSettlementCorrection.adjuster:id,name',
            'cardApproval',
            'terminalPaymentTerminal:id,label',
        ]);
        if ($repair->status !== CustomerRepairStatus::READY) {
            $this->displayedCashIntakeId = null;
            $this->cashInstructedFor = null;
            $this->displayedPaymentKey = null;
            $this->chargeInstructedFor = null;
            $this->resolvePaymentKey = null;
        }

        $cashIntake = $this->displayedCashIntakeId === null
            ? null
            : CashIntake::query()->whereKey($this->displayedCashIntakeId)->first();
        $cashSessionOpen = CashboxSession::openFor($store) !== null;
        $terminalPending = $repair->status === CustomerRepairStatus::READY
            && $repair->hasStartedTerminalPayment()
            && $repair->cardApproval === null;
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
            'takeCashNow' => $cashIntake !== null && $this->cashInstructedFor === $cashIntake->id,
            'cashSessionOpen' => $cashSessionOpen,
            'chargeNow' => $terminalPending
                && $this->chargeInstructedFor !== null
                && $this->chargeInstructedFor === $repair->terminal_payment_key
                && $this->displayedPaymentKey === $repair->terminal_payment_key,
            'canResolveTerminal' => auth()->user()->can('manageCashbox', $store),
            'canEditRepairDetails' => $this->canCorrectDetails($repair),
            'canCorrectSettlement' => $this->canCorrectSettlement($repair),
            'settlementPreviewProfitMinor' => $this->settlementPreviewProfitMinor($repair),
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

    private function syncFrom(CustomerRepair $repair, ?string $previousEstimate = null): void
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
        $approval = $repair->relationLoaded('cardApproval')
            ? $repair->cardApproval
            : $repair->cardApproval()->first();
        $nextPaymentKey = $repair->hasStartedTerminalPayment() ? $repair->terminal_payment_key : null;

        if ($this->displayedPaymentKey !== $nextPaymentKey) {
            $this->cardReference = '';
            $this->terminalOutcome = '';
            $this->voidReference = '';
            $this->voidNote = '';
        }

        if ($repair->payment !== null) {
            $this->finalFee = LocalizedMoney::input($repair->payment->effectiveAmountMinor());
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
        } else {
            $this->refreshFinalFeeAfterEstimateChange($previousEstimate, $repair);
        }

        if ($repair->terminal_payment_terminal_id !== null) {
            $this->cardTerminalId = (string) $repair->terminal_payment_terminal_id;
        }

        $this->displayedCashIntakeId = $pendingIntakeId;

        if ($this->cashInstructedFor !== $this->displayedCashIntakeId) {
            $this->cashInstructedFor = null;
        }

        if ($nextPaymentKey !== null) {
            $this->displayedPaymentKey = $nextPaymentKey;
            $this->resolvePaymentKey = $nextPaymentKey;

            if ($this->chargeInstructedFor !== $nextPaymentKey) {
                $this->chargeInstructedFor = null;
            }
        } else {
            $this->displayedPaymentKey = null;
            $this->resolvePaymentKey = null;
            $this->chargeInstructedFor = null;
        }
    }

    private static function pendingIntakeId(CustomerRepair $repair): ?int
    {
        return CashIntake::query()->where('pending_source', CashIntake::repairSource($repair))->value('id');
    }

    /**
     * Refresh a fee that was filled from the previous estimate. A typed fee, and any amount
     * already bound to a pending or recorded payment, stay as they are.
     */
    private function refreshFinalFeeAfterEstimateChange(?string $previousEstimate, CustomerRepair $repair): void
    {
        if ($this->finalFeeIsBoundToPayment($repair)) {
            return;
        }

        $previousInput = $previousEstimate === null ? '' : LocalizedMoney::input(Money::fromDecimal($previousEstimate));
        $nextInput = $repair->estimated_amount === null ? '' : LocalizedMoney::input($repair->estimatedAmountMinor());

        if ($this->finalFee === '' && $nextInput !== '') {
            $this->finalFee = $nextInput;

            return;
        }

        if ($previousInput !== '' && $this->finalFee === $previousInput) {
            $this->finalFee = $nextInput;
        }
    }

    private function finalFeeIsBoundToPayment(CustomerRepair $repair): bool
    {
        if ($repair->payment !== null || self::pendingIntakeId($repair) !== null) {
            return true;
        }

        $approval = $repair->relationLoaded('cardApproval')
            ? $repair->cardApproval
            : $repair->cardApproval()->first();

        return $approval !== null || $repair->hasStartedTerminalPayment();
    }

    private function canCorrectDetails(CustomerRepair $repair): bool
    {
        return $repair->isOpen() || (bool) auth()->user()?->hasRole('admin');
    }

    private function canCorrectSettlement(CustomerRepair $repair): bool
    {
        return $repair->canCorrectSettlement() && (bool) auth()->user()?->hasRole('admin');
    }

    private function settlementPreviewProfitMinor(CustomerRepair $repair): ?int
    {
        if (! $this->editingSettlement) {
            return $repair->directProfitMinor();
        }

        try {
            $parts = Str::trim($this->settlementPartsCost) === ''
                ? null
                : LocalizedMoney::parse($this->settlementPartsCost, Money::MAX_TOTAL_AMOUNT, allowZero: true);
            $technician = Str::trim($this->settlementTechnicianCost) === ''
                ? null
                : LocalizedMoney::parse($this->settlementTechnicianCost, Money::MAX_TOTAL_AMOUNT, allowZero: true);
            $fee = Money::parse(LocalizedMoney::toCanonical($this->receivedAmount), Money::MAX_TOTAL_AMOUNT);
        } catch (InvalidAmountException) {
            return null;
        }

        if ($parts === null || $technician === null) {
            return null;
        }

        return $fee - $parts - $technician;
    }

    private function clearDetailsForm(): void
    {
        $this->phoneModel = '';
        $this->imei = '';
        $this->reportedFault = '';
        $this->physicalCondition = '';
        $this->accessoriesReceived = '';
        $this->detailsEstimate = '';
    }

    private function clearSettlementForm(): void
    {
        $this->settlementPartsCost = '';
        $this->settlementTechnicianCost = '';
        $this->receivedAmount = '';
        $this->correctionReason = '';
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
