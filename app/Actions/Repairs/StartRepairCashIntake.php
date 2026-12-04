<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Actions\Cashbox\CashIntakePosting;
use App\Enums\CashIntakeSource;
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
 * Bind the full repair fee to the open cashbox session before staff take the cash at handover.
 *
 * Lock order: repair row, then store share / open session inside CashIntakePosting::bind.
 */
class StartRepairCashIntake
{
    /**
     * @param  string|null  $amount  Canonical decimal.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, Store $store, CustomerRepair $repair, ?string $amount, string $requestKey): CashIntake
    {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        if (! Str::isUuid($requestKey)) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.request_conflict')]);
        }

        try {
            $amountMinor = Money::parse((string) $amount, Money::MAX_TOTAL_AMOUNT);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.fee_invalid')]);
        }

        return DB::transaction(function () use ($actor, $store, $repair, $amountMinor, $requestKey): CashIntake {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            $existing = CashIntake::query()->where('request_key', $requestKey)->first();

            if ($existing !== null) {
                if ($existing->customer_repair_id !== $locked->id || $existing->started_by !== $actor->id || $existing->amountMinor() !== $amountMinor) {
                    throw ValidationException::withMessages(['final_fee' => __('pos.repairs.errors.request_conflict')]);
                }

                return $existing;
            }

            if ($locked->status !== CustomerRepairStatus::READY) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.collect_requires_ready')]);
            }

            if ($locked->payment()->exists()) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.already_paid')]);
            }

            if ($locked->hasStartedTerminalPayment() || $locked->cardApproval()->exists()) {
                throw ValidationException::withMessages(['method' => __('pos.repairs.errors.card_blocks_cash')]);
            }

            if (CashIntake::query()->where('pending_source', CashIntake::repairSource($locked))->exists()) {
                throw ValidationException::withMessages(['cashbox' => __('pos.cashbox.errors.intake_already_pending')]);
            }

            return CashIntakePosting::bind($actor, $store, CashIntakeSource::CUSTOMER_REPAIR, $locked->id, $amountMinor, $requestKey);
        });
    }
}
