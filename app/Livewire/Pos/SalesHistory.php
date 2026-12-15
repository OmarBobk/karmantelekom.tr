<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Enums\CustomerRepairPaymentMethod;
use App\Livewire\Pos\Concerns\UsesPosLocale;
use App\Models\CustomerRepairPayment;
use App\Models\Sale;
use App\Models\Store;
use App\Services\Reporting\LocalDateRange;
use App\Services\Reporting\RecordedSalesReport;
use App\Services\Reporting\SalesCsv;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as EmptyPaginator;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Completed sales in one store: employees see their own, the owner sees all.
 * Search matches the sale number, a sold device identifier, a product, a card reference, or a
 * repair intake reference for service fees.
 *
 * The period is an inclusive range of Istanbul dates (from/to). The legacy single-day
 * ?date= link applies only when neither from nor to is given; a single bound means that day.
 * An optional tender filter (cash, card, credit) lists sales that include that part.
 * An optional exact UTC interval (from_at/to_at, exclusive end) narrows hourly drill-downs;
 * changing the calendar dates clears that interval, while search/tender/pagination keep it.
 */
class SalesHistory extends Component
{
    use UsesPosLocale;
    use WithPagination;

    #[Locked]
    public int $storeId;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    #[Url(except: '')]
    public string $date = '';

    #[Url(except: '')]
    public string $tender = '';

    #[Url(as: 'from_at', except: '')]
    public string $fromAt = '';

    #[Url(as: 'to_at', except: '')]
    public string $toAt = '';

