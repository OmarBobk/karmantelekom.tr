<?php

declare(strict_types=1);

namespace App\Actions\Customers;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Add a customer to a store's counter from a name and phone number.
 *
 * A phone number already on file in the store returns that customer unchanged, also when two
 * counters add the same number at once: the store and normalized phone are unique in the
 * database, and the losing insert reads the winner's row. The result's wasRecentlyCreated
 * tells the caller which happened. An archived customer with that number is refused with
 * directions to restore it, because the number cannot belong to a second customer there.
 */
class SaveCounterCustomer
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, Store $store, string $name, string $phone): Customer
    {
        Gate::forUser($actor)->authorize('usePos', $store);

        [$name, $phone, $normalized] = self::validatedContact($name, $phone, 'customer_name', 'customer_phone');

        $customer = Customer::query()->firstOrCreate(
            ['store_id' => $store->id, 'phone_normalized' => $normalized],
            ['name' => $name, 'phone' => $phone, 'created_by' => $actor->id],
        );

        if ($customer->isArchived()) {
            throw ValidationException::withMessages(['customer_phone' => self::archivedMessage($actor, $customer)]);
        }

        return $customer;
    }

    /**
     * The squished name, the trimmed phone as typed, and its normalized digits.
     *
     * @return array{0: string, 1: string, 2: string}
     *
     * @throws ValidationException
     */
    public static function validatedContact(string $name, string $phone, string $nameField, string $phoneField): array
    {
        $name = Str::squish($name);
        $phone = Str::trim($phone);
        $errors = [];

        if ($name === '' || mb_strlen($name) > Customer::MAX_NAME_LENGTH) {
            $errors[$nameField] = __('pos.customer.errors.name_required', ['max' => Customer::MAX_NAME_LENGTH]);
        }

        $normalized = mb_strlen($phone) > Customer::MAX_PHONE_LENGTH ? null : Customer::normalizePhone($phone);

        if ($normalized === null) {
            $errors[$phoneField] = __('pos.customer.errors.phone_invalid');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$name, $phone, $normalized];
    }

    /**
     * How to get an archived customer back: the owner restores it from the customer directory.
     */
    public static function archivedMessage(User $actor, Customer $customer): string
    {
        return Gate::forUser($actor)->allows('restore', $customer)
            ? __('pos.customer.errors.archived_owner', ['name' => $customer->name])
            : __('pos.customer.errors.archived_employee', ['name' => $customer->name]);
    }
}
