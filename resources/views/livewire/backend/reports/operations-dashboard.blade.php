@php
    use App\Services\Purchasing\LocalizedMoney;
    use App\Services\Reporting\RecordedSalesReport;
    $link = 'inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-medium text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50';
    $quietLink = 'inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-medium text-blue-800 hover:bg-blue-50';
    $signedCount = fn (int $delta): string => ($delta > 0 ? '+' : '').$delta;
    $signedMoney = fn (int $delta): string => ($delta > 0 ? '+' : '').LocalizedMoney::format($delta);
    $deltaClass = fn (int $delta): string => match (true) {
        $delta > 0 => 'text-emerald-800',
        $delta < 0 => 'text-red-700',
        default => 'text-slate-700',
    };
    $formatPercent = function (?float $percent): string {
        if ($percent === null) {
            return __('reports.sales.delta_new');
        }
        $signed = ($percent > 0 ? '+' : '').rtrim(rtrim(number_format($percent, 1, '.', ''), '0'), '.');

        return __('reports.sales.delta_percent', ['value' => $signed]);
    };
    $periodFrom = '<bdi dir="ltr">'.e($from).'</bdi>';
    $periodTo = '<bdi dir="ltr">'.e($to).'</bdi>';
    $attentionCount = is_countable($attention) ? count($attention) : 0;
