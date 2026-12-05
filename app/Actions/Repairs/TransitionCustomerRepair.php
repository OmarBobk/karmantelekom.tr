<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Enums\CustomerRepairStatus;
use App\Models\CashIntake;
use App\Models\CustomerRepair;
use App\Models\Store;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Advance an open customer repair along Received → In progress → Ready, or close it as returned
 * unrepaired from any open status. Hand-over with payment uses ConfirmCustomerRepairHandover.
 * Rejects stale revisions.
 */
class TransitionCustomerRepair
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, Store $store, CustomerRepair $repair, CustomerRepairStatus $to, int $expectedRevision): CustomerRepair
    {
        Gate::forUser($actor)->authorize('manageCustomerRepairs', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $repair, $to, $expectedRevision): CustomerRepair {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            if ($locked->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['revision' => __('pos.repairs.errors.stale')]);
            }

            if ($locked->status->isClosed()) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.closed')]);
            }

            $from = $locked->status;

            if ($to === CustomerRepairStatus::RETURNED_UNREPAIRED) {
                if (! $from->isOpen()) {
                    throw ValidationException::withMessages(['status' => __('pos.repairs.errors.invalid_transition')]);
                }

                if (
                    CashIntake::query()->where('pending_source', CashIntake::repairSource($locked))->exists()
                    || $locked->hasStartedTerminalPayment()
                    || $locked->lockCardApproval() !== null
                ) {
                    throw ValidationException::withMessages(['status' => __('pos.repairs.errors.payment_unresolved')]);
                }

                $locked->status = CustomerRepairStatus::RETURNED_UNREPAIRED;
                $locked->closed_by = $actor->id;
                $locked->closed_at = now();
                $locked->revision++;
                $locked->save();

                return $locked->fresh();
            }

            if ($to === CustomerRepairStatus::HANDED_OVER) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.handover_requires_payment')]);
            }

            $allowed = match ($from) {
                CustomerRepairStatus::RECEIVED => CustomerRepairStatus::IN_PROGRESS,
                CustomerRepairStatus::IN_PROGRESS => CustomerRepairStatus::READY,
                default => null,
            };

            if ($allowed !== $to) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.invalid_transition')]);
            }

            $now = now();
            $locked->status = $to;

            match ($to) {
                CustomerRepairStatus::IN_PROGRESS => tap($locked, function (CustomerRepair $repair) use ($actor, $now): void {
                    $repair->started_by = $actor->id;
                    $repair->started_at = $now;
                }),
                CustomerRepairStatus::READY => tap($locked, function (CustomerRepair $repair) use ($actor, $now): void {
                    $repair->ready_by = $actor->id;
                    $repair->ready_at = $now;
                }),
                default => null,
            };

            $locked->revision++;
            $locked->save();

            return $locked->fresh();
        });
    }
}
