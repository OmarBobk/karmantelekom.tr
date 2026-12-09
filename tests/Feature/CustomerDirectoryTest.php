<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Customers\FindCounterCustomers;
use App\Actions\Customers\RecordCustomerPayment;
use App\Actions\Customers\SaveCounterCustomer;
use App\Actions\Customers\SetCustomerArchived;
use App\Actions\Customers\UpdateCustomerDetails;
use App\Actions\Pos\ReviewCheckout;
use App\Actions\Repairs\IntakeCustomerRepair;
use App\Livewire\Pos\CustomerDirectory;
use App\Models\Customer;
use App\Models\Store;
use App\Services\Customers\CustomerAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\InteractsWithPos;
use Tests\TestCase;

class CustomerDirectoryTest extends TestCase
{
    use InteractsWithPos;
    use RefreshDatabase;

    private Customer $customer;

    private Store $otherStore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCounter(cableStock: 50);
        $this->useEnglishLocale();
        $this->customer = Customer::factory()->atCounter($this->store, '05321234567')->create(['name' => 'Ahmet Yılmaz', 'created_by' => $this->owner->id]);
        $this->otherStore = Store::factory()->create(['code' => 'KT02', 'name' => 'Karman Aksaray']);
    }

    #[Test]
    public function an_employee_edits_a_customer_in_their_branch_and_is_denied_other_branches_and_archiving(): void
    {
        $cashier = $this->createCashier();
        $sameBranch = Customer::factory()->atCounter($this->store, '05329998877')->create(['name' => 'Elif Kaya', 'created_by' => null]);
        $theirs = Customer::factory()->atCounter($this->otherStore, '05551112233')->create(['name' => 'Other Branch Customer']);
        Customer::query()->create(['name' => 'Legacy Customer', 'phone' => '0212 000 00 00']);

        $this->actingAs($cashier)->get(route('pos.customer-directory'))
            ->assertOk()
            ->assertSee([
                'Ahmet Yılmaz',
                'Elif Kaya',
                __('pos.customer_directory.unknown'),
                __('pos.nav.customer_directory'),
                __('pos.nav.counter'),
                __('pos.nav.sales'),
                $this->store->code,
            ])
            ->assertDontSee(['Other Branch Customer', 'Legacy Customer']);

        Livewire::actingAs($cashier)->test(CustomerDirectory::class)
            ->call('startEdit', $this->customer->id)
            ->set('editPhone', '0532 999 88 77')
            ->call('saveEdit')
            ->assertHasErrors(['phone' => __('pos.customer_directory.errors.phone_taken', ['name' => 'Elif Kaya'])])
            ->set('editName', '  Ahmet   Yılmaz Jr ')
            ->set('editPhone', '+90 533 765 43 21')
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->assertSet('editingId', null)
            ->call('startEdit', $theirs->id)
            ->assertForbidden();

        $this->assertSame(['Ahmet Yılmaz Jr', '+90 533 765 43 21', '905337654321'], [
            $this->customer->fresh()->name, $this->customer->fresh()->phone, $this->customer->fresh()->phone_normalized,
        ]);

        $audit = Activity::query()->where('log_name', 'customers')->sole();
        $this->assertSame(['customer_updated', $cashier->id, $this->customer->id], [$audit->event, $audit->causer_id, $audit->subject_id]);
        $this->assertSame(['from' => '••• 4567', 'to' => '••• 4321'], $audit->properties['changes']['phone']);
        $this->assertNotNull($audit->created_at);

        foreach ([
            fn () => app(UpdateCustomerDetails::class)($cashier, $theirs, 'Renamed', '05551112233'),
            fn () => app(SetCustomerArchived::class)($cashier, $sameBranch, true),
            fn () => app(SetCustomerArchived::class)($cashier, $theirs, true),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The action must be refused.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(['Other Branch Customer', null, null], [$theirs->fresh()->name, $theirs->fresh()->archived_at, $sameBranch->fresh()->archived_at]);
        $this->actingAs($this->createCashier($this->otherStore, withPos: false, name: 'No POS'))->get(route('pos.customer-directory'))->assertForbidden();
    }

    #[Test]
    public function the_owner_archives_then_restores_a_customer_whose_existing_debt_stays_collectable(): void
    {
        $sale = $this->creditSale($this->customer, 10, '300', '199');
        $stale = app(ReviewCheckout::class)($this->owner, $this->store, $this->cableLine(1), null, null, $this->customer->id);
        Customer::query()->create(['name' => 'Legacy Customer', 'phone' => '0212 000 00 00']);

        $this->actingAs($this->owner)->get(route('pos.customer-directory'))
            ->assertOk()
            ->assertSee(['Legacy Customer', __('pos.customer_directory.no_branch'), __('pos.customer_directory.read_only')]);

        Livewire::actingAs($this->owner)->test(CustomerDirectory::class)
            ->call('archive', $this->customer->id)
            ->assertHasNoErrors()
            ->call('archive', $this->customer->id)
            ->assertHasErrors(['status' => __('pos.customer_directory.errors.already_archived')])
            ->call('showStatus', 'archived')
            ->assertSee('Ahmet Yılmaz');

        $this->assertTrue($this->customer->fresh()->isArchived());
        $this->assertCount(0, app(FindCounterCustomers::class)($this->owner, $this->store, '0532 123 45 67'));
        $this->assertRefused(fn () => app(ReviewCheckout::class)($this->owner, $this->store, $this->cableLine(1), null, null, $this->customer->id), 'customer');
        $this->assertRefused(fn () => $this->finalize($this->owner, $stale, '49.90'), 'customer');
        $this->assertRefused(fn () => app(IntakeCustomerRepair::class)($this->owner, $this->store, [
            'customer_id' => $this->customer->id, 'phone_model' => 'iPhone 12', 'reported_fault' => 'Screen', 'physical_condition' => 'Scratched',
        ], (string) Str::uuid()), 'customer_id');
        $this->assertRefused(
            fn () => app(SaveCounterCustomer::class)($this->owner, $this->store, 'Someone', '+90 532 123 45 67'),
            'customer_phone',
            __('pos.customer.errors.archived_owner', ['name' => 'Ahmet Yılmaz']),
        );

        $this->actingAs($this->owner)->get(route('pos.customers.show', [$this->store, $this->customer]))->assertOk()->assertSee($sale->number);
        app(RecordCustomerPayment::class)($this->owner, $this->store, $this->customer->fresh(), ['amount' => '100', 'method' => 'cash'], 'debt-after-archive');
        $this->assertSame(20_000, CustomerAccount::totalDueMinor(app(CustomerAccount::class)->openDebts($this->customer)));

        Livewire::actingAs($this->owner)->test(CustomerDirectory::class, ['status' => 'archived'])
            ->call('restore', $this->customer->id)
            ->assertHasNoErrors();

        $this->assertFalse($this->customer->fresh()->isArchived());
        $this->assertSame($this->customer->id, app(ReviewCheckout::class)($this->owner, $this->store, $this->cableLine(1), null, null, $this->customer->id)->customer_id);
        $this->assertSame(
            [['customer_archived', $this->owner->id], ['customer_restored', $this->owner->id]],
            Activity::query()->where('log_name', 'customers')->orderBy('id')->get()->map(fn (Activity $activity): array => [$activity->event, $activity->causer_id])->all(),
        );
    }

    private function assertRefused(callable $attempt, string $field, ?string $message = null): void
    {
        try {
            $attempt();
            $this->fail("The action must be refused on {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());

            if ($message !== null) {
                $this->assertSame($message, $exception->errors()[$field][0]);
            }
        }
    }
}