    public function mount(Store $store): void
    {
        $this->storeId = $store->id;
        $this->authorizeHistory();
        $this->normalizeRange();
        $this->fromAt = Str::trim($this->fromAt);
        $this->toAt = Str::trim($this->toAt);
        $this->normalizeTender();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['from', 'to', 'date'], true)) {
            $this->fromAt = '';
            $this->toAt = '';
        }

        if (in_array($property, ['search', 'from', 'to', 'date', 'tender', 'fromAt', 'toAt'], true)) {
            $this->resetPage();
            $this->resetPage(pageName: 'repairPage');
        }
    }

    public function applyFilters(): void
    {
        $this->search = mb_substr(Str::trim($this->search), 0, 80);
        $this->normalizeRange();
        $this->normalizeTender();
        $this->fromAt = Str::trim($this->fromAt);
        $this->toAt = Str::trim($this->toAt);
        $this->resetPage();
        $this->resetPage(pageName: 'repairPage');
    }

    public function clearInterval(): void
    {
        $this->fromAt = '';
        $this->toAt = '';
        $this->resetPage();
        $this->resetPage(pageName: 'repairPage');
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'from', 'to', 'date', 'tender', 'fromAt', 'toAt');
        $this->resetPage();
        $this->resetPage(pageName: 'repairPage');
    }

    public function render(): View
    {
        $store = $this->authorizeHistory();
        $seesAll = auth()->user()->can('viewAllSales', $store);
        [$from, $to] = $this->range();
        $fromAt = Str::trim($this->fromAt);
        $toAt = Str::trim($this->toAt);
        $rangeError = LocalDateRange::salesFilterError($from, $to, $fromAt, $toAt);
        $tender = RecordedSalesReport::isTender($this->tender) ? $this->tender : '';
        $activeInterval = $rangeError === null ? LocalDateRange::intervalDisplay($fromAt, $toAt) : null;

        if ($rangeError !== null) {
            $sales = new EmptyPaginator([], 0, 25);
            $summary = null;
            $repairSummary = null;
            $repairPayments = new EmptyPaginator([], 0, 25, null, ['pageName' => 'repairPage']);
        } else {
            $filtered = SalesCsv::query(auth()->user(), $store, $this->search, $from, $to, $tender, $fromAt, $toAt);
            $summary = $seesAll
                ? ($tender !== ''
                    ? RecordedSalesReport::tenderSummary($filtered->clone(), $tender)
                    : Sale::recordedSummary($filtered->clone()))
                : null;
            $sales = $this->page($filtered);
            if ($tender === RecordedSalesReport::TENDER_CREDIT) {
                $repairSummary = null;
                $repairPayments = new EmptyPaginator([], 0, 25, null, ['pageName' => 'repairPage']);
            } else {
                $repairFiltered = $this->repairPaymentsQuery($store, $from, $to, $tender, $fromAt, $toAt);
                $repairAggregate = (clone $repairFiltered)
                    ->selectRaw('count(*) as aggregate_count, coalesce(sum(('.$this->effectiveRepairAmountSql().')), 0) as aggregate_total')
                    ->first();
                $repairSummary = $repairAggregate === null ? null : [
                    'count' => (int) $repairAggregate->aggregate_count,
                    'total_minor' => (int) round(((float) $repairAggregate->aggregate_total) * 100),
                ];
                $repairPayments = $this->repairPaymentsPage($repairFiltered);
            }
        }

        return view('livewire.pos.sales-history', [
            'store' => $store,
            'sales' => $sales,
            'repairPayments' => $repairPayments,
            'repairSummary' => $repairSummary,
            'summary' => $summary,
            'rangeError' => $rangeError,
            'seesAll' => $seesAll,
            'canExport' => $seesAll && $rangeError === null,
            'tender' => $tender,
            'fromAt' => $fromAt,
            'toAt' => $toAt,
            'activeInterval' => $activeInterval,
            'isFiltering' => Str::trim($this->search) !== '' || $from !== '' || $tender !== '' || $fromAt !== '' || $toAt !== '',
            ...$this->localeViewData(),
        ])->layout('layouts.pos', ['posStore' => $store])->title(__('pos.history.title'));
    }

    /**
     * Repair fees in the same branch/window as sales history, including search by intake reference.
     *
     * @return Builder<CustomerRepairPayment>
     */
    private function repairPaymentsQuery(Store $store, string $from, string $to, string $tender, string $fromAt, string $toAt): Builder
    {
        $term = Str::trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';
        $interval = SalesCsv::resolvedInterval($fromAt, $toAt);

        return CustomerRepairPayment::query()
            ->visibleTo(auth()->user(), $store)
            ->with([
                'repair:id,store_id,reference,customer_id',
                'repair.customer:id,name,phone_normalized',
                'receiver:id,name',
                'latestSettlementCorrection',
            ])
            ->when($term !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('terminal_reference', $term)
                ->orWhereHas('repair', fn ($repairs) => $repairs->where('reference', 'like', $like))))
            ->when($interval !== null, fn ($query) => $query
                ->where('received_at', '>=', $interval[0])
                ->where('received_at', '<', $interval[1]))
            ->when($interval === null && $from !== '', function ($query) use ($from, $to) {
                [$start, $end] = LocalDateRange::utcBounds(LocalDateRange::date($from), LocalDateRange::date($to));
                $query->where('received_at', '>=', $start)->where('received_at', '<', $end);
            })
            ->when($tender === RecordedSalesReport::TENDER_CASH, fn ($query) => $query->where('method', CustomerRepairPaymentMethod::CASH))
            ->when($tender === RecordedSalesReport::TENDER_CARD, fn ($query) => $query->where('method', CustomerRepairPaymentMethod::CARD));
    }

    /**
     * @param  Builder<CustomerRepairPayment>  $filtered
     * @return LengthAwarePaginator<int, CustomerRepairPayment>
     */
    private function repairPaymentsPage(Builder $filtered): LengthAwarePaginator
    {
        return $filtered
            ->latest('received_at')
            ->latest('id')
            ->paginate(25, pageName: 'repairPage');
    }

    /**
     * Latest settlement correction amount when present; otherwise the original payment amount.
     */
    private function effectiveRepairAmountSql(): string
    {
        return 'coalesce((select new_amount from customer_repair_settlement_corrections '
            .'where customer_repair_payment_id = customer_repair_payments.id '
            .'order by id desc limit 1), amount)';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function range(): array
    {
        $from = Str::trim($this->from);
        $to = Str::trim($this->to);

        if ($from === '' && $to === '') {
            $legacyDate = Str::trim($this->date);

            return [$legacyDate, $legacyDate];
        }

        return [$from === '' ? $to : $from, $to === '' ? $from : $to];
    }

    private function normalizeRange(): void
    {
        [$this->from, $this->to] = $this->range();
        $this->date = '';
    }

    private function normalizeTender(): void
    {
        $this->tender = RecordedSalesReport::isTender(Str::trim($this->tender)) ? Str::trim($this->tender) : '';
    }

    /**
     * @param  Builder<Sale>  $filtered
     * @return LengthAwarePaginator<int, Sale>
     */
    private function page(Builder $filtered): LengthAwarePaginator
    {
        return $filtered
            ->with(['cashier:id,name', 'customer:id,name,phone_normalized', 'payments:id,sale_id,method,amount', 'debt:id,sale_id,original_amount'])
            ->withCount('lines')
            ->latest('completed_at')
            ->latest('id')
            ->paginate(25);
    }

    private function authorizeHistory(): Store
    {
        $store = Store::query()->findOrFail($this->storeId);
        $this->authorize('usePos', $store);

        return $store;
    }
}
