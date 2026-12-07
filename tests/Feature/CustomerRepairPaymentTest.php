<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Cashbox\OpenCashboxSession;
use App\Actions\Customers\SaveCounterCustomer;
use App\Actions\Repairs\CompleteCustomerRepairCosts;
use App\Actions\Repairs\ConfirmCustomerRepairHandover;
use App\Actions\Repairs\IntakeCustomerRepair;
use App\Actions\Repairs\RecordRepairCardApproval;
use App\Actions\Repairs\ResolveRepairTerminalPayment;
use App\Actions\Repairs\SaveCustomerRepairCosts;
use App\Actions\Repairs\SaveCustomerRepairEstimate;
use App\Actions\Repairs\StartRepairCashIntake;
use App\Actions\Repairs\StartRepairTerminalPayment;
use App\Actions\Repairs\TransitionCustomerRepair;
use App\Enums\CashMovementType;
use App\Enums\CustomerRepairPaymentMethod;
use App\Enums\CustomerRepairStatus;
use App\Livewire\Pos\RepairDetail;
use App\Livewire\Pos\RepairList;
use App\Livewire\Pos\SalesHistory;
use App\Models\CashMovement;
use App\Models\CustomerRepair;
use App\Models\CustomerRepairPayment;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\OperationalStoreSetupSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithPos;
use Tests\TestCase;

