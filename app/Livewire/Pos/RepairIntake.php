<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Actions\Customers\FindCounterCustomers;
use App\Actions\Customers\SaveCounterCustomer;
use App\Actions\Repairs\IntakeCustomerRepair;
use App\Exceptions\Inventory\IdempotencyConflictException;
use App\Livewire\Pos\Concerns\UsesPosLocale;
use App\Models\Customer;
use App\Models\CustomerRepair;
use App\Models\Store;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Take in a customer phone at the branch: find or create the customer, record the device, and
 * show a stable intake reference with a print link.
 */
class RepairIntake extends Component
{
    use UsesPosLocale;

    #[Locked]
    public int $storeId;

    #[Locked]
    public string $requestKey = '';

    #[Locked]
    public ?int $customerId = null;

    #[Locked]
    public ?string $customerName = null;

    #[Locked]
    public ?string $customerPhone = null;

    #[Locked]
    public ?int $createdRepairId = null;

    public string $customerSearch = '';

    /** @var list<array{id: int, name: string, phone: string}> */
    public array $customerResults = [];

    public string $customerSearchedFor = '';

    public string $newCustomerName = '';

    public string $newCustomerPhone = '';

    public string $phoneModel = '';

    public string $imei = '';

    public string $reportedFault = '';

    public string $physicalCondition = '';

    public string $accessoriesReceived = '';

    public function mount(Store $store): void
    {
        $this->storeId = $store->id;
        $this->authorizePage();
        $this->requestKey = (string) Str::uuid();
    }

    public function searchCustomers(FindCounterCustomers $find): void
    {
        $store = $this->authorizePage();
        $term = mb_substr(Str::squish($this->customerSearch), 0, 80);

        $this->customerResults = $find(auth()->user(), $store, $term)
            ->map(fn (Customer $customer): array => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->maskedPhone(),
            ])
            ->values()
            ->all();
        $this->customerSearchedFor = $term;
        $this->resetValidation(['customer_phone']);

        if ($this->customerResults === [] && $term !== '') {
            if (preg_match('/\p{L}/u', $term) === 1) {
                $this->newCustomerName = $term;
            } else {
                $this->newCustomerPhone = $term;
            }

            $archived = FindCounterCustomers::archivedPhoneMatch($store, $term);

            if ($archived !== null) {
                $this->addError('customer_phone', SaveCounterCustomer::archivedMessage(auth()->user(), $archived));
            }
        }
    }

    public function selectCustomer(int $customerId): void
    {
        $store = $this->authorizePage();
        $customer = $store->customers()->active()->find($customerId);

        if ($customer === null) {
            $this->addError('customer_id', __('pos.repairs.errors.customer_unavailable'));

            return;
        }

        $this->chooseCustomer($customer);
    }

    public function createCustomer(SaveCounterCustomer $save): void
    {
        $store = $this->authorizePage();
        $this->resetValidation(['customer_name', 'customer_phone', 'customer_id']);

        $customer = $save(auth()->user(), $store, $this->newCustomerName, $this->newCustomerPhone);
        $this->chooseCustomer($customer);
    }

    public function clearCustomer(): void
    {
        $this->authorizePage();
        $this->customerId = null;
        $this->customerName = null;
        $this->customerPhone = null;
    }

    public function save(IntakeCustomerRepair $intake): void
    {
        $store = $this->authorizePage();
        $this->resetValidation();

        if ($this->customerId === null) {
            $this->addError('customer_id', __('pos.repairs.errors.customer_required'));

            return;
        }

        try {
            $repair = $intake(auth()->user(), $store, [
                'customer_id' => $this->customerId,
                'phone_model' => $this->phoneModel,
                'imei' => $this->imei,
                'reported_fault' => $this->reportedFault,
                'physical_condition' => $this->physicalCondition,
                'accessories_received' => $this->accessoriesReceived,
            ], $this->requestKey);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (IdempotencyConflictException) {
            $this->addError('form', __('pos.repairs.errors.intake_conflict'));

            return;
        }

        $this->createdRepairId = $repair->id;
        $this->dispatch('notify', ['type' => 'success', 'message' => __('pos.repairs.intake_saved', ['reference' => $repair->reference])]);
    }

    public function render(): View
    {
        $store = $this->authorizePage();
        $created = $this->createdRepairId === null
            ? null
            : CustomerRepair::query()
                ->with('customer:id,name,phone,phone_normalized')
                ->where('store_id', $store->id)
                ->whereKey($this->createdRepairId)
                ->first();

        return view('livewire.pos.repair-intake', [
            'store' => $store,
            'created' => $created,
            ...$this->localeViewData(),
        ])->layout('layouts.pos', ['title' => __('pos.repairs.intake_title'), 'posStore' => $store]);
    }

    private function chooseCustomer(Customer $customer): void
    {
        $this->customerId = $customer->id;
        $this->customerName = $customer->name;
        $this->customerPhone = $customer->maskedPhone();
        $this->customerResults = [];
        $this->customerSearchedFor = '';
        $this->newCustomerName = '';
        $this->newCustomerPhone = '';
        $this->customerSearch = '';
        $this->resetValidation(['customer_id', 'customer_name', 'customer_phone']);
    }

    private function authorizePage(): Store
    {
        $store = Store::query()->findOrFail($this->storeId);
        $this->authorize('manageCustomerRepairs', $store);

        return $store;
    }
}
