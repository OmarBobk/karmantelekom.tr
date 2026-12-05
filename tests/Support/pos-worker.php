<?php

declare(strict_types=1);

/*
 * Test-only worker for the POS concurrency tests: runs one counter, customer payment, cashbox,
 * or inventory action in its own
 * process (own database connection) and prints the outcome as JSON.
 *
 * Usage: php tests/Support/pos-worker.php '<json payload>'
 */

use App\Actions\Cashbox\CloseCashboxSession;
use App\Actions\Cashbox\OpenCashboxSession;
use App\Actions\Cashbox\StartSaleCashIntake;
use App\Actions\Catalog\GenerateInternalBarcode;
use App\Actions\Catalog\SaveProductDefinition;
use App\Actions\Customers\RecordCustomerPayment;
use App\Actions\Customers\SaveCounterCustomer;
use App\Actions\Expenses\ConfirmCashPayout;
use App\Actions\Expenses\SubmitExpense;
use App\Actions\Inventory\DeclareQuantityCost;
use App\Actions\Inventory\DeviceCostInput;
use App\Actions\Inventory\RecordDeviceCost;
use App\Actions\Inventory\RecordInspection;
use App\Actions\Inventory\RecordStockCount;
use App\Actions\Inventory\ReverseDeviceCost;
use App\Actions\Pos\FinalizeCheckout;
use App\Actions\Pos\RecordCardApproval;
use App\Actions\Pos\StartTerminalPayment;
use App\Actions\Repairs\ConfirmCustomerRepairHandover;
use App\Actions\Repairs\IntakeCustomerRepair;
use App\Actions\Repairs\RecordRepairCardApproval;
use App\Enums\InspectionOutcome;
use App\Enums\SalePaymentMethod;
use App\Enums\UnitStatus;
use App\Exceptions\Inventory\IdempotencyConflictException;
use App\Exceptions\Inventory\StaleUnitStateException;
use App\Models\Customer;
use App\Models\CustomerRepair;
use App\Models\ProductDefinition;
use App\Models\SalePayment;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || config('database.connections.'.config('database.default').'.database') !== 'dev_store_testing') {
    fwrite(STDERR, "Refusing to run outside the isolated testing database.\n");
    exit(2);
}

