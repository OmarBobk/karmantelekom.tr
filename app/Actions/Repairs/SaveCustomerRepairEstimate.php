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
use Illuminate\Validation\ValidationException;

/**
 * Set or clear the optional TRY estimate on an open customer repair. Advances revision so a
 * stale detail form cannot overwrite a newer change.
 */
class SaveCustomerRepairEstimate
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, Store $store, CustomerRepair $repair, string $amount, int $expectedRevision): CustomerRepair
    {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        $canonical = self::canonicalAmount($amount);

        return DB::transaction(function () use ($repair, $canonical, $expectedRevision): CustomerRepair {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            if ($locked->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
            }

            if ($locked->status->isClosed()) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.closed')]);
            }

            $locked->estimated_amount = $canonical;
            $locked->revision++;
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Optional TRY estimate: blank stays null; otherwise the same localized parse as the estimate form.
     *
     * @throws ValidationException
     */
    public static function canonicalAmount(string $amount): ?string
    {
        $canonical = trim($amount);

        if ($canonical === '') {
            return null;
        }

        try {
            $minor = LocalizedMoney::parse($amount, Money::MAX_TOTAL_AMOUNT, allowZero: true);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['estimated_amount' => __('pos.repairs.errors.estimate_invalid')]);
        }

        return Money::toDecimal($minor);
    }
}
