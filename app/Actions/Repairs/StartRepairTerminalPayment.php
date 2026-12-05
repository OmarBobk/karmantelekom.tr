<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Enums\CustomerRepairStatus;
use App\Exceptions\Purchasing\InvalidAmountException;
use App\Models\CashIntake;
use App\Models\CustomerRepair;
use App\Models\Store;
use App\Models\User;
use App\Services\Purchasing\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Record that the cashier is about to charge the repair fee on an external terminal.
 *
 * @phpstan-type TerminalStart array{repair: CustomerRepair, is_new: bool}
 */
class StartRepairTerminalPayment
{
    /**
     * @param  string|null  $amount  Canonical decimal.
     * @return array{repair: CustomerRepair, is_new: bool}
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(
        User $actor,
        Store $store,
        CustomerRepair $repair,
        int $expectedRevision,
        string $requestKey,
        int $terminalId,
        ?string $amount,
    ): array {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        if (! Str::isUuid($requestKey)) {
            throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.request_conflict')]);
        }

        try {
            $amountMinor = Money::parse((string) $amount, Money::MAX_TOTAL_AMOUNT);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.fee_invalid')]);
        }

        $terminal = $store->cardTerminals()->active()->whereKey($terminalId)->first();

        if ($terminal === null) {
            throw ValidationException::withMessages(['card_terminal' => __('pos.errors.terminal_unavailable')]);
        }

        return DB::transaction(function () use ($actor, $repair, $expectedRevision, $requestKey, $terminal, $amountMinor): array {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasStartedTerminalPayment()) {
                $same = $locked->terminal_payment_request_key === $requestKey
                    && $locked->terminal_payment_terminal_id === $terminal->id
                    && $locked->terminalPaymentAmountMinor() === $amountMinor;

                if (! $same) {
                    throw ValidationException::withMessages(['method' => __('pos.errors.terminal_payment_already_started')]);
                }

                return ['repair' => $locked, 'is_new' => false];
            }

            if ($locked->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
            }

            if ($locked->status !== CustomerRepairStatus::READY) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.collect_requires_ready')]);
            }

            if ($locked->payment()->exists()) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.already_paid')]);
            }

            if ($locked->cardApproval()->exists()) {
                throw ValidationException::withMessages(['method' => __('pos.errors.approval_already_recorded')]);
            }

            if (CashIntake::query()->where('pending_source', CashIntake::repairSource($locked))->exists()) {
                throw ValidationException::withMessages(['method' => __('pos.cashbox.errors.card_after_cash_intake')]);
            }

            $locked->forceFill([
                'terminal_payment_key' => (string) Str::uuid(),
                'terminal_payment_request_key' => $requestKey,
                'terminal_payment_cleared_key' => null,
                'terminal_payment_terminal_id' => $terminal->id,
                'terminal_payment_amount' => Money::toDecimal($amountMinor),
                'terminal_payment_started_by' => $actor->id,
                'terminal_payment_started_at' => now(),
                'revision' => $locked->revision + 1,
            ])->save();

            return ['repair' => $locked->fresh(), 'is_new' => true];
        });
    }
}
