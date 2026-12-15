<?php

declare(strict_types=1);

namespace App\Livewire\Backend\OperationalCatalog;

use App\Actions\Catalog\GenerateInternalBarcode;
use App\Actions\Catalog\SaveProductDefinition;
use App\Actions\Inventory\FindUnitsByIdentifier;
use App\Enums\CatalogIdentifierType;
use App\Enums\IdentifierType;
use App\Enums\TrackingMode;
use App\Exceptions\Inventory\IdempotencyConflictException;
use App\Livewire\Backend\Concerns\UsesOperationalLocale;
use App\Models\CatalogBrand;
use App\Models\CatalogCategory;
use App\Models\ProductDefinition;
use App\Services\Purchasing\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class DefinitionsIndex extends Component
{
    use UsesOperationalLocale;
    use WithPagination;

    public const SEARCH_MODES = ['name', 'sku', 'barcode', 'serial', 'imei'];

    /** @var list<string> */
    private const CATALOG_IDENTIFIER_MODES = ['sku', 'barcode'];

    /** @var list<string> */
    private const UNIT_IDENTIFIER_MODES = ['serial', 'imei'];

    public const BARCODE_REVEAL_DIALOG = 'catalog-barcode-reveal';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'name')]
    public string $searchBy = 'name';

    public bool $formOpen = false;

    #[Locked]
    public ?int $editingDefinitionId = null;

    #[Locked]
    public string $submissionKey = '';

    /**
     * Barcode shown when the edit form opened; distinguishes intentional clear from a stale blank.
     */
    #[Locked]
    public ?string $loadedBarcode = null;

    public string $name = '';

    public string $model = '';

    public string $description = '';

    public string $trackingMode = 'quantity';

    public string $sku = '';

    public string $barcode = '';

    public ?int $brandId = null;

    public ?int $categoryId = null;

    public bool $isActive = true;

    public string $sellingPrice = '';

    public bool $barcodeRevealOpen = false;

    public string $revealedName = '';

    public string $revealedBarcode = '';

    public function mount(): void
    {
        $this->authorize('viewAny', ProductDefinition::class);
        $this->renewSubmissionKey();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSearchBy(): void
    {
        $this->resetPage();
    }

    public function openCreateForm(): void
    {
        $this->authorize('create', ProductDefinition::class);

        $this->resetForm();
        $this->formOpen = true;
    }

    public function openEditForm(int $definitionId): void
    {
        $definition = ProductDefinition::query()->findOrFail($definitionId);
        $this->authorize('update', $definition);

        $this->resetForm();
        $this->editingDefinitionId = $definition->id;
        $this->name = $definition->name;
        $this->model = (string) $definition->model;
        $this->description = (string) $definition->description;
        $this->trackingMode = $definition->tracking_mode->value;
        $this->sku = (string) $definition->sku;
        $this->barcode = (string) $definition->barcode;
        $this->loadedBarcode = $definition->barcode;
        $this->brandId = $definition->catalog_brand_id;
        $this->categoryId = $definition->catalog_category_id;
        $this->isActive = $definition->is_active;
        $priceMinor = $definition->sellingPriceMinor();
        $this->sellingPrice = $priceMinor === null ? '' : Money::input($priceMinor);
        $this->formOpen = true;
    }

    public function closeForm(): void
    {
        $this->resetForm();
        $this->formOpen = false;
    }

    public function save(SaveProductDefinition $saveProductDefinition): void
    {
        $definition = $this->editingDefinitionId !== null
            ? ProductDefinition::query()->findOrFail($this->editingDefinitionId)
            : null;

        $input = [
            'name' => $this->name,
            'model' => $this->model,
            'description' => $this->description,
            'tracking_mode' => $this->trackingMode,
            'sku' => $this->sku,
            'barcode' => $this->barcode,
            'catalog_brand_id' => $this->brandId,
            'catalog_category_id' => $this->categoryId,
            'is_active' => $this->isActive,
        ];

        if ($definition !== null) {
            $input['expected_barcode'] = $this->loadedBarcode;
        }

        if (auth()->user()->can('setSellingPrice', ProductDefinition::class)) {
            $input['selling_price'] = $this->trackingMode === TrackingMode::USED_DEVICE->value ? '' : $this->sellingPrice;
        }

        $wasCreate = $definition === null;
        $submittedBarcode = ProductDefinition::normalizeIdentifier($this->barcode);

        try {
            $saved = $saveProductDefinition(
                auth()->user(),
                $definition,
                $input,
                $wasCreate ? $this->submissionKey : null,
            );
        } catch (IdempotencyConflictException) {
            $this->renewSubmissionKey();
            $this->addError('name', __('catalog.errors.submission_conflict'));

            return;
        }

        if ($wasCreate) {
            $this->renewSubmissionKey();
        }

        $this->closeForm();

        if ($wasCreate && $submittedBarcode === null && $saved->barcode !== null) {
            $this->revealBarcode($saved);

            return;
        }

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => $wasCreate ? __('catalog.messages.definition_created') : __('catalog.messages.definition_updated'),
        ]);
    }

    public function generateInternalBarcode(GenerateInternalBarcode $generate): void
    {
        if ($this->editingDefinitionId === null) {
            return;
        }

        $definition = ProductDefinition::query()->findOrFail($this->editingDefinitionId);

        $saved = $generate(auth()->user(), $definition);
        $this->barcode = (string) $saved->barcode;
        $this->revealBarcode($saved);
    }

    public function dismissBarcodeReveal(): void
    {
        $this->barcodeRevealOpen = false;
        $this->revealedName = '';
        $this->revealedBarcode = '';
        $this->dispatch('close-dialog', id: self::BARCODE_REVEAL_DIALOG);
    }

    private function revealBarcode(ProductDefinition $definition): void
    {
        $this->revealedName = $definition->name;
        $this->revealedBarcode = (string) $definition->barcode;
        $this->barcodeRevealOpen = true;
        $this->dispatch('open-dialog', id: self::BARCODE_REVEAL_DIALOG);
    }

    private function renewSubmissionKey(): void
    {
        $this->submissionKey = (string) Str::uuid();
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingDefinitionId', 'name', 'model', 'description', 'trackingMode',
            'sku', 'barcode', 'loadedBarcode', 'brandId', 'categoryId', 'isActive', 'sellingPrice',
        ]);
        $this->resetErrorBag();
    }

    /**
     * @return Collection<int, CatalogBrand>
     */
    private function brandOptions(): Collection
    {
        return CatalogBrand::query()
            ->where(fn ($query) => $query->where('is_active', true)->when($this->brandId, fn ($q) => $q->orWhereKey($this->brandId)))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * @return Collection<int, CatalogCategory>
     */
    private function categoryOptions(): Collection
    {
        return CatalogCategory::query()
            ->where(fn ($query) => $query->where('is_active', true)->when($this->categoryId, fn ($q) => $q->orWhereKey($this->categoryId)))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Exact unit-identifier candidates for the selected search mode.
     *
     * @return list<string>
     */
    private function unitIdentifierValues(string $searchBy, string $identifier): array
    {
        [$imeis, $serials] = FindUnitsByIdentifier::candidates($identifier);

        return $searchBy === 'imei' ? $imeis : $serials;
    }

    #[Layout('layouts.backend')]
    public function render(): View
    {
        $this->authorize('viewAny', ProductDefinition::class);

        $searchBy = in_array($this->searchBy, self::SEARCH_MODES, true) ? $this->searchBy : 'name';
        $identifier = ProductDefinition::normalizeIdentifier($this->search);

        $definitions = ProductDefinition::query()
            ->with(['brand:id,name', 'category:id,name'])
            ->when($searchBy === 'name', fn ($query) => $query->search($this->search))
            ->when(
                in_array($searchBy, self::CATALOG_IDENTIFIER_MODES, true) && $identifier !== null,
                fn ($query) => $query->withIdentifier(CatalogIdentifierType::from($searchBy), $identifier),
            )
            ->when(
                in_array($searchBy, self::UNIT_IDENTIFIER_MODES, true) && $identifier !== null,
                fn ($query) => $query->withUnitIdentifier(
                    IdentifierType::from($searchBy),
                    $this->unitIdentifierValues($searchBy, $identifier),
                ),
            )
            ->orderBy('name')
            ->paginate(25);

        $editing = $this->editingDefinitionId !== null
            ? ProductDefinition::query()->find($this->editingDefinitionId)
            : null;

        return view('livewire.backend.operational-catalog.definitions-index', [
            'definitions' => $definitions,
            'trackingModes' => TrackingMode::cases(),
            'brands' => $this->formOpen ? $this->brandOptions() : collect(),
            'categories' => $this->formOpen ? $this->categoryOptions() : collect(),
            'trackingModeLocked' => $editing?->isTrackingModeLocked() ?? false,
            'canGenerateInternalBarcode' => $editing !== null
                && $editing->barcode === null
                && auth()->user()->can('update', $editing),
            'isFiltering' => $identifier !== null,
            'canSetPrice' => auth()->user()->can('setSellingPrice', ProductDefinition::class),
            ...$this->localeViewData(),
        ])->title(__('catalog.title'));
    }
}
