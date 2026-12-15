@php
    use App\Enums\CustomerRepairStatus;
    use App\Models\Sale;
    use App\Services\Purchasing\LocalizedMoney;
    use Carbon\CarbonInterface;
    $primaryButton = 'inline-flex min-h-11 items-center justify-center rounded-xl bg-pos-gold px-4 text-sm font-semibold text-white shadow-sm hover:bg-pos-gold-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold';
    $secondaryButton = 'inline-flex min-h-11 items-center justify-center rounded-xl bg-white px-4 text-sm font-medium text-pos-ink ring-1 ring-pos-navy-line hover:bg-pos-navy-mid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold';
    $statusClass = fn (CustomerRepairStatus $status): string => match ($status) {
        CustomerRepairStatus::RECEIVED => 'bg-slate-100 text-slate-800 ring-slate-200',
        CustomerRepairStatus::IN_PROGRESS => 'bg-sky-50 text-sky-800 ring-sky-200',
        CustomerRepairStatus::READY => 'bg-emerald-50 text-emerald-800 ring-emerald-200',
        CustomerRepairStatus::HANDED_OVER => 'bg-emerald-50 text-emerald-800 ring-emerald-200',
        CustomerRepairStatus::RETURNED_UNREPAIRED => 'bg-amber-50 text-amber-900 ring-amber-200',
    };
    $ago = fn (?\Carbon\Carbon $at): string => $at === null ? '' : $at->copy()->locale($locale)->diffForHumans(['parts' => 1]);
    $tabs = ['open' => [__('pos.repairs.open'), $openCount], 'closed' => [__('pos.repairs.closed'), $closedCount]];
    $activeTab = $open ? 'open' : 'closed';
