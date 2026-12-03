<section dir="{{ $textDirection }}" lang="{{ $locale }}" aria-labelledby="repairs-title" class="space-y-4 text-start">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 id="repairs-title" class="text-xl font-semibold text-gray-900">{{ __('pos.repairs.title') }}</h1>
            <p class="text-sm text-gray-600">{{ $open ? __('pos.repairs.help') : __('pos.repairs.help_closed') }}</p>
        </div>
        <a href="{{ route('pos.repairs.create', $store) }}" class="inline-flex min-h-11 items-center rounded-lg bg-blue-600 px-4 text-sm font-semibold text-white hover:bg-blue-700">{{ __('pos.repairs.new') }}</a>
    </div>

    <div role="group" aria-label="{{ __('pos.repairs.title') }}" class="inline-flex rounded-lg bg-white p-1 shadow-sm ring-1 ring-gray-200">
        @foreach (['open' => __('pos.repairs.open'), 'closed' => __('pos.repairs.closed')] as $value => $label)
            <button
                type="button"
                wire:click="$set('tab', '{{ $value }}')"
                aria-pressed="{{ ($open ? 'open' : 'closed') === $value ? 'true' : 'false' }}"
                @class([
                    'inline-flex min-h-11 items-center rounded-md px-4 text-sm font-semibold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600',
                    'bg-blue-600 text-white' => ($open ? 'open' : 'closed') === $value,
                    'text-gray-700 hover:bg-gray-100' => ($open ? 'open' : 'closed') !== $value,
                ])
            >{{ $label }}</button>
        @endforeach
    </div>

    <form wire:submit="applySearch" role="search" class="flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-200">
        <div class="min-w-0 flex-1 basis-60">
            <label for="repairs-search" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.search') }}</label>
            <p id="repairs-search-help" class="mt-0.5 text-xs text-gray-600">{{ __('pos.repairs.search_help') }}</p>
            <input id="repairs-search" type="search" dir="auto" wire:model="search" maxlength="80" autocomplete="off" aria-describedby="repairs-search-help" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
        </div>
        <button type="submit" class="inline-flex min-h-11 items-center rounded-lg bg-blue-600 px-4 text-sm font-semibold text-white hover:bg-blue-700">{{ __('pos.history.apply') }}</button>
        @if ($search !== '')
            <button type="button" wire:click="clearSearch" class="inline-flex min-h-11 items-center rounded-lg px-4 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50">{{ __('pos.history.clear') }}</button>
        @endif
    </form>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-200" wire:loading.class="opacity-60">
        @if ($repairs->isEmpty())
            <p class="px-4 py-8 text-center text-sm text-gray-600">
                @if ($search !== '')
                    {{ $open ? __('pos.repairs.no_matches', ['term' => $search]) : __('pos.repairs.no_closed_matches', ['term' => $search]) }}
                @else
                    {{ $open ? __('pos.repairs.empty') : __('pos.repairs.empty_closed') }}
                @endif
            </p>
        @else
            <ul class="divide-y divide-gray-100">
                @foreach ($repairs as $repair)
                    <li wire:key="repair-{{ $repair->id }}">
                        <a href="{{ route('pos.repairs.show', [$store, $repair]) }}" class="flex min-h-14 flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-gray-50 focus-visible:bg-blue-50 focus-visible:outline-none">
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium text-gray-900">{{ $repair->phone_model }}</span>
                                <span class="mt-0.5 block text-sm text-gray-600">
                                    {{ $repair->customer?->name }}
                                    <bdi dir="ltr" class="ms-1 font-mono">{{ $repair->customer?->maskedPhone() }}</bdi>
                                    @if ($repair->imei)
                                        · <bdi dir="ltr" class="font-mono">{{ $repair->imei }}</bdi>
                                    @endif
                                </span>
                            </span>
                            <bdi dir="ltr" class="font-mono text-sm font-semibold text-gray-900">{{ $repair->reference }}</bdi>
                            <span class="rounded bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-800 ring-1 ring-gray-200">{{ $repair->status->label() }}</span>
                            @if ($open)
                                <span class="text-sm font-semibold text-blue-700">{{ __('pos.repairs.next_action') }}: {{ $repair->status->nextActionLabel() }}</span>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    {{ $repairs->links() }}
</section>
