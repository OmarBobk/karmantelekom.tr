<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Exceptions\Purchasing\InvalidAmountException;
use App\Models\CustomerRepair;
use App\Models\Store;
use App\Models\User;
use App\Services\Purchasing\LocalizedMoney;
use App\Services\Purchasing\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Record or clear direct parts/technician costs on an open repair for profit display.
 * Blank clears to unknown; an explicit zero is stored.
 */
class SaveCustomerRepairCosts
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(
        User $actor,
        Store $store,
        CustomerRepair $repair,
        ?string $partsCost,
        ?string $technicianCost,
        int $expectedRevision,
    ): CustomerRepair {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        $parts = $this->parseOptionalCost($partsCost, 'parts_cost');
        $technician = $this->parseOptionalCost($technicianCost, 'technician_cost');

        return DB::transaction(function () use ($repair, $parts, $technician, $expectedRevision): CustomerRepair {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            if ($locked->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
            }

            if ($locked->status->isClosed()) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.closed')]);
            }

            $locked->parts_cost = $parts;
            $locked->technician_cost = $technician;
            $locked->revision++;
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * @throws ValidationException
     */
    private function parseOptionalCost(?string $input, string $field): ?string
    {
        $raw = Str::trim((string) $input);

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
}
