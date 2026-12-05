<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Customers\SaveCounterCustomer;
use App\Actions\Repairs\IntakeCustomerRepair;
use App\Actions\Repairs\SaveCustomerRepairEstimate;
use App\Actions\Repairs\TransitionCustomerRepair;
use App\Enums\CustomerRepairStatus;
use App\Livewire\Pos\RepairDetail;
use App\Livewire\Pos\RepairIntake;
use App\Livewire\Pos\RepairList;
use App\Models\CashMovement;
use App\Models\Customer;
use App\Models\CustomerRepair;
use App\Models\InventoryMovement;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\OperationalStoreSetupSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithPos;
use Tests\TestCase;

class CustomerRepairTest extends TestCase
{
    use InteractsWithPos;
    use RefreshDatabase;

    private User $cashier;

    private Store $otherStore;

    private User $otherCashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCounter();
        $this->useEnglishLocale();
        $this->cashier = $this->createCashier(name: 'Repair cashier');
        $this->cashier->givePermissionTo(OperationalStoreSetupSeeder::MANAGE_CUSTOMER_REPAIRS_PERMISSION);
        $this->otherStore = Store::factory()->create(['code' => 'KT02', 'name' => 'Karman Aksaray']);
        $this->otherCashier = $this->createCashier($this->otherStore, name: 'KT02 cashier');
        $this->otherCashier->givePermissionTo(OperationalStoreSetupSeeder::MANAGE_CUSTOMER_REPAIRS_PERMISSION);
    }

    #[Test]
    public function an_authorized_employee_can_complete_the_kt01_custody_walkthrough(): void
    {
        $customer = $this->customer($this->cashier, 'Ali Demir', '0532 111 22 33');
        $beforeMovements = InventoryMovement::query()->count();
        $beforeSales = Sale::query()->count();
        $beforeCash = CashMovement::query()->count();

        $key = (string) Str::uuid();
        $repair = $this->intake($this->cashier, [
            'customer_id' => $customer->id,
            'phone_model' => 'Samsung A14',
            'imei' => '',
            'reported_fault' => 'No power',
            'physical_condition' => 'Scratched back',
            'accessories_received' => '',
        ], $key);

        $this->assertSame('KT01-CR-000001', $repair->reference);
        $this->assertNull($repair->imei);
        $this->assertSame(CustomerRepairStatus::RECEIVED, $repair->status);

        $this->assertSame($repair->id, $this->intake($this->cashier, [
            'customer_id' => $customer->id,
            'phone_model' => 'Samsung A14',
            'imei' => '',
            'reported_fault' => 'No power',
            'physical_condition' => 'Scratched back',
            'accessories_received' => '',
        ], $key)->id);
        $this->assertSame(1, CustomerRepair::query()->count());

        $this->actingAs($this->cashier)
            ->get(route('pos.repairs.ticket', [$this->store, $repair]))
            ->assertOk()
            ->assertSee('KT01-CR-000001', false)
            ->assertSee('Samsung A14', false)
            ->assertSee('No power', false);

        $repair = app(SaveCustomerRepairEstimate::class)($this->cashier, $this->store, $repair, '1.250,00', 0);
        $this->assertSame(['1250.00', 1], [$repair->estimated_amount, $repair->revision]);

        $repair = app(TransitionCustomerRepair::class)($this->cashier, $this->store, $repair, CustomerRepairStatus::IN_PROGRESS, 1);
        $repair = app(TransitionCustomerRepair::class)($this->cashier, $this->store, $repair, CustomerRepairStatus::READY, 2);

        $this->assertSame(CustomerRepairStatus::READY, $repair->status);
        $this->assertSame($this->cashier->id, $repair->ready_by);
        $this->assertNotNull($repair->ready_at);
        $this->assertSame([$beforeMovements, $beforeSales, $beforeCash], [
            InventoryMovement::query()->count(),
            Sale::query()->count(),
            CashMovement::query()->count(),
        ]);
        $this->assertThrows(
            fn () => app(TransitionCustomerRepair::class)(
                $this->cashier,
                $this->store,
                $repair,
                CustomerRepairStatus::HANDED_OVER,
                $repair->revision,
            ),
            ValidationException::class,
        );
    }

    #[Test]
    public function return_unrepaired_closes_an_open_job_from_received(): void
    {
        $repair = $this->intake($this->cashier, $this->payload($this->customer($this->cashier)));

        $closed = app(TransitionCustomerRepair::class)(
            $this->cashier,
            $this->store,
            $repair,
            CustomerRepairStatus::RETURNED_UNREPAIRED,
            0,
        );

        $this->assertSame(CustomerRepairStatus::RETURNED_UNREPAIRED, $closed->status);
        $this->assertSame($this->cashier->id, $closed->closed_by);
        $this->assertNull($closed->started_by);
    }

    #[Test]
    public function intake_preserves_leading_zeros_on_imei_and_rejects_stale_status_changes(): void
    {
        $repair = $this->intake($this->cashier, [
            ...$this->payload($this->customer($this->cashier)),
            'imei' => '012345678901234',
        ]);

        $this->assertSame('012345678901234', $repair->imei);

        app(TransitionCustomerRepair::class)($this->cashier, $this->store, $repair, CustomerRepairStatus::IN_PROGRESS, 0);

        try {
            app(TransitionCustomerRepair::class)($this->cashier, $this->store, $repair, CustomerRepairStatus::IN_PROGRESS, 0);
            $this->fail('Expected a stale revision rejection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('revision', $exception->errors());
        }

        $this->assertSame(CustomerRepairStatus::IN_PROGRESS, $repair->fresh()->status);
    }

    #[Test]
    public function branch_and_customer_scope_are_enforced_including_print(): void
    {
        $ours = $this->customer($this->cashier, 'Fatih Customer', '0532 100 00 01');
        $theirs = $this->customer($this->otherCashier, 'Aksaray Customer', '0532 100 00 02', $this->otherStore);
        $repair = $this->intake($this->cashier, $this->payload($ours));

        try {
            $this->intake($this->cashier, $this->payload($theirs));
            $this->fail('Expected a foreign customer to be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('customer_id', $exception->errors());
        }

        try {
            app(IntakeCustomerRepair::class)($this->otherCashier, $this->store, $this->payload($ours), (string) Str::uuid());
            $this->fail('Expected cross-branch intake refusal.');
        } catch (AuthorizationException) {
            // expected
        }

        $this->actingAs($this->otherCashier)
            ->get(route('pos.repairs.show', [$this->store, $repair]))
            ->assertForbidden();

        $this->actingAs($this->otherCashier)
            ->get(route('pos.repairs.ticket', [$this->store, $repair]))
            ->assertForbidden();

        $this->withoutExceptionHandling();
        $this->assertThrows(
            fn () => $this->actingAs($this->cashier)->get(route('pos.repairs.show', [$this->otherStore, $repair])),
            ModelNotFoundException::class,
        );
    }

    #[Test]
    public function livewire_list_intake_and_detail_follow_the_open_flow(): void
    {
        Livewire::actingAs($this->cashier)
            ->test(RepairList::class, ['store' => $this->store])
            ->assertSee(__('pos.repairs.empty'))
            ->assertDontSee(__('pos.nav.customers'));

        Livewire::actingAs($this->cashier)
            ->test(RepairIntake::class, ['store' => $this->store])
            ->set('customerSearch', '05329998877')
            ->call('searchCustomers')
            ->set('newCustomerName', 'Zeynep')
            ->set('newCustomerPhone', '0532 999 88 77')
            ->call('createCustomer')
            ->set('phoneModel', 'iPhone 11')
            ->set('reportedFault', 'Broken screen')
            ->set('physicalCondition', 'Cracked glass')
            ->call('save')
            ->assertSet('createdRepairId', fn (?int $id): bool => $id !== null)
            ->assertSee('KT01-CR-000001');

        $repair = CustomerRepair::query()->sole();

        Livewire::actingAs($this->cashier)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->set('estimatedAmount', '750,00')
            ->call('saveEstimate')
            ->call('advance')
            ->assertSee(__('pos.repairs.statuses.in_progress'))
            ->call('advance')
            ->assertSee(__('pos.repairs.statuses.ready'))
            ->assertSee(__('pos.repairs.collect_title'))
            ->call('advance')
            ->assertHasErrors(['status']);

        $this->assertSame(CustomerRepairStatus::READY, $repair->fresh()->status);
        $this->assertSame('750.00', $repair->fresh()->estimated_amount);

        Livewire::actingAs($this->cashier)
            ->test(RepairList::class, ['store' => $this->store])
            ->assertSee('KT01-CR-000001')
            ->assertSee('iPhone 11');
    }

    #[Test]
    public function employees_need_the_repair_permission_and_owners_receive_it_from_setup(): void
    {
        $plain = $this->createCashier(name: 'No repairs');

        $this->actingAs($plain)->get(route('pos.repairs', $this->store))->assertForbidden();
        $this->assertFalse($plain->can('manageCustomerRepairs', $this->store));
        $this->assertTrue($this->owner->can('manageCustomerRepairs', $this->store));
        $this->assertTrue($this->cashier->can('manageCustomerRepairs', $this->store));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function intake(User $actor, array $input, ?string $key = null, ?Store $store = null): CustomerRepair
    {
        return app(IntakeCustomerRepair::class)($actor, $store ?? $this->store, $input, $key ?? (string) Str::uuid());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Customer $customer): array
    {
        return [
            'customer_id' => $customer->id,
            'phone_model' => 'Xiaomi Redmi',
            'imei' => null,
            'reported_fault' => 'Speaker noise',
            'physical_condition' => 'Good',
            'accessories_received' => 'Charger',
        ];
    }

    private function customer(User $actor, string $name = 'Customer', string $phone = '05321234567', ?Store $store = null): Customer
    {
        return app(SaveCounterCustomer::class)($actor, $store ?? $this->store, $name, $phone);
    }
}