@endphp
<div dir="{{ $textDirection }}" lang="{{ $locale }}" class="mx-auto max-w-6xl space-y-5 text-start">
    <header class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            @if ($branch)
                <a href="{{ route('subdomain.operations.dashboard', ['from' => $from, 'to' => $to]) }}" class="text-sm font-medium text-blue-700 hover:underline">{{ __('reports.all_branches') }}</a>
                <h1 class="mt-1 flex flex-wrap items-center gap-2 text-2xl font-bold tracking-tight text-slate-900">
                    {{ $branch->name }}
                    <span dir="ltr" class="rounded-lg bg-slate-100 px-2 py-0.5 font-mono text-sm font-medium text-slate-700">{{ $branch->code }}</span>
                </h1>
                <p class="mt-1 text-sm text-slate-500">{{ __('reports.branch_subtitle') }}</p>
            @else
                <h1 class="text-2xl font-bold tracking-tight text-slate-900">{{ __('reports.title') }}</h1>
                <p class="mt-1 text-sm text-slate-500">{{ __('reports.subtitle') }}</p>
            @endif
        </div>
        <nav class="flex flex-wrap gap-2" aria-label="{{ __('reports.navigation') }}">
            @if ($canViewFinance)
                <a href="{{ route('subdomain.operations.finance', ['from' => $from, 'to' => $to]) }}" class="{{ $link }}">{{ __('reports.open_finance') }}</a>
            @endif
            @if ($canViewReview)
                <a href="{{ route('subdomain.operations.review', ['from' => $from, 'to' => $to]) }}" class="{{ $link }}">{{ __('reports.review.navigation') }}</a>
            @endif
            @if ($canViewAudit)
                <a href="{{ route('subdomain.operations.audit', ['from' => $from, 'to' => $to]) }}" class="{{ $link }}">{{ __('reports.audit.navigation') }}</a>
            @endif
        </nav>
    </header>

    @if ($rows->isEmpty())
        <div class="rounded-2xl border-2 border-dashed border-slate-300 bg-white px-6 py-12 text-center">
            <h2 class="text-base font-semibold text-slate-900">{{ __('reports.empty_title') }}</h2>
            <p class="mt-1 text-sm text-slate-500">{{ __('reports.empty_body') }}</p>
        </div>
    @else
        <x-operations.report-date-range id="dashboard-range" :range-error="$rangeError" />

        @unless ($rangeError)
            {{-- Lead answer: period, total, comparison, mix --}}
            <section aria-labelledby="dashboard-lead-title" class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200" wire:loading.class="opacity-60">
                <div class="border-b border-slate-100 px-4 py-4 sm:px-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="inline-flex items-center rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-700">
                                {!! __('reports.sales.period_badge', ['from' => $periodFrom, 'to' => $periodTo]) !!}
                            </p>
                            <h2 id="dashboard-lead-title" class="mt-2 text-base font-semibold text-slate-900">{{ __('reports.sales.lead_title') }}</h2>
                            <p class="mt-1 text-xs font-medium uppercase tracking-wide text-slate-500">{{ __('reports.sales.not_profit_short') }}</p>
                        </div>
                        @if ($canViewFinance)
                            <a href="{{ route('subdomain.operations.finance', ['from' => $from, 'to' => $to]) }}" class="{{ $quietLink }}">{{ __('reports.sales.open_finance_hint') }}</a>
                        @endif
                    </div>
                    @if ($incomplete)
                        <p class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-950 ring-1 ring-amber-200" role="status">{{ __('reports.sales.incomplete') }}</p>
                    @endif
                </div>

                <div class="grid gap-5 p-4 sm:grid-cols-2 sm:p-5 lg:grid-cols-12">
                    <div class="lg:col-span-5">
                        <p class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ __('reports.sales.recorded_total') }}</p>
                        <p dir="ltr" class="mt-1 text-start text-4xl font-bold tabular-nums tracking-tight text-slate-900">{{ LocalizedMoney::format($ownerTotalMinor) }} <span class="text-2xl font-semibold">TRY</span></p>
                        <p class="mt-2 text-sm text-slate-600">
                            {{ __('reports.sales.previous_period', ['from' => $previousFrom, 'to' => $previousTo]) }}:
                            <span dir="ltr" class="font-semibold tabular-nums text-slate-900">{{ LocalizedMoney::format($ownerPreviousTotalMinor) }} TRY</span>
                        </p>
                        <p class="mt-1 text-sm">
                            <span dir="ltr" @class(['font-semibold tabular-nums', $deltaClass($ownerTotalDelta)])>{{ $signedMoney($ownerTotalDelta) }} TRY</span>
                            <span @class(['ms-1 font-semibold tabular-nums', $deltaClass($ownerTotalDelta)])>{{ $formatPercent($ownerTotalDeltaPercent) }}</span>
                        </p>
                    </div>

                    <div class="lg:col-span-3">
                        <p class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ __('reports.sales.count') }}</p>
                        <p dir="ltr" class="mt-1 text-start text-3xl font-bold tabular-nums tracking-tight text-slate-900">{{ $ownerCount }}</p>
                        <p class="mt-2 text-sm text-slate-600">
                            {{ __('reports.sales.previous_short') }}:
                            <span dir="ltr" class="font-semibold tabular-nums">{{ $ownerPreviousCount }}</span>
                            ·
                            <span dir="ltr" @class(['font-semibold tabular-nums', $deltaClass($ownerCountDelta)])>{{ $signedCount($ownerCountDelta) }}</span>
                            <span @class(['font-semibold tabular-nums', $deltaClass($ownerCountDelta)])>{{ $formatPercent($ownerCountDeltaPercent) }}</span>
                        </p>
                        @if ($ownerAverageTicketMinor !== null)
                            <p class="mt-3 text-xs font-medium uppercase tracking-wide text-slate-500">{{ __('reports.sales.average_ticket') }}</p>
                            <p dir="ltr" class="mt-1 text-start text-xl font-semibold tabular-nums text-slate-900">{{ LocalizedMoney::format($ownerAverageTicketMinor) }} TRY</p>
                        @endif
                    </div>

                    <div class="lg:col-span-4">
                        <p class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ __('reports.sales.composition_title') }}</p>
                        <dl class="mt-2 space-y-2 text-sm">
                            @foreach ([
                                ['cash', __('reports.sales.tender.cash'), 'bg-slate-700'],
                                ['card', __('reports.sales.tender.card'), 'bg-blue-600'],
                                ['credit', __('reports.sales.tender.credit'), 'bg-amber-500'],
                            ] as [$key, $label, $bar])
                                @php
                                    $amount = $ownerComposition[$key];
                                    $share = $ownerTotalMinor > 0 ? min(100, max(0, ($amount / $ownerTotalMinor) * 100)) : 0;
                                @endphp
                                <div>
                                    <div class="flex items-baseline justify-between gap-3">
                                        <dt class="text-slate-600">{{ $label }}</dt>
                                        <dd dir="ltr" @class(['font-semibold tabular-nums', $key === 'credit' ? 'text-amber-900' : 'text-slate-900'])>{{ LocalizedMoney::format($amount) }}</dd>
                                    </div>
                                    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
                                        <div class="h-full rounded-full {{ $bar }}" style="width: {{ $share }}%"></div>
                                    </div>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                </div>

                <details class="border-t border-slate-100 px-4 py-3 sm:px-5">
                    <summary class="cursor-pointer text-sm font-medium text-slate-700">{{ __('reports.sales.numbers_explained') }}</summary>
                    <div class="mt-2 space-y-2 text-xs text-slate-500">
                        <p>{!! __('reports.sales.period', ['from' => $periodFrom, 'to' => $periodTo]) !!}</p>
                        <p>{{ __('reports.sales.scope_note') }}</p>
                        <p>{{ __('reports.sales.composition_note') }}</p>
                    </div>
                </details>
            </section>
        @endunless

        @if ($attentionCount > 0)
            <section aria-labelledby="dashboard-attention-title" class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-amber-200">
                <div class="border-b border-amber-100 bg-amber-50 px-4 py-3 sm:px-5">
                    <h2 id="dashboard-attention-title" class="text-base font-semibold text-amber-950">{{ __('reports.attention.title_count', ['count' => $attentionCount]) }}</h2>
                    <p class="mt-1 text-sm text-amber-900/80">{{ __('reports.attention.subtitle') }}</p>
                </div>
                <ul class="divide-y divide-slate-100">
                    @foreach ($attention as $item)
                        <li wire:key="attention-{{ $item['key'] }}" class="flex flex-wrap items-start justify-between gap-3 px-4 py-3 sm:px-5">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900">{{ $item['label'] }}</p>
                                <p class="mt-0.5 text-sm text-slate-600">{{ $item['detail'] }}</p>
                            </div>
                            @if ($item['url'])
                                <a href="{{ $item['url'] }}" class="{{ $link }} shrink-0 ring-amber-200">{{ __('reports.attention.open') }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @unless ($rangeError)
            <section aria-labelledby="dashboard-charts-title" class="space-y-4">
                <div>
                    <h2 id="dashboard-charts-title" class="text-base font-semibold text-slate-900">{{ __('reports.sales.charts_title') }}</h2>
                    <p class="text-sm text-slate-600">{{ __('reports.sales.granularity_note', ['granularity' => __('reports.sales.granularity.'.$series['granularity'])]) }}</p>
                </div>

                <div
                    wire:key="dashboard-charts-{{ $from }}-{{ $to }}-{{ $storeId ?? 'all' }}-{{ $chartVersion }}"
                    wire:ignore
                    class="grid gap-4 lg:grid-cols-2"
                    x-data="operationsDashboardCharts(@js($chartPayload))"
                >
                    <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 sm:p-5">
                        <h3 class="text-sm font-semibold text-slate-900">{{ __('reports.sales.time_chart') }}</h3>
                        <p class="mt-1 text-xs text-slate-500">{{ __('reports.sales.chart_not_profit') }}</p>
                        <div class="relative mt-3 h-56">
                            <p
                                x-show="! payload.hasTimeData"
                                x-cloak
                                class="absolute inset-0 flex items-center justify-center rounded-xl bg-slate-50 text-sm text-slate-500 ring-1 ring-dashed ring-slate-200"
                                x-text="payload.emptyLabel"
                            ></p>
                            <canvas x-ref="timeChart" role="img" :aria-label="timeLabel" x-bind:class="payload.hasTimeData ? '' : 'opacity-0'"></canvas>
                        </div>
                    </div>
                    <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 sm:p-5">
                        <h3 class="text-sm font-semibold text-slate-900">{{ __('reports.sales.branch_chart') }}</h3>
                        <p class="mt-1 text-xs text-slate-500">{{ __('reports.sales.chart_not_profit') }}</p>
                        <div class="relative mt-3 h-56">
                            <p
                                x-show="! payload.hasBranchData"
                                x-cloak
                                class="absolute inset-0 flex items-center justify-center rounded-xl bg-slate-50 text-sm text-slate-500 ring-1 ring-dashed ring-slate-200"
                                x-text="payload.emptyLabel"
                            ></p>
                            <canvas x-ref="branchChart" role="img" :aria-label="branchLabel" x-bind:class="payload.hasBranchData ? '' : 'opacity-0'"></canvas>
                        </div>
                    </div>
                </div>

                <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200">
                    <div class="border-b border-slate-100 px-4 py-3">
                        <h3 class="text-sm font-semibold text-slate-900">{{ __('reports.sales.table_alternative') }}</h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="bg-slate-50 text-xs text-slate-600">
                                <tr>
                                    <th scope="col" class="px-4 py-2 text-start font-medium">{{ __('reports.sales.branch') }}</th>
                                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.count') }}</th>
                                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.total') }}</th>
                                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.share') }}</th>
                                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.previous_short') }}</th>
                                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.delta') }}</th>
                                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.tender.cash') }}</th>
                                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.tender.card') }}</th>
                                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.tender.credit') }}</th>
                                    <th scope="col" class="px-4 py-2"><span class="sr-only">{{ __('reports.sales.view_sales') }}</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($rows as $row)
                                    <tr wire:key="dashboard-sales-{{ $row['store']->id }}" @class(['bg-slate-50/60' => $row['count'] === 0])>
                                        <th scope="row" class="px-4 py-3 text-start font-medium text-slate-900">
                                            @if ($branch)
                                                {{ $row['store']->name }}
                                            @else
                                                <a href="{{ route('subdomain.operations.dashboard.store', [$row['store'], 'from' => $from, 'to' => $to]) }}" aria-label="{{ __('reports.sales.open_branch_label', ['branch' => $row['store']->code]) }}" class="text-blue-800 hover:underline">{{ $row['store']->name }}</a>
                                            @endif
                                            <span dir="ltr" class="ms-1 font-mono text-xs text-slate-500">{{ $row['store']->code }}</span>
                                            @if ($row['count'] === 0)
                                                <span class="ms-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">{{ __('reports.sales.zero_sales') }}</span>
                                            @endif
                                        </th>
                                        <td dir="ltr" class="px-4 py-3 text-end font-mono tabular-nums text-slate-900">{{ $row['count'] }}</td>
                                        <td class="px-4 py-3 text-end font-semibold text-slate-900"><span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($row['total_minor']) }} TRY</span></td>
                                        <td class="px-4 py-3 text-end text-slate-600">
                                            <span dir="ltr" class="tabular-nums">{{ __('reports.sales.of_total', ['value' => rtrim(rtrim(number_format($row['share_percent'], 1, '.', ''), '0'), '.')]) }}</span>
                                        </td>
                                        <td class="px-4 py-3 text-end text-slate-600"><span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($row['previous_total_minor']) }}</span></td>
                                        <td class="px-4 py-3 text-end"><span dir="ltr" @class(['tabular-nums font-medium', $deltaClass($row['total_delta'])])>{{ $signedMoney($row['total_delta']) }}</span></td>
                                        <td class="px-4 py-3 text-end"><span dir="ltr" class="tabular-nums text-slate-800">{{ LocalizedMoney::format($row['cash']) }}</span></td>
                                        <td class="px-4 py-3 text-end"><span dir="ltr" class="tabular-nums text-slate-800">{{ LocalizedMoney::format($row['card']) }}</span></td>
                                        <td class="px-4 py-3 text-end"><span dir="ltr" class="tabular-nums text-amber-900">{{ LocalizedMoney::format($row['credit']) }}</span></td>
                                        <td class="px-4 py-3 text-end">
                                            <a href="{{ route('pos.sales', [$row['store'], 'from' => $from, 'to' => $to]) }}" aria-label="{{ __('reports.sales.view_sales_label', ['branch' => $row['store']->code]) }}" class="{{ $quietLink }}">{{ __('reports.sales.view_sales') }}</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            @unless ($branch)
                                <tfoot class="border-t-2 border-slate-200 bg-slate-50">
                                    <tr>
                                        <th scope="row" class="px-4 py-3 text-start font-semibold text-slate-900">{{ __('reports.all_branches') }}</th>
                                        <td dir="ltr" class="px-4 py-3 text-end font-mono font-semibold tabular-nums text-slate-900">{{ $ownerCount }}</td>
                                        <td class="px-4 py-3 text-end font-bold text-slate-900"><span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($ownerTotalMinor) }} TRY</span></td>
                                        <td class="px-4 py-3 text-end font-semibold text-slate-700"><span dir="ltr" class="tabular-nums">100%</span></td>
                                        <td class="px-4 py-3 text-end font-semibold text-slate-700"><span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($ownerPreviousTotalMinor) }}</span></td>
                                        <td class="px-4 py-3 text-end font-semibold"><span dir="ltr" class="tabular-nums">{{ $signedMoney($ownerTotalDelta) }}</span></td>
                                        <td class="px-4 py-3 text-end font-semibold"><span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($ownerComposition['cash']) }}</span></td>
                                        <td class="px-4 py-3 text-end font-semibold"><span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($ownerComposition['card']) }}</span></td>
                                        <td class="px-4 py-3 text-end font-semibold"><span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($ownerComposition['credit']) }}</span></td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            @endunless
                        </table>
                    </div>
                </div>

                <div
                    class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200"
                    x-data="{ open: false }"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">{{ __('reports.sales.time_table') }}</h3>
                            <p class="text-xs text-slate-500">{{ __('reports.sales.granularity_note', ['granularity' => __('reports.sales.granularity.'.$series['granularity'])]) }}</p>
                        </div>
                        <button
                            type="button"
                            class="{{ $link }}"
                            x-on:click="open = ! open"
                            x-bind:aria-expanded="open.toString()"
                            x-text="open ? @js(__('reports.sales.hide_time_table')) : @js(__('reports.sales.show_time_table'))"
                        ></button>
                    </div>
                    <div x-cloak x-show="open">
                        <div class="max-h-80 overflow-auto">
                            <table class="min-w-full text-sm">
                                <thead class="sticky top-0 bg-slate-50 text-xs text-slate-600">
                                    <tr>
                                        <th scope="col" class="px-4 py-2 text-start font-medium">{{ __('reports.sales.bucket') }}</th>
                                        <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.count') }}</th>
                                        <th scope="col" class="px-4 py-2 text-end font-medium">{{ __('reports.sales.total') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach ($series['buckets'] as $bucket)
                                        @php($bucketParams = RecordedSalesReport::bucketHistoryParams($bucket))
                                        <tr wire:key="bucket-{{ $bucket['key'] }}">
                                            <th scope="row" class="px-4 py-2 text-start font-medium text-slate-900">
                                                @if ($branch)
                                                    <a href="{{ route('pos.sales', [$branch, ...$bucketParams]) }}" class="text-blue-800 hover:underline">{{ $bucket['label'] }}</a>
                                                @elseif ($bucket['uses_interval'])
                                                    <span>{{ $bucket['label'] }}</span>
                                                    <span class="mt-1 flex flex-wrap gap-2 text-xs font-normal">
                                                        @foreach ($rows as $row)
                                                            <a href="{{ route('pos.sales', [$row['store'], ...$bucketParams]) }}" class="text-blue-800 hover:underline">{{ $row['store']->code }}</a>
                                                        @endforeach
                                                    </span>
                                                @else
                                                    <a href="{{ route('subdomain.operations.dashboard', ['from' => $bucketParams['from'], 'to' => $bucketParams['to']]) }}" class="text-blue-800 hover:underline">{{ $bucket['label'] }}</a>
                                                @endif
                                            </th>
                                            <td dir="ltr" class="px-4 py-2 text-end font-mono tabular-nums">{{ $bucket['count'] }}</td>
                                            <td class="px-4 py-2 text-end"><span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($bucket['total_minor']) }} TRY</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </section>
        @else
            <p class="rounded-2xl bg-white px-4 py-8 text-center text-sm text-slate-600 shadow-sm ring-1 ring-slate-200">{{ __('reports.sales.unavailable') }}</p>
        @endunless

        @if ($inventory->isNotEmpty())
            <section aria-labelledby="dashboard-inventory-title" class="space-y-3">
                <div>
                    <h2 id="dashboard-inventory-title" class="text-base font-semibold text-slate-900">{{ __('reports.inventory.title') }}</h2>
                    <p class="text-sm text-slate-600">{{ __('reports.inventory.live_note') }}</p>
                    <details class="mt-1">
                        <summary class="cursor-pointer text-xs font-medium text-slate-500">{{ __('reports.inventory.definitions') }}</summary>
                        <div class="mt-1 space-y-1 text-xs text-slate-500">
                            <p>{{ __('reports.inventory.out_of_stock_note') }}</p>
                            <p>{{ __('reports.inventory.low_stock_note') }}</p>
                        </div>
                    </details>
                </div>
                <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($inventory as $store)
                        <li wire:key="dashboard-inventory-{{ $store->id }}" class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
                            <div class="flex items-start justify-between gap-3">
                                <p class="min-w-0 truncate font-semibold text-slate-900">{{ $store->name }}</p>
                                <span dir="ltr" class="shrink-0 rounded-lg bg-slate-100 px-2 py-0.5 font-mono text-xs text-slate-700">{{ $store->code }}</span>
                            </div>
                            <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                                <div>
                                    <dt class="text-xs text-slate-500">{{ __('reports.inventory.quantity_on_hand') }}</dt>
                                    <dd dir="ltr" class="text-start font-mono text-lg font-semibold tabular-nums text-slate-900">{{ (int) $store->quantity_on_hand }}</dd>
                                </div>
                                <div>
                                    <dt class="text-xs text-slate-500">{{ __('reports.inventory.available_units') }}</dt>
                                    <dd dir="ltr" class="text-start font-mono text-lg font-semibold tabular-nums text-slate-900">{{ $store->available_units_count }}</dd>
                                </div>
                            </dl>
                            <div class="mt-4 grid grid-cols-2 gap-3 border-t border-slate-100 pt-3">
                                <div>
                                    <p class="text-xs text-slate-500">{{ __('reports.inventory.low_stock') }}</p>
                                    <p dir="ltr" class="font-mono text-2xl font-semibold tabular-nums {{ $store->low_stock_count > 0 ? 'text-amber-800' : 'text-slate-900' }}">{{ $store->low_stock_count }}</p>
                                </div>
                                <div>
                                    <p class="text-xs text-slate-500">{{ __('reports.inventory.out_of_stock') }}</p>
                                    <p dir="ltr" class="font-mono text-2xl font-semibold tabular-nums {{ $store->out_of_stock_count > 0 ? 'text-amber-800' : 'text-slate-900' }}">{{ $store->out_of_stock_count }}</p>
                                </div>
                            </div>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <a href="{{ route('subdomain.inventory.store', $store) }}" aria-label="{{ __('reports.inventory.open_label', ['branch' => $store->code]) }}" class="{{ $link }}">{{ __('reports.inventory.open') }}</a>
                                <a href="{{ route('subdomain.inventory.store', [$store, 'stock' => 'low']) }}" aria-label="{{ __('reports.inventory.low_stock_label', ['branch' => $store->code]) }}" class="inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-medium text-amber-900 ring-1 ring-amber-200 hover:bg-amber-50">{{ __('reports.inventory.view_low_stock') }}</a>
                                <a href="{{ route('subdomain.inventory.store', [$store, 'stock' => 'out']) }}" aria-label="{{ __('reports.inventory.out_of_stock_label', ['branch' => $store->code]) }}" class="inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-medium text-amber-900 ring-1 ring-amber-200 hover:bg-amber-50">{{ __('reports.inventory.view_out_of_stock') }}</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif
