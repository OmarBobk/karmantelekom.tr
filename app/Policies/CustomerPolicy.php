<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Policies\Concerns\RequiresOwnerPermission;
use Illuminate\Support\Collection;

/**
 * Customer directory access. Branch customers follow counter access (use_pos and branch
 * assignment): employees view and correct them in their branches. Only the owner archives and
 * restores, and only the owner sees older customers without a branch, read-only.
 */
class CustomerPolicy
{
    use RequiresOwnerPermission;

    /**
     * Determine whether the user can open the customer directory.
     */
    public function viewAny(User $user): bool
    {
        return self::directoryStores($user)->isNotEmpty();
    }

    /**
     * Determine whether the user can see the customer in the directory.
     */
    public function view(User $user, Customer $customer): bool
    {
        if ($customer->store_id === null) {
            return $this->isOwner($user);
        }

        return $user->can('usePos', $customer->store);
    }

    /**
     * Determine whether the user can correct the name and phone of an active branch customer.
     */
    public function update(User $user, Customer $customer): bool
    {
        return $customer->store_id !== null
            && ! $customer->isArchived()
            && $user->can('usePos', $customer->store);
    }

    /**
     * Determine whether the user can archive an active branch customer (owner only).
     */
    public function archive(User $user, Customer $customer): bool
    {
        return ! $customer->isArchived() && $this->changeArchiveState($user, $customer);
    }

    /**
     * Determine whether the user can restore an archived branch customer (owner only).
     */
    public function restore(User $user, Customer $customer): bool
    {
        return $customer->isArchived() && $this->changeArchiveState($user, $customer);
    }

    /**
     * Determine whether the user may archive or restore this branch customer at all, whatever its
     * current state (owner only). The action checks the state under the row lock.
     */
    public function changeArchiveState(User $user, Customer $customer): bool
    {
        return $customer->store_id !== null
            && $this->isOwner($user)
            && $user->can('usePos', $customer->store);
    }

    public function delete(User $user, Customer $customer): bool
    {
        return false;
    }

    public function forceDelete(User $user, Customer $customer): bool
    {
        return false;
    }

    /**
     * Whether the user sees customers without a branch in the directory.
     */
    public function viewUnassigned(User $user): bool
    {
        return $this->isOwner($user) && $this->viewAny($user);
    }

    /**
     * Branches whose customers the user may see in the directory, re-queried on every call.
     *
     * @return Collection<int, Store>
     */
    public static function directoryStores(User $user): Collection
    {
        return Store::query()->accessibleTo($user)
            ->orderBy('code')
            ->get()
            ->filter(fn (Store $store): bool => $user->can('usePos', $store))
            ->values();
    }

    private function isOwner(User $user): bool
    {
        return $this->ownerHas($user, 'use_pos');
    }
}
