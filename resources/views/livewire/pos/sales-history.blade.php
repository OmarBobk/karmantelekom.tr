@php
    use App\Enums\SalePaymentMethod;
    use App\Models\Sale;
    use App\Services\Purchasing\LocalizedMoney;
    use App\Services\Reporting\RecordedSalesReport;
    $tenderMatch = function (Sale $sale) use ($tender): int {
        return match ($tender) {
            RecordedSalesReport::TENDER_CASH => $sale->payments->where('method', SalePaymentMethod::CASH)->sum(fn ($payment) => $payment->amountMinor()),
            RecordedSalesReport::TENDER_CARD => $sale->payments->where('method', SalePaymentMethod::CARD)->sum(fn ($payment) => $payment->amountMinor()),
            RecordedSalesReport::TENDER_CREDIT => $sale->creditMinor(),
            default => 0,
        };
    };
    $fieldClass = 'mt-1 block min-h-11 w-full rounded-xl border-pos-navy-line bg-white text-pos-ink shadow-sm focus:border-pos-gold focus:ring-pos-gold/40';
    $secondaryButton = 'inline-flex min-h-11 items-center justify-center rounded-xl px-4 text-sm font-medium text-pos-ink ring-1 ring-pos-navy-line hover:bg-pos-navy-mid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold';
    $primaryButton = 'inline-flex min-h-11 items-center justify-center rounded-xl bg-pos-gold px-4 text-sm font-semibold text-white hover:bg-pos-gold-deep disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold';
