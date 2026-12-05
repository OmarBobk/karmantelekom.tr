<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Cashbox\OpenCashboxSession;
use App\Actions\Pos\StartTerminalPayment;
use App\Actions\Repairs\IntakeCustomerRepair;
use App\Actions\Repairs\SaveCustomerRepairCosts;
use App\Actions\Repairs\SaveCustomerRepairEstimate;
use App\Actions\Repairs\StartRepairCashIntake;
use App\Actions\Repairs\StartRepairTerminalPayment;
use App\Actions\Repairs\TransitionCustomerRepair;
use App\Enums\CustomerRepairStatus;
use App\Models\CardTerminal;
use App\Models\Customer;
use App\Models\CustomerRepair;
use App\Models\CustomerRepairPayment;
use App\Models\User;
use Database\Seeders\OperationalStoreSetupSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\InteractsWithPos;
use Tests\TestCase;

/**
 * Competing repair handover confirmations on the isolated MariaDB test database.
 */
class CustomerRepairPaymentConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use InteractsWithPos;

    private User $cashier;

    private CustomerRepair $repair;

    private int $intakeId;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Concurrency tests need the MySQL/MariaDB test database.');
        }

        $this->setUpCounter();
        $this->cashier = $this->createCashier(name: 'Repair cashier');
        $this->cashier->givePermissionTo(OperationalStoreSetupSeeder::MANAGE_CUSTOMER_REPAIRS_PERMISSION);
        app(OpenCashboxSession::class)($this->owner, $this->store, '1000', null);

        $customer = Customer::factory()->atCounter($this->store, '05321110001')->create(['name' => 'Ali']);
        $repair = app(IntakeCustomerRepair::class)($this->cashier, $this->store, [
            'customer_id' => $customer->id,
            'phone_model' => 'Samsung A14',
            'reported_fault' => 'Screen',
            'physical_condition' => 'Fair',
        ], (string) Str::uuid());
        $repair = app(SaveCustomerRepairEstimate::class)($this->cashier, $this->store, $repair, '900,00', $repair->revision);
        $repair = app(SaveCustomerRepairCosts::class)($this->cashier, $this->store, $repair, '350,00', '0', $repair->revision);
        $repair = app(TransitionCustomerRepair::class)($this->cashier, $this->store, $repair, CustomerRepairStatus::IN_PROGRESS, $repair->revision);
        $this->repair = app(TransitionCustomerRepair::class)($this->cashier, $this->store, $repair, CustomerRepairStatus::READY, $repair->revision);
        $this->intakeId = app(StartRepairCashIntake::class)(
            $this->cashier,
            $this->store,
            $this->repair,
            '900.00',
            (string) Str::uuid(),
        )->id;
    }

    protected function tearDown(): void
    {
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    #[Test]
    public function concurrent_and_retried_confirmations_return_the_original_payment(): void
    {
        $key = (string) Str::uuid();
        $request = [
            'operation' => 'customer_repair_handover',
            'actor_id' => $this->cashier->id,
            'store_id' => $this->store->id,
            'repair_id' => $this->repair->id,
            'key' => $key,
            'revision' => $this->repair->revision,
            'input' => [
                'method' => 'cash',
                'final_fee' => '900.00',
                'cash_intake_id' => $this->intakeId,
            ],
        ];

        $results = $this->raceWhileLocked(
            CustomerRepair::query()->whereKey($this->repair->id),
            [$request, $request],
        );

        $this->assertSame(
            ['ok', 'ok'],
            array_column($results, 'status'),
            json_encode($results, JSON_THROW_ON_ERROR),
        );
        $this->assertSame($results[0]['payment_id'], $results[1]['payment_id']);
        $this->assertEqualsCanonicalizing([true, false], array_column($results, 'created'));
        $this->assertSame(1, CustomerRepairPayment::query()->count());
        $this->assertSame(CustomerRepairStatus::HANDED_OVER, $this->repair->fresh()->status);
    }

    #[Test]
    public function a_sale_and_repair_cannot_claim_the_same_terminal_reference_concurrently(): void
    {
        $terminal = $this->createTerminal();
        $attempt = $this->review($this->cashier, $this->cableLine(quantity: 1));
        $customer = Customer::factory()->atCounter($this->store, '05321110002')->create(['name' => 'Zeynep']);
        $repair = app(IntakeCustomerRepair::class)($this->cashier, $this->store, [
            'customer_id' => $customer->id,
            'phone_model' => 'iPhone 12',
            'reported_fault' => 'Battery',
            'physical_condition' => 'Good',
        ], (string) Str::uuid());
        $repair = app(SaveCustomerRepairEstimate::class)($this->cashier, $this->store, $repair, '900,00', $repair->revision);
        $repair = app(TransitionCustomerRepair::class)($this->cashier, $this->store, $repair, CustomerRepairStatus::IN_PROGRESS, $repair->revision);
        $repair = app(TransitionCustomerRepair::class)($this->cashier, $this->store, $repair, CustomerRepairStatus::READY, $repair->revision);
        $saleStarted = app(StartTerminalPayment::class)(
            $this->cashier,
            $this->store,
            $attempt->key,
            $attempt->revision,
            (string) Str::uuid(),
            $terminal->id,
            '49.90',
        );
        $repairStarted = app(StartRepairTerminalPayment::class)(
            $this->cashier,
            $this->store,
            $repair,
            $repair->revision,
            (string) Str::uuid(),
            $terminal->id,
            '900.00',
        );
        $repair = $repairStarted['repair'];
        $reference = 'RACE-REF-1';

        $results = $this->raceWhileLocked(
            CardTerminal::query()->whereKey($terminal->id),
            [
                [
                    'operation' => 'approve',
                    'actor_id' => $this->cashier->id,
                    'store_id' => $this->store->id,
                    'attempt_key' => $attempt->key,
                    'revision' => $attempt->revision,
                    'payment_key' => $saleStarted->paymentKey(),
                    'terminal_id' => $terminal->id,
                    'reference' => $reference,
                    'amount' => '49.90',
                ],
                [
                    'operation' => 'customer_repair_approve',
                    'actor_id' => $this->cashier->id,
                    'store_id' => $this->store->id,
                    'repair_id' => $repair->id,
                    'revision' => $repair->revision,
                    'payment_key' => (string) $repair->terminal_payment_key,
                    'terminal_id' => $terminal->id,
                    'reference' => $reference,
                    'amount' => '900.00',
                ],
            ],
        );

        $this->assertContains($results[0]['status'], ['ok', 'validation']);
        $this->assertContains($results[1]['status'], ['ok', 'validation']);
        $this->assertSame(1, count(array_filter($results, fn (array $result): bool => $result['status'] === 'ok')));
        $this->assertSame(1, count(array_filter($results, fn (array $result): bool => $result['status'] === 'validation' && ($result['errors'] ?? []) === ['card_reference'])));
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $lockedRows
     * @param  list<array<string, mixed>>  $requests
     * @return list<array<string, mixed>>
     */
    private function raceWhileLocked(Builder $lockedRows, array $requests): array
    {
        $processes = [];

        DB::beginTransaction();

        try {
            $lockedRows->lockForUpdate()->get();

            foreach ($requests as $request) {
                $processes[] = $this->startWorker($request);
            }

            $this->waitForBlockedWorkers(count($requests));
        } finally {
            DB::commit();
        }

        return array_map(fn (array $process): array => $this->finishWorker($process), $processes);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startWorker(array $payload): array
    {
        $environment = [
            ...getenv(),
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'dev_store_testing',
        ];

        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/pos-worker.php'), json_encode($payload, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            $environment,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the repair payment worker process.');
        }

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * @param  array{process: resource, pipes: array<int, resource>}  $worker
     * @return array<string, mixed>
     */
    private function finishWorker(array $worker): array
    {
        $output = stream_get_contents($worker['pipes'][1]);
        $errors = stream_get_contents($worker['pipes'][2]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        $exitCode = proc_close($worker['process']);

        $this->assertSame(0, $exitCode, "Worker failed: {$errors}{$output}");

        return json_decode((string) $output, true, flags: JSON_THROW_ON_ERROR);
    }

    private function waitForBlockedWorkers(int $expected): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline) {
            if ((int) DB::scalar('select count(*) from information_schema.innodb_lock_waits') >= $expected) {
                return;
            }

            usleep(100_000);
        }

        throw new RuntimeException("Workers did not block on the held locks within 30 seconds (expected {$expected}).");
    }
}
