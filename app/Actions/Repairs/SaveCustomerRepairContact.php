<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Models\Customer;
use App\Models\CustomerRepair;
use App\Models\Store;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Correct the customer name and/or phone on one open repair (including Ready). The values are
 * stored on the repair only: the linked customer record and the customer's other repairs are
 * untouched. A blank field keeps its current value. Advances the revision.
 */
class SaveCustomerRepairContact
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(
        User $actor,
        Store $store,
        CustomerRepair $repair,
        ?string $name,
        ?string $phone,
        int $expectedRevision,
    ): CustomerRepair {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        $name = Str::squish((string) $name);
        $phone = Str::trim((string) $phone);
        $errors = [];
        $normalized = null;

        if ($name !== '' && mb_strlen($name) > Customer::MAX_NAME_LENGTH) {
            $errors['contact_name'] = __('pos.customer.errors.name_required', ['max' => Customer::MAX_NAME_LENGTH]);
        }

        if ($phone !== '') {
            $normalized = mb_strlen($phone) > Customer::MAX_PHONE_LENGTH ? null : Customer::normalizePhone($phone);

            if ($normalized === null) {
                $errors['contact_phone'] = __('pos.customer.errors.phone_invalid');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($actor, $store, $repair, $name, $phone, $normalized, $expectedRevision): CustomerRepair {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            if ($locked->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
            }

            if ($locked->status->isClosed()) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.closed')]);
            }

            $locked->loadMissing('customer:id,name,phone,phone_normalized');
            $changes = [];

            if ($name !== '' && $name !== $locked->contactName()) {
                $changes['name'] = ['from' => $locked->contactName(), 'to' => $name];
                $locked->contact_name = $name;
            }

            if ($normalized !== null && $normalized !== ($locked->contact_phone_normalized ?? $locked->customer?->phone_normalized)) {
                $changes['phone'] = ['from' => $locked->maskedContactPhone(), 'to' => '••• '.substr($normalized, -4)];
                $locked->contact_phone = $phone;
                $locked->contact_phone_normalized = $normalized;
            }

            if ($changes === []) {
                throw ValidationException::withMessages(['contact_name' => __('pos.repairs.errors.contact_unchanged')]);
            }

            $locked->revision++;
            $locked->save();

            activity('customer_repairs')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('repair_contact_updated')
                ->withProperties([
                    'store_id' => $store->id,
                    'customer_repair_id' => $locked->id,
                    'reference' => $locked->reference,
                    'changes' => $changes,
                ])
                ->log("Customer details corrected on {$locked->reference}");

            return $locked->fresh();
        });
    }
}
