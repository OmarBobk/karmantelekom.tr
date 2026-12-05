<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Actions\Pos\RecordCardApproval;
use App\Enums\CardApprovalStatus;
use App\Enums\Currency;
use App\Enums\CustomerRepairStatus;
use App\Exceptions\Purchasing\InvalidAmountException;
use App\Models\CardApproval;
use App\Models\CardTerminal;
use App\Models\CustomerRepair;
use App\Models\CustomerRepairCardApproval;
use App\Models\Store;
use App\Models\User;
use App\Services\Purchasing\LocalizedMoney;
use App\Services\Purchasing\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Record a terminal approval for a started repair card charge.
 */
class RecordRepairCardApproval
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(
        User $actor,
        Store $store,
        CustomerRepair $repair,
        int $expectedRevision,
        string $terminalPaymentKey,
        int $terminalId,
        ?string $reference,
        ?string $amount,
    ): CustomerRepairCardApproval {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        $reference = RecordCardApproval::normalizeReference($reference);

        if ($reference === '' || mb_strlen($reference) > RecordCardApproval::MAX_REFERENCE_LENGTH || preg_match('/^[A-Z0-9\-\/]+$/', $reference) !== 1) {
            throw ValidationException::withMessages(['card_reference' => __('pos.errors.reference_invalid', ['max' => RecordCardApproval::MAX_REFERENCE_LENGTH])]);
        }

        if (RecordCardApproval::looksLikeCardNumber($reference)) {
            throw ValidationException::withMessages(['card_reference' => __('pos.errors.reference_card_number')]);
        }

        try {
            $amountMinor = Money::parse((string) $amount, Money::MAX_TOTAL_AMOUNT);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.fee_invalid')]);
        }

        $terminal = $store->cardTerminals()->whereKey($terminalId)->first();

        if ($terminal === null) {
            throw ValidationException::withMessages(['card_terminal' => __('pos.errors.terminal_unavailable')]);
        }

        try {
            return DB::transaction(function () use ($actor, $repair, $expectedRevision, $terminalPaymentKey, $terminal, $reference, $amountMinor): CustomerRepairCardApproval {
                $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();
                CardTerminal::query()->whereKey($terminal->id)->lockForUpdate()->firstOrFail();
                $existing = $locked->lockCardApproval();

                if ($existing !== null) {
                    return $this->replay($existing, $actor, $terminalPaymentKey, $terminal->id, $reference, $amountMinor);
                }

                if ($locked->revision !== $expectedRevision) {
                    throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
                }

                if ($locked->status !== CustomerRepairStatus::READY) {
                    throw ValidationException::withMessages(['status' => __('pos.repairs.errors.collect_requires_ready')]);
                }

                if (! $locked->hasStartedTerminalPayment()) {
                    throw ValidationException::withMessages(['method' => __('pos.errors.terminal_payment_not_started')]);
                }

                if (! hash_equals((string) $locked->terminal_payment_key, $terminalPaymentKey)) {
                    throw ValidationException::withMessages(['method' => __('pos.errors.terminal_payment_stale')]);
                }

                if ($locked->terminal_payment_terminal_id !== $terminal->id) {
                    throw ValidationException::withMessages(['card_terminal' => __('pos.errors.terminal_payment_terminal_mismatch')]);
                }

                if ($locked->terminalPaymentAmountMinor() !== $amountMinor) {
                    throw ValidationException::withMessages(['final_fee' => __('pos.errors.terminal_payment_amount_mismatch', [
                        'amount' => LocalizedMoney::format((int) $locked->terminalPaymentAmountMinor()),
                    ])]);
                }

                if (CardApproval::query()->where('card_terminal_id', $terminal->id)->where('reference', $reference)->exists()) {
                    throw ValidationException::withMessages(['card_reference' => __('pos.errors.reference_used')]);
                }

                return CustomerRepairCardApproval::query()->create([
                    'customer_repair_id' => $locked->id,
                    'terminal_payment_key' => $locked->terminal_payment_key,
                    'store_id' => $locked->store_id,
                    'card_terminal_id' => $terminal->id,
                    'reference' => $reference,
                    'currency' => Currency::TRY,
                    'amount' => Money::toDecimal($amountMinor),
                    'status' => CardApprovalStatus::APPROVED,
                    'recorded_by' => $actor->id,
                    'recorded_at' => now(),
                ]);
            }, 5);
        } catch (UniqueConstraintViolationException) {
            $existing = $repair->cardApproval()->first();

            if ($existing !== null) {
                return $this->replay($existing, $actor, $terminalPaymentKey, $terminal->id, $reference, $amountMinor);
            }

            throw ValidationException::withMessages(['card_reference' => __('pos.errors.reference_used')]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function replay(
        CustomerRepairCardApproval $existing,
        User $actor,
        string $terminalPaymentKey,
        int $terminalId,
        string $reference,
        int $amountMinor,
    ): CustomerRepairCardApproval {
        $same = $existing->recorded_by === $actor->id
            && hash_equals($existing->terminal_payment_key, $terminalPaymentKey)
            && $existing->card_terminal_id === $terminalId
            && $existing->reference === $reference
            && $existing->amountMinor() === $amountMinor;

        if (! $same) {
            throw ValidationException::withMessages(['card_reference' => __('pos.errors.reference_used')]);
        }

        return $existing;
    }
}
