@php
    use App\Models\Sale;
    use App\Services\Purchasing\LocalizedMoney;
    $primaryButton = 'inline-flex min-h-11 items-center justify-center rounded-lg bg-blue-600 px-4 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-60';
    $secondaryButton = 'inline-flex min-h-11 items-center justify-center rounded-lg px-4 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-60';
    $dangerButton = 'inline-flex min-h-11 items-center justify-center rounded-lg px-4 text-sm font-semibold text-red-800 ring-1 ring-red-200 hover:bg-red-50 disabled:opacity-60';
@endphp

<section dir="{{ $textDirection }}" lang="{{ $locale }}" aria-labelledby="repair-detail-title" class="mx-auto max-w-3xl space-y-4 text-start">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 id="repair-detail-title" class="text-xl font-semibold text-gray-900">
                <bdi dir="ltr" class="font-mono">{{ $repair->reference }}</bdi>
            </h1>
            <p class="text-sm text-gray-600">{{ $repair->phone_model }} · {{ $repair->status->label() }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('pos.repairs.ticket', [$store, $repair]) }}" target="_blank" class="{{ $secondaryButton }}">{{ __('pos.repairs.print_ticket') }}</a>
            <a href="{{ route('pos.repairs', $store) }}" class="{{ $secondaryButton }}">{{ __('pos.repairs.back_to_list') }}</a>
        </div>
    </div>

    @error('revision')
        <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-950 ring-1 ring-amber-200" role="alert">{{ $message }}</p>
    @enderror
    @error('status')
        <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{{ $message }}</p>
    @enderror

    @if ($repair->isOpen())
        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-blue-200">
            <p class="text-sm font-medium text-gray-700">{{ __('pos.repairs.next_action') }}</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" wire:click="advance" wire:loading.attr="disabled" wire:target="advance,returnUnrepaired" class="{{ $primaryButton }} text-base">
                    {{ $repair->status->nextActionLabel() }}
                </button>
                <button type="button" wire:click="returnUnrepaired" wire:confirm="{{ __('pos.repairs.actions.return_unrepaired') }}" wire:loading.attr="disabled" wire:target="advance,returnUnrepaired" class="{{ $dangerButton }}">
                    {{ __('pos.repairs.actions.return_unrepaired') }}
                </button>
            </div>
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        <dl class="space-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-200">
            <div>
                <dt class="text-sm text-gray-600">{{ __('pos.repairs.fields.customer') }}</dt>
                <dd class="font-medium text-gray-900">{{ $repair->customer?->name }} <bdi dir="ltr" class="ms-1 font-mono text-sm text-gray-600">{{ $repair->customer?->maskedPhone() }}</bdi></dd>
            </div>
            <div>
                <dt class="text-sm text-gray-600">{{ __('pos.repairs.fields.phone_model') }}</dt>
                <dd class="font-medium text-gray-900">{{ $repair->phone_model }}</dd>
            </div>
            <div>
                <dt class="text-sm text-gray-600">{{ __('pos.repairs.fields.imei') }}</dt>
                <dd dir="ltr" class="font-mono text-gray-900">{{ $repair->imei ?: '—' }}</dd>
            </div>
            <div>
                <dt class="text-sm text-gray-600">{{ __('pos.repairs.fields.reported_fault') }}</dt>
                <dd class="whitespace-pre-wrap text-gray-900">{{ $repair->reported_fault }}</dd>
            </div>
            <div>
                <dt class="text-sm text-gray-600">{{ __('pos.repairs.fields.physical_condition') }}</dt>
                <dd class="whitespace-pre-wrap text-gray-900">{{ $repair->physical_condition }}</dd>
            </div>
            <div>
                <dt class="text-sm text-gray-600">{{ __('pos.repairs.fields.accessories') }}</dt>
                <dd class="whitespace-pre-wrap text-gray-900">{{ $repair->accessories_received ?: '—' }}</dd>
            </div>
        </dl>

        <div class="space-y-4">
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-200">
                <h2 class="text-sm font-semibold text-gray-900">{{ __('pos.repairs.estimate') }}</h2>
                <p class="mt-1 text-xs text-gray-600">{{ __('pos.repairs.estimate_optional') }}</p>
                @if ($repair->isOpen())
                    <form wire:submit="saveEstimate" class="mt-3 space-y-3">
                        <x-operations.money-input
                            id="repair-estimate"
                            wire:model="estimatedAmount"
                            :label="__('pos.repairs.fields.estimate')"
                            error="estimated_amount"
                            :placeholder="LocalizedMoney::EXAMPLE"
                        />
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveEstimate" class="{{ $secondaryButton }}">{{ __('pos.repairs.save_estimate') }}</button>
                    </form>
                @else
                    <p dir="ltr" class="mt-3 text-lg font-semibold tabular-nums text-gray-900">
                        {{ $repair->estimated_amount === null ? '—' : LocalizedMoney::format($repair->estimatedAmountMinor()).' TRY' }}
                    </p>
                @endif
            </div>

            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-200">
                <h2 class="text-sm font-semibold text-gray-900">{{ __('pos.repairs.timeline') }}</h2>
                <ul class="mt-3 space-y-2 text-sm text-gray-800">
                    <li>{{ __('pos.repairs.received_by', ['name' => $repair->receiver?->name, 'time' => Sale::displayTime($repair->received_at)]) }}</li>
                    @if ($repair->started_at)
                        <li>{{ __('pos.repairs.started_by', ['name' => $repair->starter?->name, 'time' => Sale::displayTime($repair->started_at)]) }}</li>
                    @endif
                    @if ($repair->ready_at)
                        <li>{{ __('pos.repairs.ready_by', ['name' => $repair->readyBy?->name, 'time' => Sale::displayTime($repair->ready_at)]) }}</li>
                    @endif
                    @if ($repair->closed_at)
                        <li>{{ __('pos.repairs.closed_by', ['name' => $repair->closer?->name, 'time' => Sale::displayTime($repair->closed_at)]) }} · {{ $repair->status->label() }}</li>
                    @endif
                </ul>
            </div>
        </div>
    </div>
</section>
