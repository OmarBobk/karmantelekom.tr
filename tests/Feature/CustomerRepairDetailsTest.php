<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Cashbox\OpenCashboxSession;
use App\Actions\Customers\SaveCounterCustomer;
use App\Actions\Repairs\IntakeCustomerRepair;
use App\Actions\Repairs\SaveCustomerRepairEstimate;
use App\Actions\Repairs\TransitionCustomerRepair;
use App\Enums\CustomerRepairStatus;
use App\Livewire\Pos\RepairDetail;
use App\Models\CustomerRepair;
use App\Models\User;
use Database\Seeders\OperationalStoreSetupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\InteractsWithPos;
use Tests\TestCase;

class CustomerRepairDetailsTest extends TestCase
{
    use InteractsWithPos;
    use RefreshDatabase;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCounter();
        $this->useEnglishLocale();
        $this->cashier = $this->createCashier(name: 'Repair cashier');
        $this->cashier->givePermissionTo(OperationalStoreSetupSeeder::MANAGE_CUSTOMER_REPAIRS_PERMISSION);
    }

    #[Test]
    public function the_owner_can_correct_a_closed_repair_and_an_employee_cannot(): void
    {
        $repair = $this->readyRepair($this->cashier, estimate: '900,00');
        app(OpenCashboxSession::class)($this->owner, $this->store, '1000', null);

        Livewire::actingAs($this->cashier)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->call('startCashIntake')
            ->call('confirmHandover')
            ->assertHasNoErrors();

        $closed = $repair->fresh()->load('payment');
        $this->assertSame(CustomerRepairStatus::HANDED_OVER, $closed->status);
        $this->assertSame(90000, $closed->payment->amountMinor());

        Livewire::actingAs($this->cashier)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $closed])
            ->assertDontSee(__('pos.repairs.edit_details'))
            ->call('editRepairDetails')
            ->assertHasErrors(['status'])
            ->set('phoneModel', 'Samsung A15')
            ->set('reportedFault', 'No charge')
            ->set('physicalCondition', 'Scratched glass')
            ->call('saveRepairDetails')
            ->assertHasErrors(['status']);

        $this->assertSame(['Samsung A14', '900.00'], [$closed->fresh()->phone_model, $closed->fresh()->estimated_amount]);

        Livewire::actingAs($this->owner)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $closed])
            ->assertSee(__('pos.repairs.edit_details'))
            ->call('editRepairDetails')
            ->assertSet('phoneModel', 'Samsung A14')
            ->assertSet('reportedFault', 'No power')
            ->assertSet('physicalCondition', 'Fair')
            ->set('phoneModel', 'Samsung A15')
            ->set('imei', '012345678901234')
            ->set('reportedFault', 'No charge')
            ->set('physicalCondition', 'Scratched glass')
            ->set('accessoriesReceived', 'Charger')
            ->set('detailsEstimate', '1.100,00')
            ->call('saveRepairDetails')
            ->assertHasNoErrors()
            ->assertSet('editingDetails', false)
            ->assertSee('Samsung A15')
            ->assertSee('012345678901234')
            ->assertSee('No charge');

        $saved = $closed->fresh()->load('payment');
        $this->assertSame([
            'Samsung A15',
            '012345678901234',
            'No charge',
            'Scratched glass',
            'Charger',
            '1100.00',
            CustomerRepairStatus::HANDED_OVER,
            $closed->revision + 1,
        ], [
            $saved->phone_model,
            $saved->imei,
            $saved->reported_fault,
            $saved->physical_condition,
            $saved->accessories_received,
            $saved->estimated_amount,
            $saved->status,
            $saved->revision,
        ]);
        $this->assertSame(90000, $saved->payment->amountMinor());
        $this->assertSame($closed->customer_id, $saved->customer_id);
        $this->assertSame($closed->parts_cost, $saved->parts_cost);
        $this->assertSame($closed->technician_cost, $saved->technician_cost);
        $this->assertNull($saved->contact_name);

        $activity = Activity::query()
            ->where('log_name', 'customer_repairs')
            ->where('event', 'repair_details_updated')
            ->where('subject_id', $saved->id)
            ->sole();

        $this->assertSame($this->owner->id, $activity->causer_id);
        $this->assertNotNull($activity->created_at);
        $this->assertSame([
            'from' => 'Samsung A14',
            'to' => 'Samsung A15',
        ], $activity->properties['changes']['phone_model']);
        $this->assertSame([
            'from' => '900.00',
            'to' => '1100.00',
        ], $activity->properties['changes']['estimated_amount']);

        $this->actingAs($this->cashier)
            ->get(route('pos.repairs.ticket', [$this->store, $saved]))
            ->assertOk()
            ->assertSee('Samsung A15', false)
            ->assertSee('012345678901234', false);
    }

    #[Test]
    public function changing_the_estimate_refreshes_an_auto_filled_fee_and_keeps_manual_or_bound_amounts(): void
    {
        $repair = $this->readyRepair($this->cashier, estimate: '900,00');

        $page = Livewire::actingAs($this->cashier)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->assertSet('finalFee', '900')
            ->set('estimatedAmount', '1.100,00')
            ->call('saveEstimate')
            ->assertHasNoErrors()
            ->assertSet('finalFee', '1.100');

        $page->set('finalFee', '850')
            ->set('estimatedAmount', '1.200,00')
            ->call('saveEstimate')
            ->assertHasNoErrors()
            ->assertSet('finalFee', '850');

        app(OpenCashboxSession::class)($this->owner, $this->store, '1000', null);

        $page->call('startCashIntake')
            ->assertHasNoErrors()
            ->assertSet('finalFee', '850')
            ->set('estimatedAmount', '1.300,00')
            ->call('saveEstimate')
            ->assertHasNoErrors()
            ->assertSet('finalFee', '850');

        $this->assertSame('1300.00', $repair->fresh()->estimated_amount);
    }

    private function readyRepair(User $actor, ?string $estimate = null): CustomerRepair
    {
        $customer = app(SaveCounterCustomer::class)($actor, $this->store, 'Ali Demir', '05321112233');
        $repair = app(IntakeCustomerRepair::class)($actor, $this->store, [
            'customer_id' => $customer->id,
            'phone_model' => 'Samsung A14',
            'reported_fault' => 'No power',
            'physical_condition' => 'Fair',
        ], (string) Str::uuid());

        if ($estimate !== null) {
            $repair = app(SaveCustomerRepairEstimate::class)($actor, $this->store, $repair, $estimate, $repair->revision);
        }

        $repair = app(TransitionCustomerRepair::class)($actor, $this->store, $repair, CustomerRepairStatus::IN_PROGRESS, $repair->revision);

        return app(TransitionCustomerRepair::class)($actor, $this->store, $repair, CustomerRepairStatus::READY, $repair->revision);
    }
}
