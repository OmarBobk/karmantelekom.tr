<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Cashbox\CloseCashboxSession;
use App\Actions\Cashbox\OpenCashboxSession;
use App\Actions\Customers\SaveCounterCustomer;
use App\Actions\Repairs\ConfirmCustomerRepairHandover;
use App\Actions\Repairs\CorrectCustomerRepairSettlement;
use App\Actions\Repairs\IntakeCustomerRepair;
use App\Actions\Repairs\RecordRepairCardApproval;
use App\Actions\Repairs\SaveCustomerRepairCosts;
use App\Actions\Repairs\SaveCustomerRepairEstimate;
use App\Actions\Repairs\StartRepairCashIntake;
use App\Actions\Repairs\StartRepairTerminalPayment;
use App\Actions\Repairs\TransitionCustomerRepair;
use App\Enums\CashMovementType;
use App\Enums\CustomerRepairPaymentMethod;
use App\Enums\CustomerRepairStatus;
use App\Livewire\Pos\CashboxSessionPage;
use App\Livewire\Pos\RepairDetail;
use App\Livewire\Pos\SalesHistory;
use App\Models\CashboxSession;
use App\Models\CashMovement;
use App\Models\CustomerRepair;
use App\Models\CustomerRepairSettlementCorrection;
use App\Models\User;
use Database\Seeders\OperationalStoreSetupSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithPos;
use Tests\TestCase;

