<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Enums\CustomerRepairStatus;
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
 * Fill missing direct costs on a paid, handed-over repair. Already-recorded costs stay fixed;
 * blank keeps a field unknown; an explicit zero is stored.
 */
class CompleteCustomerRepairCosts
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

        return DB::transaction(function () use ($actor, $store, $repair, $parts, $technician, $expectedRevision): CustomerRepair {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            if ($locked->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
            }

            if ($locked->status !== CustomerRepairStatus::HANDED_OVER || $locked->payment()->doesntExist()) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.complete_costs_requires_paid')]);
            }

            if ($locked->parts_cost !== null && $locked->technician_cost !== null) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.costs_already_complete')]);
            }

            $filled = [];

            if ($locked->parts_cost === null) {
                if ($parts !== null) {
                    $locked->parts_cost = $parts;
                    $filled['parts_cost'] = $parts;
                }
            } elseif ($parts !== null && $parts !== $locked->parts_cost) {
                throw ValidationException::withMessages(['parts_cost' => __('pos.repairs.errors.cost_already_recorded')]);
            }

            if ($locked->technician_cost === null) {
                if ($technician !== null) {
                    $locked->technician_cost = $technician;
                    $filled['technician_cost'] = $technician;
                }
            } elseif ($technician !== null && $technician !== $locked->technician_cost) {
                throw ValidationException::withMessages(['technician_cost' => __('pos.repairs.errors.cost_already_recorded')]);
            }

            if ($filled === []) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.complete_costs_required')]);
            }

            $locked->revision++;
            $locked->save();

            activity('customer_repairs')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('repair_costs_completed')
                ->withProperties([
                    'store_id' => $store->id,
                    'customer_repair_id' => $locked->id,
                    'reference' => $locked->reference,
                    ...$filled,
                ])
                ->log("Direct costs completed on {$locked->reference}");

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
