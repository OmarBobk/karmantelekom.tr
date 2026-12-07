<?php

declare(strict_types=1);

namespace App\Actions\Customers;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Archive or restore a branch customer (owner only). Archiving only hides the customer from new
 * sale and repair selection; existing sales, debts and their collection, and open repairs stay
 * reachable. A checkout whose payment already started still completes with its customer.
 */
class SetCustomerArchived
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, Customer $customer, bool $archive): Customer
    {
        Gate::forUser($actor)->authorize('changeArchiveState', $customer);

        return DB::transaction(function () use ($actor, $customer, $archive): Customer {
            $locked = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

            if ($locked->isArchived() === $archive) {
                throw ValidationException::withMessages(['status' => $archive
                    ? __('pos.customer_directory.errors.already_archived')
                    : __('pos.customer_directory.errors.already_active')]);
            }

            $locked->archived_at = $archive ? now() : null;
            $locked->save();

            activity('customers')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event($archive ? 'customer_archived' : 'customer_restored')
                ->withProperties([
                    'store_id' => $locked->store_id,
                    'customer_id' => $locked->id,
                ])
                ->log($archive ? "Customer #{$locked->id} archived" : "Customer #{$locked->id} restored");

            return $locked;
        });
    }
}