$payload = json_decode($argv[1] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
$actor = User::query()->findOrFail($payload['actor_id']);
$store = Store::query()->findOrFail($payload['store_id']);

if ($payload['fail_late'] ?? false) {
    SalePayment::creating(function (SalePayment $payment): void {
        if ($payment->method === SalePaymentMethod::CASH) {
            throw new RuntimeException('Simulated failure after the sale rows were written.');
        }
    });
}

try {
    $result = match ($payload['operation']) {
        'finalize' => (function () use ($actor, $store, $payload): array {
            $sale = app(FinalizeCheckout::class)($actor, $store, $payload['attempt_key'], $payload['revision'], $payload['cash'] ?? null, $payload['cash_intake_id'] ?? null);

            return ['status' => 'ok', 'sale_id' => $sale->id, 'number' => $sale->number];
        })(),
        'approve' => (function () use ($actor, $store, $payload): array {
            $approval = app(RecordCardApproval::class)($actor, $store, $payload['attempt_key'], $payload['revision'], $payload['payment_key'], $payload['terminal_id'], $payload['reference'], $payload['amount']);

            return ['status' => 'ok', 'approval_id' => $approval->id];
        })(),
        'start' => (function () use ($actor, $store, $payload): array {
            $start = app(StartTerminalPayment::class)($actor, $store, $payload['attempt_key'], $payload['revision'], $payload['request_key'], $payload['terminal_id'], $payload['amount']);

            return ['status' => 'ok', 'payment_key' => $start->paymentKey(), 'new_start' => $start->isNewStart];
        })(),
        'inspect' => (function () use ($actor, $store, $payload): array {
            app(RecordInspection::class)(
                $actor, $store, $payload['unit_id'], UnitStatus::from($payload['expected_status']), $payload['expected_revision'],
                InspectionOutcome::NEEDS_REPAIR, null, 'Concurrent inspection', $payload['key'],
            );

            return ['status' => 'ok'];
        })(),
        'count' => (function () use ($actor, $store, $payload): array {
            $movement = app(RecordStockCount::class)(
                $actor, $store, ProductDefinition::query()->findOrFail($payload['definition_id']),
                $payload['counted'], $payload['count_started_after'], 'Concurrent count', $payload['key'],
            );

            return ['status' => $movement === null ? 'unchanged' : 'ok'];
        })(),
        'declare' => (function () use ($actor, $store, $payload): array {
            $declaration = app(DeclareQuantityCost::class)(
                $actor,
                $store,
                ProductDefinition::query()->findOrFail($payload['definition_id']),
                $payload['expected_quantity'],
                $payload['declared_total'],
                $payload['reason'] ?? 'Concurrent declaration',
                $payload['key'],
            );

            return ['status' => 'ok', 'declaration_id' => $declaration->id, 'created' => $declaration->wasRecentlyCreated];
        })(),
        'record_device_cost' => (function () use ($actor, $store, $payload): array {
            $movement = app(RecordDeviceCost::class)(
                $actor,
                $store,
                $payload['unit_id'],
                DeviceCostInput::fromInput(
                    $payload['category'],
                    $payload['description'] ?? $payload['note'] ?? null,
                    $payload['amount'] ?? null,
                    $payload['currency'] ?? 'TRY',
                    (bool) ($payload['unknown'] ?? false),
                ),
                null,
                $payload['key'],
            );

            return ['status' => 'ok', 'movement_id' => $movement->id];
        })(),
        'reverse_device_cost' => (function () use ($actor, $store, $payload): array {
            $movement = app(ReverseDeviceCost::class)(
                $actor,
                $store,
                $payload['unit_id'],
                $payload['entry_id'],
                $payload['reason'] ?? 'Concurrent reverse',
                null,
                $payload['key'],
            );

            return ['status' => 'ok', 'movement_id' => $movement->id];
        })(),
        'customer' => (function () use ($actor, $store, $payload): array {
            $customer = app(SaveCounterCustomer::class)($actor, $store, $payload['name'], $payload['phone']);

            return ['status' => 'ok', 'customer_id' => $customer->id, 'created' => $customer->wasRecentlyCreated];
        })(),
        'customer_payment' => (function () use ($actor, $store, $payload): array {
            $payment = app(RecordCustomerPayment::class)($actor, $store, Customer::query()->findOrFail($payload['customer_id']), $payload['input'], $payload['key']);

            return ['status' => 'ok', 'payment_id' => $payment->id, 'created' => $payment->wasRecentlyCreated];
        })(),
        'customer_repair_intake' => (function () use ($actor, $store, $payload): array {
            $repair = app(IntakeCustomerRepair::class)($actor, $store, $payload['input'], $payload['key']);

            return [
                'status' => 'ok',
                'repair_id' => $repair->id,
                'reference' => $repair->reference,
                'created' => $repair->wasRecentlyCreated,
            ];
        })(),
        'customer_repair_handover' => (function () use ($actor, $store, $payload): array {
            $repair = CustomerRepair::query()->findOrFail($payload['repair_id']);
            $payment = app(ConfirmCustomerRepairHandover::class)(
                $actor,
                $store,
                $repair,
                $payload['input'],
                $payload['key'],
                (int) $payload['revision'],
            );

            return [
                'status' => 'ok',
                'payment_id' => $payment->id,
                'created' => $payment->wasRecentlyCreated,
            ];
        })(),
        'customer_repair_approve' => (function () use ($actor, $store, $payload): array {
            $repair = CustomerRepair::query()->findOrFail($payload['repair_id']);
            $approval = app(RecordRepairCardApproval::class)(
                $actor,
                $store,
                $repair,
                (int) $payload['revision'],
                $payload['payment_key'],
                (int) $payload['terminal_id'],
                $payload['reference'],
                $payload['amount'],
            );

            return ['status' => 'ok', 'approval_id' => $approval->id];
        })(),
        'cash_intake' => (function () use ($actor, $store, $payload): array {
            $intake = app(StartSaleCashIntake::class)($actor, $store, $payload['attempt_key'], $payload['revision'], $payload['request_key']);

            return ['status' => 'ok', 'intake_id' => $intake->id];
        })(),
        'submit_expense' => (function () use ($actor, $store, $payload): array {
            $submission = app(SubmitExpense::class)($actor, $store, $payload['session_id'] ?? null, $payload['input'], $payload['request_key']);

            return ['status' => 'ok', 'submission_id' => $submission->id, 'payout_id' => $submission->cash_payout_id, 'created' => $submission->wasRecentlyCreated];
        })(),
        'confirm_payout' => (function () use ($actor, $store, $payload): array {
            $expense = app(ConfirmCashPayout::class)($actor, $store, $payload['payout_id'], $payload['session_id']);

            return ['status' => 'ok', 'expense_id' => $expense->id];
        })(),
        'open_cashbox' => (function () use ($actor, $store, $payload): array {
            $session = app(OpenCashboxSession::class)($actor, $store, $payload['counted'], $payload['note'] ?? null);

            return ['status' => 'ok', 'session_id' => $session->id];
        })(),
        'close_cashbox' => (function () use ($actor, $store, $payload): array {
            $session = app(CloseCashboxSession::class)($actor, $store, $payload['session_id'], $payload['expected_shown'], $payload['counted'], $payload['note'] ?? null);

            return ['status' => 'ok', 'expected_closing' => $session->expected_closing];
        })(),
        'set_price' => (function () use ($actor, $payload): array {
            $definition = ProductDefinition::query()->findOrFail($payload['definition_id']);
            app(SaveProductDefinition::class)($actor, $definition, [
                'name' => $definition->name,
                'tracking_mode' => $definition->tracking_mode->value,
                'sku' => $definition->sku,
                'barcode' => $definition->barcode,
                'selling_price' => $payload['price'],
            ]);

            return ['status' => 'ok'];
        })(),
        'create_definition' => (function () use ($actor, $payload): array {
            $definition = app(SaveProductDefinition::class)($actor, null, [
                'name' => $payload['name'],
                'tracking_mode' => $payload['tracking_mode'] ?? 'quantity',
                'sku' => $payload['sku'] ?? null,
                'barcode' => $payload['barcode'] ?? null,
            ], $payload['request_key'] ?? null);

            return [
                'status' => 'ok',
                'definition_id' => $definition->id,
                'barcode' => $definition->barcode,
            ];
        })(),
        'generate_internal_barcode' => (function () use ($actor, $payload): array {
            $definition = app(GenerateInternalBarcode::class)(
                $actor,
                ProductDefinition::query()->findOrFail($payload['definition_id']),
            );

            return [
                'status' => 'ok',
                'definition_id' => $definition->id,
                'barcode' => $definition->barcode,
            ];
        })(),
    };
} catch (ValidationException $exception) {
    $result = ['status' => 'validation', 'errors' => array_keys($exception->errors())];
} catch (IdempotencyConflictException) {
    $result = ['status' => 'conflict'];
} catch (StaleUnitStateException $exception) {
    $result = ['status' => 'stale', 'current_status' => $exception->currentStatus->value];
} catch (QueryException $exception) {
    // Deadlocks are retried by the caller action where required; surface them for assertions.
    $result = ['status' => 'error', 'message' => $exception->getMessage()];
} catch (RuntimeException $exception) {
    $result = ['status' => 'error', 'message' => $exception->getMessage()];
}

echo json_encode($result, JSON_THROW_ON_ERROR);