@endphp
<section dir="{{ $textDirection }}" lang="{{ $locale }}" aria-labelledby="repairs-title" class="space-y-5 text-start">
    <header class="rounded-3xl bg-white px-5 py-5 shadow-sm ring-1 ring-pos-navy-line sm:px-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="min-w-0 max-w-2xl">
                <h1 id="repairs-title" class="text-2xl font-semibold text-pos-ink">{{ __('pos.repairs.title') }}</h1>
                <p class="mt-1 text-sm text-pos-muted">{{ $open ? __('pos.repairs.help') : __('pos.repairs.help_closed') }}</p>
            </div>
            <a href="{{ route('pos.repairs.create', $store) }}" class="{{ $primaryButton }}">{{ __('pos.repairs.new') }}</a>
        </div>

        <div class="mt-5 flex flex-wrap items-center gap-3">
            <div role="group" aria-label="{{ __('pos.repairs.title') }}" class="inline-flex rounded-2xl bg-pos-navy-mid p-1 ring-1 ring-pos-navy-line">
                @foreach ($tabs as $value => [$label, $count])
                    <button
                        type="button"
                        wire:click="$set('tab', '{{ $value }}')"
                        aria-pressed="{{ $activeTab === $value ? 'true' : 'false' }}"
                        @class([
                            'inline-flex min-h-10 items-center gap-2 rounded-xl px-4 text-sm font-medium transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold',
                            'bg-white text-pos-ink shadow-sm' => $activeTab === $value,
                            'text-pos-muted hover:text-pos-ink' => $activeTab !== $value,
                        ])
                    >
                        <span>{{ $label }}</span>
                        <span @class([
                            'rounded-full px-2 py-0.5 text-xs font-semibold tabular-nums',
                            'bg-pos-gold text-white' => $activeTab === $value,
                            'bg-white text-pos-muted ring-1 ring-pos-navy-line' => $activeTab !== $value,
                        ])>{{ $count }}</span>
                    </button>
                @endforeach
            </div>

            <form wire:submit="applySearch" role="search" class="flex min-w-0 flex-1 basis-72 gap-2">
                <label for="repairs-search" class="sr-only">{{ __('pos.repairs.search') }}</label>
                <div class="relative min-w-0 flex-1">
                    <svg class="pointer-events-none absolute inset-y-0 start-3 my-auto h-4 w-4 text-pos-muted" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 3.358 9.857l3.143 3.143a.75.75 0 1 0 1.06-1.06l-3.142-3.144A5.5 5.5 0 0 0 9 3.5ZM5 9a4 4 0 1 1 8 0 4 4 0 0 1-8 0Z" clip-rule="evenodd" />
                    </svg>
                    <input
                        id="repairs-search"
                        type="search"
                        dir="auto"
                        wire:model="search"
                        maxlength="80"
                        autocomplete="off"
                        enterkeyhint="search"
                        placeholder="{{ __('pos.repairs.search_placeholder') }}"
                        aria-describedby="repairs-search-help"
                        class="block min-h-11 w-full rounded-xl border-pos-navy-line bg-white ps-9 text-pos-ink shadow-sm placeholder:text-pos-muted focus:border-pos-gold focus:ring-pos-gold/40"
                    >
                    <span id="repairs-search-help" class="sr-only">{{ __('pos.repairs.search_help') }}</span>
                </div>
                <button type="submit" class="{{ $secondaryButton }}">{{ __('pos.history.apply') }}</button>
                @if ($search !== '')
                    <button type="button" wire:click="clearSearch" class="{{ $secondaryButton }}">{{ __('pos.history.clear') }}</button>
                @endif
            </form>
        </div>
    </header>

    <div class="overflow-hidden rounded-3xl bg-white shadow-sm ring-1 ring-pos-navy-line" wire:loading.class="opacity-60">
        @if ($repairs->isEmpty())
            <p class="px-5 py-12 text-center text-sm text-pos-muted">
                @if ($search !== '')
                    {{ $open ? __('pos.repairs.no_matches', ['term' => $search]) : __('pos.repairs.no_closed_matches', ['term' => $search]) }}
                @else
                    {{ $open ? __('pos.repairs.empty') : __('pos.repairs.empty_closed') }}
                @endif
            </p>
        @else
            <ul class="divide-y divide-pos-navy-line">
                @foreach ($repairs as $repair)
                    @php
                        $feeMinor = $repair->payment?->effectiveAmountMinor();
                    @endphp
                    <li wire:key="repair-{{ $repair->id }}">
                        <a href="{{ route('pos.repairs.show', [$store, $repair]) }}" class="group grid gap-x-6 gap-y-2 px-5 py-4 transition hover:bg-pos-navy-mid focus-visible:bg-pos-navy-mid focus-visible:outline-none sm:grid-cols-12 sm:items-center">
                            {{-- Device, fault, customer --}}
                            <span class="min-w-0 sm:col-span-5">
                                <span class="block truncate font-semibold text-pos-ink">{{ $repair->phone_model }}</span>
                                <span class="mt-0.5 block truncate text-sm text-pos-muted">{{ $repair->reported_fault }}</span>
                                <span class="mt-1 block truncate text-sm text-pos-ink/80">
                                    {{ $repair->contactName() }}
                                    @if ($repair->maskedContactPhone() !== '')
                                        <bdi dir="ltr" class="ms-1 tabular-nums text-pos-muted">{{ $repair->maskedContactPhone() }}</bdi>
                                    @endif
                                    @if ($repair->imei)
                                        <span class="text-pos-muted">·</span> <bdi dir="ltr" class="tabular-nums text-pos-muted">{{ $repair->imei }}</bdi>
                                    @endif
                                </span>
                            </span>

                            {{-- Time and money --}}
                            <span class="min-w-0 text-sm sm:col-span-4">
                                @if ($open)
                                    <span class="block text-pos-ink">{{ __('pos.repairs.received_ago', ['ago' => $ago($repair->received_at)]) }}</span>
                                    @if ($repair->status === CustomerRepairStatus::READY && $repair->ready_at)
                                        <span class="mt-0.5 block font-medium text-emerald-800">{{ __('pos.repairs.ready_ago', ['ago' => $ago($repair->ready_at)]) }}</span>
                                    @else
                                        <span class="mt-0.5 block text-pos-muted"><bdi dir="ltr" class="tabular-nums">{{ Sale::displayTime($repair->received_at) }}</bdi></span>
                                    @endif
                                    @if ($repair->estimatedAmountMinor() !== null)
                                        <span class="mt-0.5 block text-pos-muted">{{ __('pos.repairs.estimate') }}: <bdi dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($repair->estimatedAmountMinor()) }} TRY</bdi></span>
                                    @endif
                                @else
                                    <span class="block text-pos-ink">{{ __('pos.repairs.closed_on') }} <bdi dir="ltr" class="tabular-nums">{{ Sale::displayTime($repair->closed_at) }}</bdi></span>
                                    @if ($repair->closed_at)
                                        <span class="mt-0.5 block text-pos-muted">{{ __('pos.repairs.duration', ['duration' => $repair->received_at->copy()->locale($locale)->diffForHumans($repair->closed_at, CarbonInterface::DIFF_ABSOLUTE, false, 1)]) }}</span>
                                    @endif
                                    <span class="mt-0.5 block">
                                        @if ($feeMinor !== null)
                                            <bdi dir="ltr" class="font-semibold tabular-nums text-pos-ink">{{ LocalizedMoney::format($feeMinor) }} TRY</bdi>
                                            <span class="text-pos-muted">· {{ $repair->payment->method->label() }}</span>
                                        @else
                                            <span class="text-pos-muted">{{ __('pos.repairs.no_fee') }}</span>
                                        @endif
                                    </span>
                                @endif
                            </span>

                            {{-- Status, reference, affordance --}}
                            <span class="flex items-center justify-between gap-3 sm:col-span-3 sm:justify-end">
                                <span class="flex flex-col items-start gap-1 sm:items-end">
                                    <span class="rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $statusClass($repair->status) }}">{{ $repair->status->label() }}</span>
                                    @if ($open)
                                        <span class="text-xs font-medium text-pos-gold">{{ __('pos.repairs.next_action') }}: {{ $repair->status->nextActionLabel() }}</span>
                                    @endif
                                    <bdi dir="ltr" class="text-xs tabular-nums text-pos-muted">{{ $repair->reference }}</bdi>
                                </span>
                                <svg class="h-5 w-5 shrink-0 text-pos-muted transition group-hover:text-pos-ink rtl:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                    <path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd" />
                                </svg>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
            <p class="border-t border-pos-navy-line px-5 py-3 text-xs text-pos-muted">
                {{ __('pos.repairs.showing', ['from' => $repairs->firstItem(), 'to' => $repairs->lastItem(), 'total' => $repairs->total()]) }}
            </p>
        @endif
    </div>

    {{ $repairs->links() }}
</section>
