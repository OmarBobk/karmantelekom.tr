<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Actions\Pos\RecordCardApproval;
use App\Actions\Pos\ResolveVoidedApproval;
use App\Enums\CustomerRepairStatus;
use App\Enums\TerminalPaymentOutcome;
use App\Models\CustomerRepair;
use App\Models\Store;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Owner clears a started repair terminal charge that never produced an approval in the app.
 */
class ResolveRepairTerminalPayment
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(
        User $actor,
        Store $store,
        CustomerRepair $repair,
        string $terminalPaymentKey,
        ?string $outcome,
        ?string $voidReference,
        ?string $note,
    ): CustomerRepair {
        Gate::forUser($actor)->authorize('manageCashbox', $store);

        if ($repair->store_id !== $store->id) {
            throw new AuthorizationException;
        }

        $outcome = TerminalPaymentOutcome::tryFrom((string) $outcome);
        $voidReference = RecordCardApproval::normalizeReference($voidReference);
        $note = Str::trim((string) $note);
        $errors = [];

        if ($outcome === null) {
            $errors['terminal_outcome'] = __('pos.errors.terminal_outcome_required');
        }

        if ($outcome === TerminalPaymentOutcome::VOIDED && ($voidReference === '' || mb_strlen($voidReference) > RecordCardApproval::MAX_REFERENCE_LENGTH || preg_match('/^[A-Z0-9\-\/]+$/', $voidReference) !== 1)) {
            $errors['void_reference'] = __('pos.errors.reference_invalid', ['max' => RecordCardApproval::MAX_REFERENCE_LENGTH]);
        }

        if ($note === '' || mb_strlen($note) > ResolveVoidedApproval::MAX_NOTE_LENGTH) {
            $errors['void_note'] = __('pos.errors.void_note_required', ['max' => ResolveVoidedApproval::MAX_NOTE_LENGTH]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($actor, $store, $repair, $terminalPaymentKey, $outcome, $voidReference, $note): CustomerRepair {
            $locked = CustomerRepair::query()->whereKey($repair->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CustomerRepairStatus::READY) {
                throw ValidationException::withMessages(['status' => __('pos.repairs.errors.collect_requires_ready')]);
            }

            if ($locked->lockCardApproval() !== null) {
                throw ValidationException::withMessages(['method' => __('pos.errors.terminal_payment_has_approval')]);
            }

            if (! $locked->hasStartedTerminalPayment()) {
                if ($locked->terminal_payment_cleared_key !== null && hash_equals($locked->terminal_payment_cleared_key, $terminalPaymentKey)) {
                    return $locked;
                }

                throw ValidationException::withMessages(['method' => __('pos.errors.no_terminal_payment')]);
            }

            if (! hash_equals((string) $locked->terminal_payment_key, $terminalPaymentKey)) {
                throw ValidationException::withMessages(['method' => __('pos.errors.terminal_payment_stale')]);
            }

            $clearedKey = $locked->terminal_payment_key;
            $locked->clearTerminalPaymentStart($clearedKey);

            activity('cashbox')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('repair_terminal_payment_resolved')
                ->withProperties([
                    'store_id' => $store->id,
                    'customer_repair_id' => $locked->id,
                    'terminal_payment_key' => $clearedKey,
                    'outcome' => $outcome?->value,
                    'void_reference' => $voidReference === '' ? null : $voidReference,
                    'note' => $note,
                ])
                ->log("Repair terminal payment on {$locked->reference} cleared");

            return $locked->fresh() ?? $locked;
        });
    }
}
