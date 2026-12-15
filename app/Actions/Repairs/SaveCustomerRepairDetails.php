<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Models\CustomerRepair;
use App\Models\Store;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Correct the device fields and optional estimate on one repair. Authorized staff may edit an
 * open job; the owner may also correct a closed job. Writes only those fields, the revision,
 * and an audit entry with the old and new values.
 */
class SaveCustomerRepairDetails
{
    /**
     * @param  array{
     *     phone_model?: mixed,
     *     imei?: mixed,
     *     reported_fault?: mixed,
     *     physical_condition?: mixed,
     *     accessories_received?: mixed,
     * }  $input
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(
        User $actor,
        Store $store,
        CustomerRepair $repair,
        array $input,
        string $estimate,
        int $expectedRevision,
    ): CustomerRepair {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        $fields = CustomerRepairDeviceFields::validate($input);
        $estimatedAmount = SaveCustomerRepairEstimate::canonicalAmount($estimate);

        return DB::transaction(function () use ($actor, $store, $repair, $fields, $estimatedAmount, $expectedRevision): CustomerRepair {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            if ($locked->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
            }

            if ($locked->status->isClosed() && ! $actor->hasRole('admin')) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.closed_details')]);
            }

            $next = [
                ...$fields,
                'estimated_amount' => $estimatedAmount,
            ];
            $changes = [];

            foreach ($next as $field => $value) {
                $current = $locked->{$field};

                if ($current !== $value) {
                    $changes[$field] = ['from' => $current, 'to' => $value];
                }
            }

            if ($changes === []) {
                throw ValidationException::withMessages(['phone_model' => __('pos.repairs.errors.details_unchanged')]);
            }

            $locked->forceFill([
                'phone_model' => $next['phone_model'],
                'imei' => $next['imei'],
                'reported_fault' => $next['reported_fault'],
                'physical_condition' => $next['physical_condition'],
                'accessories_received' => $next['accessories_received'],
                'estimated_amount' => $next['estimated_amount'],
                'revision' => $locked->revision + 1,
            ])->save();

            activity('customer_repairs')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('repair_details_updated')
                ->withProperties([
                    'store_id' => $store->id,
                    'customer_repair_id' => $locked->id,
                    'reference' => $locked->reference,
                    'changes' => $changes,
                ])
                ->log("Repair details corrected on {$locked->reference}");

            return $locked->fresh();
        });
    }
}
