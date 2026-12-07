<?php

declare(strict_types=1);

namespace App\Actions\Customers;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Correct an active branch customer's name and phone from the customer directory. The phone is
 * normalized like at the counter and stays unique within the branch, archived customers
 * included. Sales, debts, and repairs keep pointing at the same customer.
 */
class UpdateCustomerDetails
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, Customer $customer, string $name, string $phone): Customer
    {
        if ($customer->store_id === null) {
            throw new AuthorizationException;
        }

        Gate::forUser($actor)->authorize('view', $customer);

        [$name, $phone, $normalized] = SaveCounterCustomer::validatedContact($name, $phone, 'name', 'phone');

        try {
            return DB::transaction(function () use ($actor, $customer, $name, $phone, $normalized): Customer {
                $locked = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

                if ($locked->isArchived()) {
                    throw ValidationException::withMessages(['name' => __('pos.customer_directory.errors.archived')]);
                }

                Gate::forUser($actor)->authorize('update', $locked);

                $owner = Customer::query()
                    ->where('store_id', $locked->store_id)
                    ->where('phone_normalized', $normalized)
                    ->whereKeyNot($locked->id)
                    ->first();

                if ($owner !== null) {
                    throw ValidationException::withMessages(['phone' => self::phoneTakenMessage($owner)]);
                }

                $changes = [];

                if ($name !== $locked->name) {
                    $changes['name'] = ['from' => $locked->name, 'to' => $name];
                    $locked->name = $name;
                }

                if ($normalized !== $locked->phone_normalized) {
                    $changes['phone'] = ['from' => $locked->maskedPhone(), 'to' => '••• '.substr($normalized, -4)];
                    $locked->phone = $phone;
                    $locked->phone_normalized = $normalized;
                }

                if ($changes === []) {
                    throw ValidationException::withMessages(['name' => __('pos.customer_directory.errors.unchanged')]);
                }

                $locked->save();

                activity('customers')
                    ->performedOn($locked)
                    ->causedBy($actor)
                    ->event('customer_updated')
                    ->withProperties([
                        'store_id' => $locked->store_id,
                        'customer_id' => $locked->id,
                        'changes' => $changes,
                    ])
                    ->log("Customer #{$locked->id} details corrected");

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['phone' => __('pos.customer_directory.errors.phone_taken_now')]);
        }
    }

    private static function phoneTakenMessage(Customer $owner): string
    {
        return $owner->isArchived()
            ? __('pos.customer_directory.errors.phone_taken_archived', ['name' => $owner->name])
            : __('pos.customer_directory.errors.phone_taken', ['name' => $owner->name]);
    }
}