class CustomerRepairSettlementCorrectionTest extends TestCase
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
    public function the_owner_can_correct_recorded_costs_on_a_paid_repair_and_employees_cannot(): void
    {
        $repair = $this->handedOverCashRepair();

        Livewire::actingAs($this->cashier)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->assertDontSee(__('pos.repairs.correct_settlement'))
            ->call('editSettlement')
            ->assertHasErrors(['status']);

        $this->assertThrows(
            fn () => app(CorrectCustomerRepairSettlement::class)(
                $this->cashier,
                $this->store,
                $repair,
                '300,00',
                '50,00',
                '900',
                'Wrong costs',
                (string) Str::uuid(),
                $repair->revision,
            ),
            AuthorizationException::class,
        );

        Livewire::actingAs($this->owner)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->assertSee(__('pos.repairs.correct_settlement'))
            ->call('editSettlement')
            ->set('settlementPartsCost', '300')
            ->set('settlementTechnicianCost', '50')
            ->set('receivedAmount', '900')
            ->set('correctionReason', 'Parts and technician were mistyped')
            ->call('saveSettlement')
            ->assertHasNoErrors()
            ->assertSet('editingSettlement', false)
            ->assertSee('550,00');

        $saved = $repair->fresh()->load('payment.latestSettlementCorrection');
        $this->assertSame(['300.00', '50.00', 55000], [
            $saved->parts_cost,
            $saved->technician_cost,
            $saved->directProfitMinor(),
        ]);
        $this->assertSame(90000, $saved->payment->amountMinor());
        $this->assertSame(90000, $saved->payment->effectiveAmountMinor());
        $this->assertSame(1, CustomerRepairSettlementCorrection::query()->count());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'customer_repairs',
            'event' => 'repair_settlement_corrected',
            'subject_id' => $saved->id,
            'causer_id' => $this->owner->id,
        ]);
    }

    #[Test]
    public function cash_fee_correction_appends_to_the_original_closed_session_without_rewriting_its_snapshot(): void
    {
        $repair = $this->handedOverCashRepair();
        $payment = $repair->payment;
        $session = CashboxSession::query()->where('store_id', $this->store->id)->sole();
        $this->assertSame(190000, $session->expectedMinor());

        $closed = app(CloseCashboxSession::class)(
            $this->owner,
            $this->store,
            $session->id,
            '1900.00',
            '1900.00',
            null,
        );
        $this->assertSame(['1900.00', '1900.00', '0.00'], [
            $closed->expected_closing,
            $closed->counted_closing,
            $closed->closing_difference,
        ]);

        $key = (string) Str::uuid();
        $first = app(CorrectCustomerRepairSettlement::class)(
            $this->owner,
            $this->store,
            $repair->fresh(),
            '200,00',
            '100,00',
            '800',
            'Cash taken was 800, not 900',
            $key,
            $repair->revision,
        );
        $replay = app(CorrectCustomerRepairSettlement::class)(
            $this->owner,
            $this->store,
            $first,
            '200,00',
            '100,00',
            '800',
            'Cash taken was 800, not 900',
            $key,
            $first->revision,
        );
        $this->assertSame($first->revision, $replay->revision);
        $this->assertSame(1, CustomerRepairSettlementCorrection::query()->count());

        $correction = CustomerRepairSettlementCorrection::query()->sole();
        $this->assertSame(['900.00', '800.00'], [$correction->previous_amount, $correction->new_amount]);
        $this->assertSame(80000, $payment->fresh()->effectiveAmountMinor());
        $this->assertSame(90000, $payment->fresh()->amountMinor());
        $this->assertSame(50000, $repair->fresh()->directProfitMinor());

        $movement = CashMovement::query()
            ->where('customer_repair_settlement_correction_id', $correction->id)
            ->sole();
        $this->assertSame([
            CashMovementType::REPAIR_CASH_CORRECTION_OUT,
            '100.00',
            $closed->id,
            $payment->received_at->toDateTimeString(),
        ], [
            $movement->type,
            $movement->amount,
            $movement->cashbox_session_id,
            $movement->occurred_at->toDateTimeString(),
        ]);

        $closed = $closed->fresh();
        $this->assertSame(['1900.00', '1900.00', '0.00'], [
            $closed->expected_closing,
            $closed->counted_closing,
            $closed->closing_difference,
        ]);
        $this->assertTrue($closed->hasPostCloseCorrections());
        $this->assertSame([180000, 10000], [
            $closed->correctedExpectedMinor(),
            $closed->correctedClosingDifferenceMinor(),
        ]);

        Livewire::actingAs($this->owner)
            ->test(CashboxSessionPage::class, ['store' => $this->store, 'session' => $closed->id])
            ->assertSeeHtml('data-expected-closing')
            ->assertSeeHtml('data-corrected-closing')
            ->assertSee('1.900,00')
            ->assertSee('1.800,00')
            ->assertSee('+100,00')
            ->assertSee(__('pos.cashbox.movement_types.repair_cash_correction_out'));

        Livewire::actingAs($this->owner)
            ->withQueryParams(['q' => $repair->reference])
            ->test(SalesHistory::class, ['store' => $this->store])
            ->assertSee($repair->reference, false)
            ->assertSee('800,00', false)
            ->assertDontSee('900,00', false);
    }

    #[Test]
    public function card_fee_correction_preserves_the_original_approval_and_updates_revenue_views(): void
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
        app(ConfirmCustomerRepairHandover::class)($this->cashier, $this->store, $repair->fresh(), [
            'method' => 'card',
            'final_fee' => '900.00',
        ], (string) Str::uuid(), $repair->fresh()->revision);

        $repair = $repair->fresh()->load(['payment', 'cardApproval']);
        $this->assertSame(90000, $repair->cardApproval->amountMinor());

        Livewire::actingAs($this->owner)
            ->test(RepairDetail::class, ['store' => $this->store, 'repair' => $repair])
            ->call('editSettlement')
            ->set('settlementPartsCost', '350')
            ->set('settlementTechnicianCost', '0')
            ->set('receivedAmount', '850')
            ->set('correctionReason', 'Terminal amount was verified as 850')
            ->call('saveSettlement')
            ->assertHasNoErrors();

        $saved = $repair->fresh()->load(['payment.latestSettlementCorrection', 'cardApproval']);
        $this->assertSame(90000, $saved->cardApproval->amountMinor());
        $this->assertSame('APPR-900', $saved->cardApproval->reference);
        $this->assertSame(90000, $saved->payment->amountMinor());
        $this->assertSame(85000, $saved->payment->effectiveAmountMinor());
        $this->assertSame(CustomerRepairPaymentMethod::CARD, $saved->payment->method);
        $this->assertSame(0, CashMovement::query()->count());
        $this->assertSame(50000, $saved->directProfitMinor());

        Livewire::actingAs($this->owner)
            ->withQueryParams(['q' => $saved->reference])
            ->test(SalesHistory::class, ['store' => $this->store])
            ->assertSee($saved->reference, false)
            ->assertSee('850,00', false);
    }

    private function handedOverCashRepair(): CustomerRepair
    {
        $repair = $this->readyRepair($this->cashier, estimate: '900,00');
        $repair = app(SaveCustomerRepairCosts::class)($this->cashier, $this->store, $repair, '200,00', '100,00', $repair->revision);
        app(OpenCashboxSession::class)($this->owner, $this->store, '1000', null);
        $intake = app(StartRepairCashIntake::class)($this->cashier, $this->store, $repair, '900.00', (string) Str::uuid());
        app(ConfirmCustomerRepairHandover::class)($this->cashier, $this->store, $repair, [
            'method' => 'cash',
            'final_fee' => '900.00',
            'cash_intake_id' => $intake->id,
        ], (string) Str::uuid(), $repair->revision);

        return $repair->fresh()->load('payment');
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
