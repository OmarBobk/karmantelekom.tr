<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerRepair;
use App\Models\CustomerRepairNumberSequence;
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
 * Competing first intakes from independent PHP processes on the isolated MariaDB test database.
 */
class CustomerRepairConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use InteractsWithPos;

    private User $cashier;

    private Customer $firstCustomer;

    private Customer $secondCustomer;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Concurrency tests need the MySQL/MariaDB test database.');
        }

        $this->setUpCounter();
        $this->cashier = $this->createCashier(name: 'Repair cashier');
        $this->cashier->givePermissionTo(OperationalStoreSetupSeeder::MANAGE_CUSTOMER_REPAIRS_PERMISSION);
        $this->firstCustomer = Customer::factory()->atCounter($this->store, '05321110001')->create(['name' => 'First']);
        $this->secondCustomer = Customer::factory()->atCounter($this->store, '05321110002')->create(['name' => 'Second']);

        // First-use init: claim the sequence row at 0 the same way IntakeCustomerRepair does, so
        // concurrent intakes can wait on its lock without racing create().
        CustomerRepairNumberSequence::query()->whereKey($this->store->id)->delete();
        CustomerRepairNumberSequence::query()->insertOrIgnore([
            'store_id' => $this->store->id,
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    #[Test]
    public function two_concurrent_first_intakes_receive_distinct_references(): void
    {
        $results = $this->raceWhileLocked(CustomerRepairNumberSequence::query()->whereKey($this->store->id), [
            $this->intakeRequest($this->firstCustomer, (string) Str::uuid(), 'Phone A'),
            $this->intakeRequest($this->secondCustomer, (string) Str::uuid(), 'Phone B'),
        ]);

        $this->assertSame(
            ['ok', 'ok'],
            array_column($results, 'status'),
            json_encode($results, JSON_THROW_ON_ERROR),
        );
        $references = array_column($results, 'reference');
        sort($references);
        $this->assertSame(['KT01-CR-000001', 'KT01-CR-000002'], $references);
        $this->assertCount(2, array_unique(array_column($results, 'repair_id')));
        $this->assertSame(2, CustomerRepair::query()->count());
        $this->assertSame(2, (int) CustomerRepairNumberSequence::query()->value('last_number'));
    }

    #[Test]
    public function concurrent_retries_of_one_request_key_return_the_same_reference(): void
    {
        $key = (string) Str::uuid();
        $request = $this->intakeRequest($this->firstCustomer, $key, 'Shared phone');

        $results = $this->raceWhileLocked(
            CustomerRepairNumberSequence::query()->whereKey($this->store->id),
            [$request, $request],
        );

        $this->assertSame(
            ['ok', 'ok'],
            array_column($results, 'status'),
            json_encode($results, JSON_THROW_ON_ERROR),
        );
        $this->assertSame($results[0]['repair_id'], $results[1]['repair_id']);
        $this->assertSame($results[0]['reference'], $results[1]['reference']);
        $this->assertSame('KT01-CR-000001', $results[0]['reference']);
        $this->assertEqualsCanonicalizing([true, false], array_column($results, 'created'));
        $this->assertSame(1, CustomerRepair::query()->count());
        $this->assertSame(1, (int) CustomerRepairNumberSequence::query()->value('last_number'));
    }

    /**
     * @return array<string, mixed>
     */
    private function intakeRequest(Customer $customer, string $key, string $model): array
    {
        return [
            'operation' => 'customer_repair_intake',
            'actor_id' => $this->cashier->id,
            'store_id' => $this->store->id,
            'key' => $key,
            'input' => [
                'customer_id' => $customer->id,
                'phone_model' => $model,
                'reported_fault' => 'Screen issue',
                'physical_condition' => 'Fair',
            ],
        ];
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
            throw new RuntimeException('Could not start the customer-repair worker process.');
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
