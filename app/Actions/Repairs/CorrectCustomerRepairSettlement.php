<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Enums\CashMovementType;
use App\Enums\CustomerRepairPaymentMethod;
use App\Enums\CustomerRepairStatus;
use App\Exceptions\Inventory\IdempotencyConflictException;
use App\Exceptions\Purchasing\InvalidAmountException;
use App\Models\CashMovement;
use App\Models\CustomerRepair;
use App\Models\CustomerRepairPayment;
use App\Models\CustomerRepairSettlementCorrection;
use App\Models\Store;
use App\Models\User;
use App\Services\Idempotency;
use App\Services\Purchasing\LocalizedMoney;
use App\Services\Purchasing\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Owner-only correction of recorded direct costs and/or the amount actually received on a paid,
 * handed-over repair. The original payment stays immutable; cash corrections append a movement on
 * the original session. Card approvals are left unchanged.
 *
 * Lock order: repair → payment → original cash movement / session when cash amount changes.
 */
class CorrectCustomerRepairSettlement
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws IdempotencyConflictException
     */
    public function __invoke(
        User $actor,
        Store $store,
        CustomerRepair $repair,
        string $partsCost,
        string $technicianCost,
        string $receivedAmount,
        string $reason,
        string $requestKey,
        int $expectedRevision,
    ): CustomerRepair {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        if (! $actor->hasRole('admin')) {
            throw new AuthorizationException;
        }

        $key = Idempotency::key($requestKey);
        $reason = Str::squish($reason);

        if ($reason === '' || mb_strlen($reason) > CustomerRepairSettlementCorrection::MAX_REASON_LENGTH) {
            throw ValidationException::withMessages([
                'correction_reason' => __('pos.repairs.errors.correction_reason_required', [
                    'max' => CustomerRepairSettlementCorrection::MAX_REASON_LENGTH,
                ]),
            ]);
        }

        $parts = $this->parseOptionalCost($partsCost, 'parts_cost');
        $technician = $this->parseOptionalCost($technicianCost, 'technician_cost');

        try {
            $feeMinor = Money::parse(LocalizedMoney::toCanonical($receivedAmount), Money::MAX_TOTAL_AMOUNT);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['received_amount' => __('pos.repairs.errors.fee_invalid')]);
        }

        $feeDecimal = Money::toDecimal($feeMinor);
        $fingerprint = Idempotency::fingerprint([
            'operation' => 'customer_repair_settlement_correction',
            'store_id' => $store->id,
            'repair_id' => $repair->id,
            'parts_cost' => $parts,
            'technician_cost' => $technician,
            'received_amount' => $feeDecimal,
            'reason' => $reason,
        ]);

        try {
            return DB::transaction(function () use (
                $actor,
                $store,
                $repair,
                $parts,
                $technician,
                $feeMinor,
                $reason,
                $key,
                $fingerprint,
                $expectedRevision,
            ): CustomerRepair {
                $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();
                $existing = CustomerRepairSettlementCorrection::query()->where('request_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $actor, $fingerprint, $locked);
                }

                if ($locked->revision !== $expectedRevision) {
                    throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
                }

                if ($locked->status !== CustomerRepairStatus::HANDED_OVER) {
                    throw ValidationException::withMessages(['status' => __('pos.repairs.errors.settlement_requires_paid')]);
                }

                $payment = CustomerRepairPayment::query()
                    ->where('customer_repair_id', $locked->id)
                    ->lockForUpdate()
                    ->first();

                if ($payment === null) {
                    throw ValidationException::withMessages(['status' => __('pos.repairs.errors.settlement_requires_paid')]);
                }

                $currentFee = $payment->effectiveAmountMinor();
                $changes = [];

                if ($parts !== $locked->parts_cost) {
                    $changes['parts_cost'] = ['from' => $locked->parts_cost, 'to' => $parts];
                }

                if ($technician !== $locked->technician_cost) {
                    $changes['technician_cost'] = ['from' => $locked->technician_cost, 'to' => $technician];
                }

                if ($feeMinor !== $currentFee) {
                    $changes['received_amount'] = [
                        'from' => Money::toDecimal($currentFee),
                        'to' => Money::toDecimal($feeMinor),
                    ];
                }

                if ($changes === []) {
                    throw ValidationException::withMessages(['received_amount' => __('pos.repairs.errors.settlement_unchanged')]);
                }

                $now = now();
                $correction = CustomerRepairSettlementCorrection::query()->create([
                    'store_id' => $store->id,
                    'customer_repair_id' => $locked->id,
                    'customer_repair_payment_id' => $payment->id,
                    'previous_parts_cost' => $locked->parts_cost,
                    'new_parts_cost' => $parts,
                    'previous_technician_cost' => $locked->technician_cost,
                    'new_technician_cost' => $technician,
                    'previous_amount' => Money::toDecimal($currentFee),
                    'new_amount' => Money::toDecimal($feeMinor),
                    'reason' => $reason,
                    'adjusted_by' => $actor->id,
                    'adjusted_at' => $now,
                    'request_key' => $key,
                    'request_fingerprint' => $fingerprint,
                ]);

                if (isset($changes['parts_cost']) || isset($changes['technician_cost'])) {
                    $locked->parts_cost = $parts;
                    $locked->technician_cost = $technician;
                }

                if (isset($changes['received_amount']) && $payment->method === CustomerRepairPaymentMethod::CASH) {
                    $this->postCashCorrection($actor, $store, $payment, $correction, $feeMinor - $currentFee, $payment->received_at);
                }

                $locked->revision++;
                $locked->save();

                activity('customer_repairs')
                    ->performedOn($locked)
                    ->causedBy($actor)
                    ->event('repair_settlement_corrected')
                    ->withProperties([
                        'store_id' => $store->id,
                        'customer_repair_id' => $locked->id,
                        'customer_repair_payment_id' => $payment->id,
                        'correction_id' => $correction->id,
                        'reference' => $locked->reference,
                        'reason' => $reason,
                        'method' => $payment->method->value,
                        'changes' => $changes,
                    ])
                    ->log("Settlement corrected on {$locked->reference}");

                return $locked->fresh(['payment.latestSettlementCorrection', 'cardApproval']);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = CustomerRepairSettlementCorrection::query()->where('request_key', $key)->first();

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $actor, $fingerprint, $repair->fresh() ?? $repair);
        }
    }

    /**
     * @throws ValidationException
     */
    private function parseOptionalCost(string $input, string $field): ?string
    {
        $raw = Str::trim($input);

        if ($raw === '') {
            return null;
        }

        try {
            $minor = LocalizedMoney::parse($raw, Money::MAX_TOTAL_AMOUNT, allowZero: true);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages([
                $field => __('pos.errors.amount_format', ['example' => LocalizedMoney::EXAMPLE]),
            ]);
        }

        return Money::toDecimal($minor);
    }

    /**
     * @throws ValidationException
     */
    private function postCashCorrection(
        User $actor,
        Store $store,
        CustomerRepairPayment $payment,
        CustomerRepairSettlementCorrection $correction,
        int $deltaMinor,
        mixed $occurredAt,
    ): void {
        if ($deltaMinor === 0) {
            return;
        }

        $original = CashMovement::query()
            ->where('customer_repair_payment_id', $payment->id)
            ->lockForUpdate()
            ->first();

        if ($original === null) {
            throw ValidationException::withMessages(['received_amount' => __('pos.repairs.errors.cash_movement_missing')]);
        }

        $type = $deltaMinor > 0
            ? CashMovementType::REPAIR_CASH_CORRECTION_IN
            : CashMovementType::REPAIR_CASH_CORRECTION_OUT;

        CashMovement::query()->create([
            'store_id' => $store->id,
            'cashbox_session_id' => $original->cashbox_session_id,
            'type' => $type,
            'direction' => $type->direction(),
            'amount' => Money::toDecimal(abs($deltaMinor)),
            'cash_intake_id' => null,
            'sale_payment_id' => null,
            'customer_payment_id' => null,
            'customer_repair_payment_id' => null,
            'customer_repair_settlement_correction_id' => $correction->id,
            'cash_payout_id' => null,
            'expense_id' => null,
            'supplier_cash_payout_id' => null,
            'supplier_payment_id' => null,
            'cashbox_transfer_id' => null,
            'user_id' => $actor->id,
            'occurred_at' => $occurredAt,
        ]);
    }

    /**
     * @throws IdempotencyConflictException
     */
    private function replay(
        CustomerRepairSettlementCorrection $existing,
        User $actor,
        string $fingerprint,
        CustomerRepair $repair,
    ): CustomerRepair {
        Idempotency::assertReplay($existing->adjusted_by, $existing->request_fingerprint, $actor, $fingerprint);

        return $repair->fresh(['payment.latestSettlementCorrection', 'cardApproval']) ?? $repair;
    }
}
