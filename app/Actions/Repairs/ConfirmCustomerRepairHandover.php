<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Actions\Cashbox\CashIntakePosting;
use App\Enums\CashMovementType;
use App\Enums\Currency;
use App\Enums\CustomerRepairPaymentMethod;
use App\Enums\CustomerRepairStatus;
use App\Exceptions\Inventory\IdempotencyConflictException;
use App\Exceptions\Purchasing\InvalidAmountException;
use App\Models\CashboxSession;
use App\Models\CashIntake;
use App\Models\CustomerRepair;
use App\Models\CustomerRepairPayment;
use App\Models\Store;
use App\Models\User;
use App\Services\Idempotency;
use App\Services\Purchasing\LocalizedMoney;
use App\Services\Purchasing\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Collect the full repair fee (cash or approved card) and hand the device over atomically.
 *
 * Lock order: repair → displayed cash intake (cash) → store share / open session when posting cash.
 */
class ConfirmCustomerRepairHandover
{
    /**
     * @param  array{
     *     method?: mixed,
     *     final_fee?: mixed,
     *     cash_intake_id?: mixed,
     * }  $input
     *
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws IdempotencyConflictException
     */
    public function __invoke(
        User $actor,
        Store $store,
        CustomerRepair $repair,
        array $input,
        string $requestKey,
        int $expectedRevision,
    ): CustomerRepairPayment {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        $key = Idempotency::key($requestKey);
        $method = CustomerRepairPaymentMethod::tryFrom((string) ($input['method'] ?? ''));

        if ($method === null) {
            throw ValidationException::withMessages(['method' => __('pos.repairs.errors.method_required')]);
        }

        try {
            $feeMinor = Money::parse((string) ($input['final_fee'] ?? ''), Money::MAX_TOTAL_AMOUNT);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.fee_invalid')]);
        }

        $cashIntakeId = array_key_exists('cash_intake_id', $input) && $input['cash_intake_id'] !== null && $input['cash_intake_id'] !== ''
            ? (int) $input['cash_intake_id']
            : null;

        $fingerprint = Idempotency::fingerprint([
            'operation' => 'customer_repair_handover',
            'store_id' => $store->id,
            'repair_id' => $repair->id,
            'method' => $method->value,
            'final_fee' => Money::toDecimal($feeMinor),
            'cash_intake_id' => $cashIntakeId,
        ]);

        try {
            return DB::transaction(function () use ($actor, $store, $repair, $method, $feeMinor, $cashIntakeId, $key, $fingerprint, $expectedRevision): CustomerRepairPayment {
                $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();
                $existing = CustomerRepairPayment::query()->where('request_key', $key)->first()
                    ?? CustomerRepairPayment::query()->where('customer_repair_id', $locked->id)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $actor, $fingerprint, $key);
                }

                if ($locked->revision !== $expectedRevision) {
                    throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
                }

                if ($locked->status !== CustomerRepairStatus::READY) {
                    throw ValidationException::withMessages(['status' => __('pos.repairs.errors.collect_requires_ready')]);
                }

                $now = now();

                if ($method === CustomerRepairPaymentMethod::CASH) {
                    return $this->confirmCash($actor, $store, $locked, $feeMinor, $cashIntakeId, $key, $fingerprint, $now);
                }

                return $this->confirmCard($actor, $store, $locked, $feeMinor, $key, $fingerprint, $now);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = CustomerRepairPayment::query()->where('request_key', $key)->first()
                ?? CustomerRepairPayment::query()->where('customer_repair_id', $repair->id)->first();

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $actor, $fingerprint, $key);
        }
    }

    private function confirmCash(
        User $actor,
        Store $store,
        CustomerRepair $locked,
        int $feeMinor,
        ?int $cashIntakeId,
        string $key,
        string $fingerprint,
        mixed $now,
    ): CustomerRepairPayment {
        if ($locked->hasStartedTerminalPayment() || $locked->cardApproval()->exists()) {
            throw ValidationException::withMessages(['method' => __('pos.repairs.errors.card_blocks_cash')]);
        }

        $intake = CashIntake::lockDisplayed(CashIntake::repairSource($locked), $cashIntakeId);
        $this->assertCashBound($store, $intake, $feeMinor);

        $payment = CustomerRepairPayment::query()->create([
            'store_id' => $store->id,
            'customer_repair_id' => $locked->id,
            'currency' => Currency::TRY,
            'amount' => Money::toDecimal($feeMinor),
            'method' => CustomerRepairPaymentMethod::CASH,
            'card_terminal_id' => null,
            'terminal_reference' => null,
            'cash_intake_id' => $intake?->id,
            'received_by' => $actor->id,
            'received_at' => $now,
            'request_key' => $key,
            'request_fingerprint' => $fingerprint,
        ]);

        if ($intake === null && CashboxSession::lockTrackingStarted($store)) {
            throw ValidationException::withMessages(['cashbox' => __('pos.cashbox.errors.cash_intake_required')]);
        }

        if ($intake !== null) {
            CashIntakePosting::post(
                $actor,
                $store,
                $intake,
                CashMovementType::REPAIR_CASH,
                $feeMinor,
                ['customer_repair_payment_id' => $payment->id],
                $now,
            );
        }

        $this->closeAsHandedOver($locked, $actor, $now);

        return $payment;
    }

    private function confirmCard(
        User $actor,
        Store $store,
        CustomerRepair $locked,
        int $feeMinor,
        string $key,
        string $fingerprint,
        mixed $now,
    ): CustomerRepairPayment {
        if (CashIntake::query()->where('pending_source', CashIntake::repairSource($locked))->exists()) {
            throw ValidationException::withMessages(['method' => __('pos.cashbox.errors.card_after_cash_intake')]);
        }

        $approval = $locked->lockCardApproval();

        if ($approval === null) {
            throw ValidationException::withMessages(['method' => __('pos.repairs.errors.card_approval_required')]);
        }

        if ($approval->amountMinor() !== $feeMinor) {
            throw ValidationException::withMessages(['final_fee' => __('pos.errors.terminal_payment_amount_mismatch', [
                'amount' => LocalizedMoney::format($approval->amountMinor()),
            ])]);
        }

        $payment = CustomerRepairPayment::query()->create([
            'store_id' => $store->id,
            'customer_repair_id' => $locked->id,
            'currency' => Currency::TRY,
            'amount' => Money::toDecimal($feeMinor),
            'method' => CustomerRepairPaymentMethod::CARD,
            'card_terminal_id' => $approval->card_terminal_id,
            'terminal_reference' => $approval->reference,
            'cash_intake_id' => null,
            'received_by' => $actor->id,
            'received_at' => $now,
            'request_key' => $key,
            'request_fingerprint' => $fingerprint,
        ]);

        $locked->clearTerminalPaymentStart();
        $this->closeAsHandedOver($locked, $actor, $now);

        return $payment;
    }

    private function closeAsHandedOver(CustomerRepair $locked, User $actor, mixed $now): void
    {
        $locked->status = CustomerRepairStatus::HANDED_OVER;
        $locked->closed_by = $actor->id;
        $locked->closed_at = $now;
        $locked->revision++;
        $locked->save();
    }

    /**
     * @throws ValidationException
     */
    private function assertCashBound(Store $store, ?CashIntake $intake, int $amount): void
    {
        if ($intake === null) {
            if (CashboxSession::trackingStarted($store)) {
                throw ValidationException::withMessages(['cashbox' => __('pos.cashbox.errors.cash_intake_required')]);
            }

            return;
        }

        if ($intake->amountMinor() !== $amount) {
            throw ValidationException::withMessages(['final_fee' => __('pos.cashbox.errors.intake_amount_mismatch', [
                'intake' => LocalizedMoney::format($intake->amountMinor()),
                'due' => LocalizedMoney::format($amount),
            ])]);
        }
    }

    /**
     * @throws IdempotencyConflictException
     */
    private function replay(CustomerRepairPayment $existing, User $actor, string $fingerprint, string $key): CustomerRepairPayment
    {
        if (Idempotency::matches($existing->received_by, $existing->request_fingerprint, $actor, $fingerprint)) {
            return $existing;
        }

        if ($existing->request_key === $key) {
            throw new IdempotencyConflictException;
        }

        throw ValidationException::withMessages(['status' => __('pos.repairs.errors.already_paid')]);
    }
}
