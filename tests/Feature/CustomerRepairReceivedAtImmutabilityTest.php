<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Repairs\IntakeCustomerRepair;
use App\Actions\Repairs\SaveCustomerRepairEstimate;
use App\Actions\Repairs\TransitionCustomerRepair;
use App\Enums\CustomerRepairStatus;
use App\Models\Customer;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Database\Seeders\OperationalStoreSetupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithPos;
use Tests\TestCase;

class CustomerRepairReceivedAtImmutabilityTest extends TestCase
{
    use InteractsWithPos;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCounter();
        $this->useEnglishLocale();
    }

    #[Test]
    public function received_at_has_no_on_update_and_survives_status_estimate_and_direct_updates(): void
    {
        $meta = DB::selectOne('SELECT @@explicit_defaults_for_timestamp AS edt, @@version AS v');
        $this->assertNotNull($meta);
        $create = DB::selectOne('SHOW CREATE TABLE customer_repairs')->{'Create Table'};
        $this->assertMatchesRegularExpression('/`received_at` timestamp NOT NULL DEFAULT (?:current_timestamp\(\)|CURRENT_TIMESTAMP)/i', $create);
        $this->assertDoesNotMatchRegularExpression('/`received_at`[^,\n]*ON UPDATE/i', $create);

        $cashier = $this->createCashier(name: 'Immutability cashier');
        $cashier->givePermissionTo(OperationalStoreSetupSeeder::MANAGE_CUSTOMER_REPAIRS_PERMISSION);
        $customer = Customer::factory()->atCounter($this->store, '05321112233')->create(['name' => 'Ali']);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:15:00', 'Europe/Istanbul'));
        $repair = app(IntakeCustomerRepair::class)($cashier, $this->store, [
            'customer_id' => $customer->id,
            'phone_model' => 'Samsung A14',
            'reported_fault' => 'No power',
            'physical_condition' => 'Scratched',
        ], (string) Str::uuid());
        $receivedAt = $repair->received_at->copy();
        $displayTime = Sale::displayTime($receivedAt);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 18:40:00', 'Europe/Istanbul'));
        $repair = app(SaveCustomerRepairEstimate::class)($cashier, $this->store, $repair, '750,00', 0);
        $repair = app(TransitionCustomerRepair::class)($cashier, $this->store, $repair, CustomerRepairStatus::IN_PROGRESS, 1);
        $repair = app(TransitionCustomerRepair::class)($cashier, $this->store, $repair, CustomerRepairStatus::READY, 2);

        $fresh = $repair->fresh();
        $this->assertTrue($receivedAt->equalTo($fresh->received_at));
        $this->assertTrue($fresh->ready_at->equalTo(now()));
        $this->assertFalse($fresh->received_at->equalTo($fresh->ready_at));
        $this->assertSame($displayTime, Sale::displayTime($fresh->received_at));

        DB::table('customer_repairs')->where('id', $fresh->id)->update([
            'estimated_amount' => '800.00',
        ]);
        $this->assertTrue($receivedAt->equalTo($repair->fresh()->received_at));

        $this->actingAs($cashier)
            ->get(route('pos.repairs.ticket', [$this->store, $fresh]))
            ->assertOk()
            ->assertSee($displayTime, false)
            ->assertSee($fresh->reference, false);
    }
}