class CustomerRepairPaymentTest extends TestCase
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
    public function an_authorized_employee_can_collect_cash_hand_over_and_see_direct_profit(): void
    {
        $repair = $this->readyRepair($this->cashier, estimate: '900,00');

        $repair = app(SaveCustomerRepairCosts::class)($this->cashier, $this->store, $repair, '350,00', '0', $repair->revision);
        $this->assertSame(['350.00', '0.00'], [$repair->parts_cost, $repair->technician_cost]);

        $this->assertThrows(
            fn () => app(ConfirmCustomerRepairHandover::class)($this->cashier, $this->store, $repair, [
                'method' => 'cash',
                'final_fee' => '900.00',
            ], (string) Str::uuid(), $repair->revision),
            ValidationException::class,
        );

        app(OpenCashboxSession::class)($this->owner, $this->store, '1000', null);

        $intake = app(StartRepairCashIntake::class)(
            $this->cashier,
            $this->store,
            $repair,
            '900.00',
            (string) Str::uuid(),
        );
        $key = (string) Str::uuid();
        $payment = app(ConfirmCustomerRepairHandover::class)($this->cashier, $this->store, $repair, [
            'method' => 'cash',
            'final_fee' => '900.00',
            'cash_intake_id' => $intake->id,
        ], $key, $repair->revision);

        $this->assertSame($payment->id, app(ConfirmCustomerRepairHandover::class)($this->cashier, $this->store, $repair->fresh(), [
            'method' => 'cash',
            'final_fee' => '900.00',
            'cash_intake_id' => $intake->id,
        ], $key, $repair->revision)->id);

        $repair = $repair->fresh()->load('payment');
        $this->assertSame(CustomerRepairStatus::HANDED_OVER, $repair->status);
        $this->assertSame(CustomerRepairPaymentMethod::CASH, $payment->method);
        $this->assertSame(55000, $repair->directProfitMinor());
        $this->assertSame(1, CustomerRepairPayment::query()->count());
        $movement = CashMovement::query()->sole();
        $this->assertSame([CashMovementType::REPAIR_CASH, '900.00', $payment->id], [
            $movement->type,
            $movement->amount,
            $movement->customer_repair_payment_id,
        ]);

        Livewire::actingAs($this->cashier)
            ->withQueryParams(['q' => 'KT01-CR-000001'])
            ->test(SalesHistory::class, ['store' => $this->store])
            ->assertSee('KT01-CR-000001', false)
            ->assertSee(__('pos.repairs.service_entry'), false)
            ->assertSee('900,00', false);

        Livewire::actingAs($this->cashier)
            ->test(RepairList::class, ['store' => $this->store])
            ->set('tab', 'closed')
            ->assertSee('KT01-CR-000001')
            ->assertSee(__('pos.repairs.statuses.handed_over'))
            ->assertSee('900,00')
            ->assertSee(CustomerRepairPaymentMethod::CASH->label())
            ->assertSee(__('pos.repairs.closed_on'));
    }

    #[Test]
    public function card_approval_and_handover_record_card_revenue_without_cash_movement(): void
    {
        $terminal = $this->createTerminal();
        $repair = $this->readyRepair($this->cashier, estimate: '900,00');
        $repair = app(SaveCustomerRepairCosts::class)($this->cashier, $this->store, $repair, '350,00', '0', $repair->revision);

        $started = app(StartRepairTerminalPayment::class)(
            $this->cashier,
            $this->store,
            $repair,
            $repair->revision,
            (string) Str::uuid(),
            $terminal->id,
            '900.00',
        );
        $repair = $started['repair'];
        app(RecordRepairCardApproval::class)(
            $this->cashier,
            $this->store,
            $repair,
            $repair->revision,
            (string) $repair->terminal_payment_key,
            $terminal->id,
            'APPR-900',
            '900.00',
        );

        $payment = app(ConfirmCustomerRepairHandover::class)($this->cashier, $this->store, $repair->fresh(), [
            'method' => 'card',
            'final_fee' => '900.00',
        ], (string) Str::uuid(), $repair->fresh()->revision);

        $this->assertSame(CustomerRepairPaymentMethod::CARD, $payment->method);
        $this->assertSame('APPR-900', $payment->terminal_reference);
        $this->assertSame(0, CashMovement::query()->count());
        $this->assertSame(CustomerRepairStatus::HANDED_OVER, $repair->fresh()->status);
    }

    #[Test]
    public function missing_cost_leaves_profit_unknown_and_transition_cannot_bypass_payment(): void
    {
        $repair = $this->readyRepair($this->cashier);
        $this->assertNull($repair->directProfitMinor(90000));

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

        Livewire::actingAs($this->cashier)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->assertSee(__('pos.repairs.collect_title'), false)
            ->assertSee(__('pos.repairs.profit_unknown'), false);
    }

    #[Test]
    public function cross_branch_payment_actions_are_denied(): void
    {
        $repair = $this->readyRepair($this->cashier);

        $this->assertThrows(
            fn () => app(SaveCustomerRepairCosts::class)($this->otherCashier, $this->otherStore, $repair, '10,00', '0', $repair->revision),
            AuthorizationException::class,
        );
        $this->assertThrows(
            fn () => app(ConfirmCustomerRepairHandover::class)($this->otherCashier, $this->store, $repair, [
                'method' => 'cash',
                'final_fee' => '100.00',
            ], (string) Str::uuid(), $repair->revision),
            AuthorizationException::class,
        );
    }

    #[Test]
    public function an_authorized_employee_can_complete_a_missing_parts_cost_after_handover(): void
    {
        app(OpenCashboxSession::class)($this->owner, $this->store, '1000', null);
        $repair = $this->readyRepair($this->cashier, estimate: '300,00');
        $repair = app(SaveCustomerRepairCosts::class)($this->cashier, $this->store, $repair, '', '150,00', $repair->revision);
        $this->assertSame([null, '150.00'], [$repair->parts_cost, $repair->technician_cost]);

        $intake = app(StartRepairCashIntake::class)(
            $this->cashier,
            $this->store,
            $repair,
            '300.00',
            (string) Str::uuid(),
        );
        $payment = app(ConfirmCustomerRepairHandover::class)($this->cashier, $this->store, $repair, [
            'method' => 'cash',
            'final_fee' => '300.00',
            'cash_intake_id' => $intake->id,
        ], (string) Str::uuid(), $repair->revision);

        $repair = $repair->fresh()->load('payment');
        $this->assertSame(CustomerRepairStatus::HANDED_OVER, $repair->status);
        $this->assertNull($repair->directProfitMinor());
        $this->assertTrue($repair->canCompleteDirectCosts());

        $repair = app(CompleteCustomerRepairCosts::class)(
            $this->cashier,
            $this->store,
            $repair,
            '0',
            '',
            $repair->revision,
        );

        $this->assertSame(['0.00', '150.00'], [$repair->parts_cost, $repair->technician_cost]);
        $this->assertSame(15000, $repair->directProfitMinor());
        $this->assertFalse($repair->canCompleteDirectCosts());
        $this->assertSame([
            $payment->id,
            '300.00',
            CustomerRepairPaymentMethod::CASH,
        ], [
            $repair->payment->id,
            $repair->payment->amount,
            $repair->payment->method,
        ]);
        $this->assertSame(1, CustomerRepairPayment::query()->count());
    }

    #[Test]
    public function an_old_recovery_form_cannot_clear_a_replacement_terminal_attempt(): void
    {
        $terminal = $this->createTerminal();
        $repair = $this->readyRepair($this->cashier, estimate: '900,00');

        $ownerPage = Livewire::actingAs($this->owner)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->set('method', 'card')
            ->set('finalFee', '900,00')
            ->set('cardTerminalId', (string) $terminal->id)
            ->call('startCard')
            ->assertSee(__('pos.payment.terminal_pending_title'))
            ->assertSeeHtml('data-terminal-payment="charge"');

        $startA = $repair->fresh()->terminal_payment_key;
        $ownerPage->assertSet('resolvePaymentKey', $startA)
            ->assertSet('displayedPaymentKey', $startA)
            ->assertSet('chargeInstructedFor', $startA);

        app(ResolveRepairTerminalPayment::class)(
            $this->owner,
            $this->store,
            $repair->fresh(),
            $startA,
            'no_charge',
            null,
            'Terminal declined',
        );

        $replacement = app(StartRepairTerminalPayment::class)(
            $this->cashier,
            $this->store,
            $repair->fresh(),
            $repair->fresh()->revision,
            (string) Str::uuid(),
            $terminal->id,
            '900.00',
        );
        $startB = $replacement['repair']->terminal_payment_key;
        $this->assertNotSame($startA, $startB);

        $ownerPage->assertSet('resolvePaymentKey', $startA)
            ->set('cardReference', 'OLD-REF')
            ->set('terminalOutcome', 'no_charge')
            ->set('voidReference', 'OLD-VOID')
            ->set('voidNote', 'Trying to clear the old attempt')
            ->call('resolveTerminalPayment')
            ->assertHasErrors('method')
            ->assertSet('resolvePaymentKey', $startB)
            ->assertSet('displayedPaymentKey', $startB)
            ->assertSet('chargeInstructedFor', null)
            ->assertSet('cardReference', '')
            ->assertSet('terminalOutcome', '')
            ->assertSet('voidReference', '')
            ->assertSet('voidNote', '')
            ->assertSee(__('pos.payment.terminal_verify_title'))
            ->assertSee(__('pos.payment.do_not_charge_again'))
            ->assertSeeHtml('data-terminal-payment="verify"')
            ->assertDontSee(__('pos.payment.terminal_pending_title'))
            ->call('resolveTerminalPayment')
            ->assertHasErrors(['terminal_outcome', 'void_note']);

        $this->assertSame($startB, $repair->fresh()->terminal_payment_key);
        $this->assertTrue($repair->fresh()->hasStartedTerminalPayment());
    }

    #[Test]
    public function an_employee_can_correct_contact_details_on_a_ready_repair_and_continue_handover(): void
    {
        $repair = $this->readyRepair($this->cashier);
        $sibling = $this->readyRepair($this->cashier);
        $this->assertSame($repair->customer_id, $sibling->customer_id);
        app(OpenCashboxSession::class)($this->owner, $this->store, '1000', null);

        $page = Livewire::actingAs($this->cashier)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->assertSee('Ali Demir')
            ->assertSee('2233')
            ->set('finalFee', '850,00')
            ->set('partsCost', '20,00')
            ->call('editContact')
            ->set('contactName', 'Ali Yilmaz')
            ->set('contactPhone', '0555 000 99 88')
            ->call('saveContact')
            ->assertHasNoErrors()
            ->assertSet('editingContact', false)
            ->assertSet('finalFee', '850,00')
            ->assertSet('partsCost', '20,00')
            ->assertSet('revision', $repair->revision + 1)
            ->assertSee('Ali Yilmaz')
            ->assertSee('9988')
            ->assertDontSee('Ali Demir');

        $saved = $repair->fresh();
        $this->assertSame(['Ali Yilmaz', '0555 000 99 88', '905550009988'], [
            $saved->contact_name,
            $saved->contact_phone,
            $saved->contact_phone_normalized,
        ]);
        $this->assertSame(['Ali Demir', '905321112233'], [$saved->customer->name, $saved->customer->phone_normalized]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'customer_repairs',
            'event' => 'repair_contact_updated',
            'subject_id' => $repair->id,
            'causer_id' => $this->cashier->id,
        ]);

        $untouched = $sibling->fresh();
        $this->assertNull($untouched->contact_name);
        $this->assertSame($sibling->revision, $untouched->revision);
        Livewire::actingAs($this->cashier)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $sibling])
            ->assertSee('Ali Demir')
            ->assertSee('2233')
            ->assertDontSee('Ali Yilmaz');

        Livewire::actingAs($this->cashier)
            ->test(RepairList::class, ['store' => $this->store])
            ->set('search', '05550009988')
            ->assertSee($repair->reference)
            ->assertSee('Ali Yilmaz')
            ->assertDontSee($sibling->reference)
            ->set('search', '05321112233')
            ->assertSee($sibling->reference)
            ->assertDontSee($repair->reference);

        $this->actingAs($this->cashier)
            ->get(route('pos.repairs.ticket', [$this->store, $repair]))
            ->assertOk()
            ->assertSee('Ali Yilmaz', false)
            ->assertSee('9988', false)
            ->assertDontSee('Ali Demir', false);

        $page->call('startCashIntake')
            ->assertSeeHtml('data-cash-intake="take"')
            ->call('confirmHandover')
            ->assertHasNoErrors();

        $closed = $repair->fresh()->load('payment');
        $this->assertSame(CustomerRepairStatus::HANDED_OVER, $closed->status);
        $this->assertSame(85000, $closed->payment->amountMinor());
        $this->assertSame('Ali Yilmaz', $closed->contact_name);
        $this->assertSame(CustomerRepairStatus::READY, $sibling->fresh()->status);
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