@endphp
<section dir="{{ $textDirection }}" lang="{{ $locale }}" aria-labelledby="pos-history-title" class="space-y-5 text-start">
    <header class="rounded-3xl bg-white px-5 py-5 shadow-sm ring-1 ring-pos-navy-line sm:px-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="min-w-0 max-w-2xl">
                <h1 id="pos-history-title" class="text-2xl font-semibold text-pos-ink">{{ __('pos.history.title') }}</h1>
                <p class="mt-1 text-sm text-pos-muted">{{ $seesAll ? __('pos.history.scope_all') : __('pos.history.scope_own') }}</p>
            </div>
            @if ($canExport)
                <div class="max-w-sm text-end">
                    <a href="{{ route('pos.sales.export', [$store, 'from' => $from, 'to' => $to, 'q' => $search, 'tender' => $tender, 'from_at' => $fromAt, 'to_at' => $toAt]) }}" class="{{ $secondaryButton }} text-pos-gold ring-pos-gold/30 hover:bg-pos-navy-mid">{{ __('reports.export.download') }}</a>
                    <p class="mt-1 text-xs text-pos-muted">{{ __('reports.export.help') }}</p>
                </div>
            @endif
        </div>
    </header>

    <form wire:submit="applyFilters" role="search" class="rounded-3xl bg-white p-5 shadow-sm ring-1 ring-pos-navy-line sm:p-6">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-12 lg:items-end">
            <div class="min-w-0 lg:col-span-4">
                <label for="pos-history-search" class="block text-sm font-medium text-pos-ink">{{ __('pos.history.search') }}</label>
                <input id="pos-history-search" type="search" wire:model="search" maxlength="80" autocomplete="off" placeholder="{{ __('pos.history.search_placeholder') }}" class="{{ $fieldClass }}">
            </div>
            <div class="lg:col-span-2">
                <label for="pos-history-from" class="block text-sm font-medium text-pos-ink">{{ __('pos.history.from') }}</label>
                <input id="pos-history-from" type="date" wire:model="from" dir="ltr" @if ($rangeError) aria-invalid="true" aria-describedby="pos-history-range-error" @endif class="{{ $fieldClass }}">
            </div>
            <div class="lg:col-span-2">
                <label for="pos-history-to" class="block text-sm font-medium text-pos-ink">{{ __('pos.history.to') }}</label>
                <input id="pos-history-to" type="date" wire:model="to" dir="ltr" @if ($rangeError) aria-invalid="true" aria-describedby="pos-history-range-error" @endif class="{{ $fieldClass }}">
            </div>
            <div class="lg:col-span-2">
                <label for="pos-history-tender" class="block text-sm font-medium text-pos-ink">{{ __('pos.history.tender') }}</label>
                <select id="pos-history-tender" wire:model="tender" class="{{ $fieldClass }}">
                    <option value="">{{ __('pos.history.tender_all') }}</option>
                    <option value="{{ RecordedSalesReport::TENDER_CASH }}">{{ __('reports.sales.tender.cash') }}</option>
                    <option value="{{ RecordedSalesReport::TENDER_CARD }}">{{ __('reports.sales.tender.card') }}</option>
                    <option value="{{ RecordedSalesReport::TENDER_CREDIT }}">{{ __('reports.sales.tender.credit') }}</option>
                </select>
            </div>
            <div class="flex flex-wrap gap-2 lg:col-span-2">
                <button type="submit" wire:loading.attr="disabled" class="{{ $primaryButton }}">{{ __('pos.history.apply') }}</button>
                @if ($isFiltering || $rangeError)
                    <button type="button" wire:click="clearFilters" class="{{ $secondaryButton }}">{{ __('pos.history.clear') }}</button>
                @endif
            </div>
        </div>
        @if ($rangeError)
            <p id="pos-history-range-error" role="alert" class="mt-3 text-sm font-medium text-red-700">{{ __('pos.history.range_'.$rangeError) }}</p>
        @endif
    </form>

    @if ($activeInterval)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-3xl bg-sky-50 px-5 py-4 text-sm text-sky-950 ring-1 ring-sky-200" role="status">
            <p>
                {{ __('pos.history.interval_active', ['start' => $activeInterval['start'], 'end' => $activeInterval['end']]) }}
                <span class="mt-1 block text-xs text-sky-900/80">{{ __('pos.history.interval_exclusive_note') }}</span>
            </p>
            <button type="button" wire:click="clearInterval" class="{{ $secondaryButton }} bg-white">{{ __('pos.history.clear_interval') }}</button>
        </div>
    @endif

    @if ($summary)
        <div class="grid gap-3 sm:grid-cols-2 {{ $repairSummary ? 'lg:grid-cols-3' : 'lg:grid-cols-2' }}" role="status">
            <div class="rounded-3xl bg-white px-5 py-4 shadow-sm ring-1 ring-pos-navy-line">
                <p class="text-sm text-pos-muted">{{ $isFiltering ? __('pos.history.summary_filtered') : __('pos.history.summary_all') }}</p>
                <p class="mt-1 text-sm font-medium text-pos-ink">{{ __('pos.history.summary_count') }}</p>
                <p dir="ltr" class="mt-1 text-2xl font-semibold tabular-nums text-pos-ink">{{ $summary['count'] }}</p>
            </div>
            <div class="rounded-3xl bg-white px-5 py-4 shadow-sm ring-1 ring-pos-navy-line">
                <p class="text-sm text-pos-muted">{{ __('pos.history.summary_product_total') }}</p>
                <p dir="ltr" class="mt-2 text-2xl font-semibold tabular-nums text-pos-ink">{{ LocalizedMoney::format($summary['total_minor']) }} <span class="text-base font-medium text-pos-muted">TRY</span></p>
                @if (isset($summary['tender'], $summary['match_minor']))
                    <p class="mt-2 text-xs text-pos-muted">
                        {{ __('pos.history.summary_match', ['tender' => __('reports.sales.tender.'.$summary['tender'])]) }}
                        <span dir="ltr" class="font-semibold tabular-nums text-pos-ink">{{ LocalizedMoney::format($summary['match_minor']) }} TRY</span>
                    </p>
                    <p class="mt-1 text-xs text-pos-muted">{{ __('pos.history.summary_match_note') }}</p>
                @endif
            </div>
            @if ($repairSummary)
                <div class="rounded-3xl bg-white px-5 py-4 shadow-sm ring-1 ring-pos-navy-line sm:col-span-2 lg:col-span-1">
                    <p class="text-sm text-pos-muted">{{ __('pos.history.summary_repair_total') }}</p>
                    <p dir="ltr" class="mt-2 text-2xl font-semibold tabular-nums text-pos-ink">{{ LocalizedMoney::format($repairSummary['total_minor']) }} <span class="text-base font-medium text-pos-muted">TRY</span></p>
                </div>
            @endif
        </div>
    @endif

    <div class="overflow-hidden rounded-3xl bg-white shadow-sm ring-1 ring-pos-navy-line" wire:loading.class="opacity-60">
        @if ($sales->isEmpty() && $repairPayments->isEmpty())
            <p class="px-5 py-10 text-center text-sm text-pos-muted">{{ $rangeError ? __('pos.history.range_unavailable') : __('pos.history.empty') }}</p>
        @else
            <ul class="divide-y divide-pos-navy-line">
                @foreach ($repairPayments as $repairPayment)
                    <li wire:key="repair-payment-{{ $repairPayment->id }}">
                        <a href="{{ route('pos.repairs.show', [$store, $repairPayment->repair]) }}" class="flex min-h-14 flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3.5 hover:bg-pos-navy-mid focus-visible:bg-pos-navy-mid focus-visible:outline-none">
                            <span dir="ltr" class="font-mono font-semibold text-pos-ink">{{ $repairPayment->repair?->reference }}</span>
                            <time dir="ltr" datetime="{{ $repairPayment->received_at->toIso8601String() }}" class="text-sm text-pos-muted">{{ Sale::displayTime($repairPayment->received_at) }}</time>
                            <span class="rounded-lg bg-emerald-50 px-1.5 py-0.5 text-xs font-medium text-emerald-900 ring-1 ring-emerald-200">{{ __('pos.repairs.service_entry') }}</span>
                            <span class="text-sm text-pos-muted">{{ $repairPayment->method->label() }}</span>
                            @if ($seesAll)
                                <span class="text-sm text-pos-muted">{{ $repairPayment->receiver?->name }}</span>
                            @endif
                            @if ($repairPayment->repair?->customer)
                                <span class="text-sm text-pos-ink">
                                    {{ $repairPayment->repair->customer->name }}
                                    <bdi dir="ltr" class="font-mono text-pos-muted">{{ $repairPayment->repair->customer->maskedPhone() }}</bdi>
                                </span>
                            @endif
                            <span dir="ltr" class="ms-auto font-semibold tabular-nums text-pos-ink">{{ LocalizedMoney::format($repairPayment->effectiveAmountMinor()) }} TRY</span>
                        </a>
                    </li>
                @endforeach
                @foreach ($sales as $sale)
                    <li wire:key="sale-{{ $sale->id }}">
                        <a href="{{ route('pos.sales.show', [$store, $sale]) }}" class="flex min-h-14 flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3.5 hover:bg-pos-navy-mid focus-visible:bg-pos-navy-mid focus-visible:outline-none">
                            <span dir="ltr" class="font-mono font-semibold text-pos-ink">{{ $sale->number }}</span>
                            <time dir="ltr" datetime="{{ $sale->completed_at->toIso8601String() }}" class="text-sm text-pos-muted">{{ Sale::displayTime($sale->completed_at) }}</time>
                            <span class="text-sm text-pos-muted">{{ trans_choice('pos.cart.count', $sale->lines_count, ['count' => $sale->lines_count]) }}</span>
                            <span class="text-sm text-pos-muted">{{ $sale->payments->map(fn ($payment) => $payment->method->label())->unique()->join(' + ') }}</span>
                            @if ($seesAll)
                                <span class="text-sm text-pos-muted">{{ $sale->cashier?->name }}</span>
                            @endif
                            @if ($sale->customer)
                                <span class="text-sm text-pos-ink">
                                    <span class="sr-only">{{ __('pos.customer.title') }}:</span>
                                    {{ $sale->customer->name }} <bdi dir="ltr" class="font-mono text-pos-muted">{{ $sale->customer->maskedPhone() }}</bdi>
                                </span>
                            @endif
                            @if ($sale->creditMinor() > 0)
                                <span class="rounded-lg bg-amber-50 px-1.5 py-0.5 text-xs font-medium text-amber-900 ring-1 ring-amber-200">
                                    {{ __('pos.fields.amount_paid') }} <span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($sale->paidMinor()) }}</span>
                                    · {{ __('pos.fields.credit') }} <span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($sale->creditMinor()) }}</span>
                                </span>
                            @endif
                            @if ($tender !== '')
                                <span class="rounded-lg bg-sky-50 px-1.5 py-0.5 text-xs font-medium text-sky-950 ring-1 ring-sky-200">
                                    {{ __('pos.history.row_match', ['tender' => __('reports.sales.tender.'.$tender)]) }}
                                    <span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($tenderMatch($sale)) }}</span>
                                </span>
                            @endif
                            <span dir="ltr" class="ms-auto font-semibold tabular-nums text-pos-ink">{{ LocalizedMoney::format($sale->totalMinor()) }} TRY</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="space-y-3">
        {{ $sales->links() }}
        {{ $repairPayments->links() }}
    </div>
</section>