</div>

@script
<script>
Alpine.data('operationsDashboardCharts', (payload) => ({
    payload,
    timeChart: null,
    branchChart: null,
    timeLabel: '',
    branchLabel: '',
    init() {
        this.timeLabel = this.payload.time?.labels?.length
            ? `${this.payload.recordedLabel}: ${this.payload.granularityLabel}`
            : this.payload.recordedLabel;
        this.branchLabel = this.payload.recordedLabel;
        queueMicrotask(() => this.render());
        this._onResize = () => {
            this.timeChart?.resize();
            this.branchChart?.resize();
        };
        window.addEventListener('resize', this._onResize);
    },
    destroy() {
        window.removeEventListener('resize', this._onResize);
        this.timeChart?.destroy();
        this.branchChart?.destroy();
        this.timeChart = null;
        this.branchChart = null;
    },
    render() {
        if (typeof Chart === 'undefined') {
            return;
        }
        this.timeChart?.destroy();
        this.branchChart?.destroy();
        const blue = 'rgb(37, 99, 235)';
        const blueFill = 'rgba(37, 99, 235, 0.12)';
        const formatTick = (value) => new Intl.NumberFormat(this.payload.locale === 'ar' ? 'tr-TR' : 'tr-TR', {
            maximumFractionDigits: 0,
        }).format(value);

        const common = {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (context) => {
                            const formatted = context.chart.$karmanFormatted?.[context.dataIndex]
                                ?? `${context.parsed.y} ${this.payload.currency}`;
                            return `${this.payload.recordedLabel}: ${formatted}`;
                        },
                    },
                },
            },
            scales: {
                x: {
                    ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 },
                    grid: { display: false },
                },
                y: {
                    beginAtZero: true,
                    ticks: { callback: formatTick },
                    grid: { color: 'rgba(15, 23, 42, 0.06)' },
                },
            },
        };

        const timeType = this.payload.singleDay ? 'bar' : 'line';
        const timeCanvas = this.$refs.timeChart;
        if (timeCanvas && this.payload.hasTimeData) {
            this.timeChart = new Chart(timeCanvas, {
                type: timeType,
                data: {
                    labels: this.payload.time.labels,
                    datasets: [{
                        data: this.payload.time.totals,
                        borderColor: blue,
                        backgroundColor: timeType === 'bar' ? blue : blueFill,
                        fill: timeType === 'line',
                        tension: 0.25,
                        pointRadius: timeType === 'line' ? 3 : 0,
                        maxBarThickness: 36,
                    }],
                },
                options: {
                    ...common,
                    onClick: (_event, elements) => {
                        if (! elements.length) return;
                        const url = this.payload.time.links[elements[0].index];
                        if (typeof url === 'string' && url !== '') window.location.href = url;
                    },
                },
            });
            this.timeChart.$karmanFormatted = this.payload.time.formatted;
        }

        const branchCanvas = this.$refs.branchChart;
        if (branchCanvas && this.payload.hasBranchData) {
            this.branchChart = new Chart(branchCanvas, {
                type: 'bar',
                data: {
                    labels: this.payload.branches.labels,
                    datasets: [{
                        data: this.payload.branches.totals,
                        backgroundColor: blue,
                        maxBarThickness: 48,
                    }],
                },
                options: {
                    ...common,
                    onClick: (_event, elements) => {
                        if (! elements.length) return;
                        const url = this.payload.branches.links[elements[0].index];
                        if (url) window.location.href = url;
                    },
                },
            });
            this.branchChart.$karmanFormatted = this.payload.branches.formatted;
        }
    },
}));
</script>
@endscript
