<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Enums\CustomerRepairStatus;
use App\Exceptions\Inventory\IdempotencyConflictException;
use App\Models\Customer;
use App\Models\CustomerRepair;
use App\Models\CustomerRepairNumberSequence;
use App\Models\Store;
use App\Models\User;
use App\Services\Idempotency;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Register a customer-owned phone left at a branch. Issues a stable intake reference and never
 * touches inventory, sales, or the cashbox. A retry with the same request key returns the same job.
 */
class IntakeCustomerRepair
{
    /**
     * @param  array{
     *     customer_id?: mixed,
     *     phone_model?: mixed,
     *     imei?: mixed,
     *     reported_fault?: mixed,
     *     physical_condition?: mixed,
     *     accessories_received?: mixed,
     * }  $input
     *
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws IdempotencyConflictException
     */
    public function __invoke(User $actor, Store $store, array $input, string $requestKey): CustomerRepair
    {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        $key = Idempotency::key($requestKey);

        $validated = Validator::make($input, [
            'customer_id' => ['required', 'integer'],
        ], [], [
            'customer_id' => __('pos.repairs.fields.customer'),
        ])->validate();

        $fields = CustomerRepairDeviceFields::validate($input);
        $phoneModel = $fields['phone_model'];
        $imei = $fields['imei'];
        $fault = $fields['reported_fault'];
        $condition = $fields['physical_condition'];
        $accessories = $fields['accessories_received'];

        $customerId = (int) $validated['customer_id'];
        $payload = [
            'operation' => 'customer_repair_intake',
            'store_id' => $store->id,
            'customer_id' => $customerId,
            'phone_model' => $phoneModel,
            'imei' => $imei,
            'reported_fault' => $fault,
            'physical_condition' => $condition,
            'accessories_received' => $accessories,
        ];
        $fingerprint = Idempotency::fingerprint($payload);

        try {
            return DB::transaction(function () use ($actor, $store, $customerId, $phoneModel, $imei, $fault, $condition, $accessories, $key, $fingerprint): CustomerRepair {
                $existing = CustomerRepair::query()->where('request_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $actor, $fingerprint);
                }

                // Sequence before customer: one branch-wide lock order. Lock first, re-check the
                // request key, then increment so a concurrent replay does not burn a number.
                $sequenceRow = $this->lockSequence($store);
                $existing = CustomerRepair::query()->where('request_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $actor, $fingerprint);
                }

                $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->first();

                if ($customer === null || $customer->store_id !== $store->id) {
                    throw ValidationException::withMessages(['customer_id' => __('pos.repairs.errors.customer_unavailable')]);
                }

                if ($customer->isArchived()) {
                    throw ValidationException::withMessages(['customer_id' => __('pos.customer.errors.archived_selected', ['name' => $customer->name])]);
                }

                $sequenceRow->last_number++;
                $sequenceRow->save();
                $sequence = $sequenceRow->last_number;
                $now = now();

                return CustomerRepair::query()->create([
                    'store_id' => $store->id,
                    'customer_id' => $customer->id,
                    'sequence' => $sequence,
                    'reference' => CustomerRepair::formatReference($store, $sequence),
                    'phone_model' => $phoneModel,
                    'imei' => $imei,
                    'reported_fault' => $fault,
                    'physical_condition' => $condition,
                    'accessories_received' => $accessories,
                    'status' => CustomerRepairStatus::RECEIVED,
                    'estimated_amount' => null,
                    'revision' => 0,
                    'request_key' => $key,
                    'request_fingerprint' => $fingerprint,
                    'received_by' => $actor->id,
                    'received_at' => $now,
                ]);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = CustomerRepair::query()->where('request_key', $key)->first();

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $actor, $fingerprint);
        }
    }

    /**
     * Same first-use idea as FinalizeCheckout / SaleNumberSequence (insertOrIgnore + lock).
     * Lock an existing row first so concurrent waiters never mix INSERT IGNORE with FOR UPDATE
     * on the same key (MariaDB can deadlock that pair). Insert only when the branch has none.
     */
    private function lockSequence(Store $store): CustomerRepairNumberSequence
    {
        $sequence = CustomerRepairNumberSequence::query()->whereKey($store->id)->lockForUpdate()->first();

        if ($sequence !== null) {
            return $sequence;
        }

        CustomerRepairNumberSequence::query()->insertOrIgnore([
            'store_id' => $store->id,
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return CustomerRepairNumberSequence::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @throws IdempotencyConflictException
     */
    private function replay(CustomerRepair $existing, User $actor, string $fingerprint): CustomerRepair
    {
        Idempotency::assertReplay($existing->received_by, $existing->request_fingerprint, $actor, $fingerprint);

        return $existing;
    }
}
