@php
    use App\Livewire\Pos\CustomerDirectory;
    use App\Models\Customer;
    use App\Models\Sale;
    $primaryButton = 'inline-flex min-h-11 items-center justify-center rounded-xl bg-pos-gold px-4 text-sm font-semibold text-white shadow-sm hover:bg-pos-gold-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold disabled:opacity-60';
    $secondaryButton = 'inline-flex min-h-11 items-center justify-center rounded-xl bg-white px-4 text-sm font-medium text-pos-ink ring-1 ring-pos-navy-line hover:bg-pos-navy-mid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold disabled:opacity-60';
    $dangerButton = 'inline-flex min-h-11 items-center justify-center rounded-xl bg-white px-4 text-sm font-medium text-red-700 ring-1 ring-red-200 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-600 disabled:opacity-60';
    $inputClass = 'block min-h-11 w-full rounded-xl border-pos-navy-line bg-white text-pos-ink shadow-sm focus:border-pos-gold focus:ring-pos-gold/40';
    $chip = 'inline-flex min-h-10 items-center gap-2 rounded-xl px-3 text-sm font-medium transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold';
    $statuses = ['active' => [__('pos.customer_directory.filter_active'), $totalActive], 'archived' => [__('pos.customer_directory.filter_archived'), $totalArchived]];
    $activeStatus = $archived ? 'archived' : 'active';
@endphp
<section dir="{{ $textDirection }}" lang="{{ $locale }}" aria-labelledby="customer-directory-title" class="space-y-5 text-start">
    <header class="rounded-3xl bg-white px-5 py-5 shadow-sm ring-1 ring-pos-navy-line sm:px-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="min-w-0 max-w-2xl">
                <h1 id="customer-directory-title" class="text-2xl font-semibold text-pos-ink">{{ __('pos.customer_directory.title') }}</h1>
                <p class="mt-1 text-sm text-pos-muted">{{ $isOwner ? __('pos.customer_directory.help_owner') : __('pos.customer_directory.help') }}</p>
            </div>
            <p class="text-end">
                <span class="block text-3xl font-semibold tabular-nums text-pos-ink">{{ $archived ? $totalArchived : $totalActive }}</span>
                <span class="block text-sm text-pos-muted">{{ $archived ? __('pos.customer_directory.total_archived') : __('pos.customer_directory.total_active') }}</span>
            </p>
        </div>

        {{-- Branch counts double as the branch filter. --}}
        <div role="group" aria-label="{{ __('pos.customer_directory.branch_filter') }}" class="mt-5 flex flex-wrap gap-2">
            <button type="button" wire:click="showBranch('')" aria-pressed="{{ $selectedBranch === '' ? 'true' : 'false' }}" @class([$chip, 'bg-pos-ink text-white' => $selectedBranch === '', 'bg-pos-navy-mid text-pos-ink ring-1 ring-pos-navy-line hover:bg-white' => $selectedBranch !== ''])>
                <span>{{ __('pos.customer_directory.all_branches') }}</span>
                <span class="tabular-nums">{{ $branchCounts->sum() }}</span>
            </button>
            @foreach ($stores as $store)
                <button type="button" wire:key="branch-{{ $store->id }}" wire:click="showBranch('{{ $store->id }}')" aria-pressed="{{ $selectedBranch === (string) $store->id ? 'true' : 'false' }}" @class([$chip, 'bg-pos-ink text-white' => $selectedBranch === (string) $store->id, 'bg-pos-navy-mid text-pos-ink ring-1 ring-pos-navy-line hover:bg-white' => $selectedBranch !== (string) $store->id])>
                    <bdi dir="ltr" class="font-mono text-xs opacity-80">{{ $store->code }}</bdi>
                    <span>{{ $store->name }}</span>
                    <span class="tabular-nums">{{ $branchCounts[$store->id] ?? 0 }}</span>
                </button>
            @endforeach
            @if ($branchCounts->has(CustomerDirectory::UNASSIGNED))
                <button type="button" wire:click="showBranch('{{ CustomerDirectory::UNASSIGNED }}')" aria-pressed="{{ $selectedBranch === CustomerDirectory::UNASSIGNED ? 'true' : 'false' }}" @class([$chip, 'bg-pos-ink text-white' => $selectedBranch === CustomerDirectory::UNASSIGNED, 'bg-amber-50 text-amber-950 ring-1 ring-amber-200 hover:bg-white' => $selectedBranch !== CustomerDirectory::UNASSIGNED])>
                    <span>{{ __('pos.customer_directory.no_branch') }}</span>
                    <span class="tabular-nums">{{ $branchCounts[CustomerDirectory::UNASSIGNED] }}</span>
                </button>
            @endif
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <div role="group" aria-label="{{ __('pos.customer_directory.status_filter') }}" class="inline-flex rounded-2xl bg-pos-navy-mid p-1 ring-1 ring-pos-navy-line">
                @foreach ($statuses as $value => [$label, $count])
                    <button
                        type="button"
                        wire:click="showStatus('{{ $value }}')"
                        aria-pressed="{{ $activeStatus === $value ? 'true' : 'false' }}"
                        @class([
                            'inline-flex min-h-10 items-center gap-2 rounded-xl px-4 text-sm font-medium transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold',
                            'bg-white text-pos-ink shadow-sm' => $activeStatus === $value,
                            'text-pos-muted hover:text-pos-ink' => $activeStatus !== $value,
                        ])
                    >
                        <span>{{ $label }}</span>
                        <span @class([
                            'rounded-full px-2 py-0.5 text-xs font-semibold tabular-nums',
                            'bg-pos-gold text-white' => $activeStatus === $value,
                            'bg-white text-pos-muted ring-1 ring-pos-navy-line' => $activeStatus !== $value,
                        ])>{{ $count }}</span>
                    </button>
                @endforeach
            </div>

            <form wire:submit="applySearch" role="search" class="flex min-w-0 flex-1 basis-72 gap-2">
                <label for="customer-directory-search" class="sr-only">{{ __('pos.customer_directory.search') }}</label>
                <div class="relative min-w-0 flex-1">
                    <svg class="pointer-events-none absolute inset-y-0 start-3 my-auto h-4 w-4 text-pos-muted" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 3.358 9.857l3.143 3.143a.75.75 0 1 0 1.06-1.06l-3.142-3.144A5.5 5.5 0 0 0 9 3.5ZM5 9a4 4 0 1 1 8 0 4 4 0 0 1-8 0Z" clip-rule="evenodd" />
                    </svg>
                    <input
                        id="customer-directory-search"
                        type="search"
                        dir="auto"
                        wire:model="search"
                        maxlength="80"
                        autocomplete="off"
                        enterkeyhint="search"
                        placeholder="{{ __('pos.customer_directory.search_placeholder') }}"
                        class="{{ $inputClass }} ps-9 placeholder:text-pos-muted"
                    >
                </div>
                <button type="submit" class="{{ $secondaryButton }}">{{ __('pos.history.apply') }}</button>
                @if ($search !== '')
                    <button type="button" wire:click="clearSearch" class="{{ $secondaryButton }}">{{ __('pos.history.clear') }}</button>
                @endif
            </form>
        </div>
    </header>

    @error('status')
        @if ($editingId === null)
            <p class="rounded-2xl bg-red-50 px-4 py-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">{{ $message }}</p>
        @endif
    @enderror

    <div class="overflow-hidden rounded-3xl bg-white shadow-sm ring-1 ring-pos-navy-line" wire:loading.class="opacity-60" wire:target="showStatus,showBranch,applySearch,clearSearch,gotoPage,nextPage,previousPage">
        @if ($customers->isEmpty())
            <div class="px-5 py-12 text-center text-sm text-pos-muted">
                @if ($search !== '')
                    <p>{{ __('pos.customer_directory.no_matches', ['term' => $search]) }}</p>
                    <button type="button" wire:click="clearSearch" class="{{ $secondaryButton }} mt-3">{{ __('pos.history.clear') }}</button>
                @else
                    <p>{{ $archived ? __('pos.customer_directory.empty_archived') : __('pos.customer_directory.empty') }}</p>
                @endif
            </div>
        @else
            <ul class="divide-y divide-pos-navy-line">
                @foreach ($customers as $customer)
                    @php
                        $canEdit = ! $customer->isArchived() && $customer->store_id !== null && in_array($customer->store_id, $storeIds, true);
                        $canArchive = $isOwner && $canEdit;
                        $canRestore = $isOwner && $customer->isArchived() && $customer->store_id !== null && in_array($customer->store_id, $storeIds, true);
                        $editing = $editingId === $customer->id;
                    @endphp
                    <li wire:key="customer-{{ $customer->id }}" class="px-5 py-4">
                        <div class="grid gap-x-6 gap-y-2 sm:grid-cols-12 sm:items-center">
                            <div class="min-w-0 sm:col-span-4">
                                <p class="truncate font-semibold text-pos-ink">{{ $customer->name }}</p>
                                @if ($customer->phone)
                                    <p class="mt-0.5 text-sm text-pos-ink/80"><bdi dir="ltr" class="font-mono tabular-nums">{{ $customer->phone }}</bdi></p>
                                @else
                                    <p class="mt-0.5 text-sm text-pos-muted">{{ __('pos.customer_directory.no_phone') }}</p>
                                @endif
                            </div>

                            <div class="min-w-0 text-sm sm:col-span-5">
                                <p>
                                    @if ($customer->store)
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-pos-navy-mid px-2.5 py-1 text-xs font-medium text-pos-ink ring-1 ring-pos-navy-line">
                                            <bdi dir="ltr" class="font-mono">{{ $customer->store->code }}</bdi>
                                            <span>{{ $customer->store->name }}</span>
                                        </span>
                                    @else
                                        <span class="inline-flex rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-950 ring-1 ring-amber-200">{{ __('pos.customer_directory.no_branch') }}</span>
                                        <span class="ms-1 text-xs text-pos-muted">{{ __('pos.customer_directory.read_only') }}</span>
                                    @endif
                                    @if ($customer->isArchived())
                                        <span class="ms-1 inline-flex rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-800 ring-1 ring-slate-200">{{ __('pos.customer_directory.archived_badge') }}</span>
                                    @endif
                                </p>
                                <p class="mt-1 text-pos-muted">
                                    {{ __('pos.customer_directory.registered_by', ['name' => $customer->creator?->name ?? __('pos.customer_directory.unknown')]) }}
                                    <span aria-hidden="true">·</span>
                                    @if ($customer->created_at)
                                        <bdi dir="ltr" class="tabular-nums">{{ Sale::displayTime($customer->created_at) }}</bdi>
                                    @else
                                        <span>{{ __('pos.customer_directory.unknown_time') }}</span>
                                    @endif
                                </p>
                            </div>

                            <div class="flex flex-wrap gap-2 sm:col-span-3 sm:justify-end">
                                @if ($canEdit && ! $editing)
                                    <button type="button" wire:click="startEdit({{ $customer->id }})" wire:loading.attr="disabled" wire:target="startEdit({{ $customer->id }})" class="{{ $secondaryButton }}" aria-label="{{ __('pos.customer_directory.edit_named', ['name' => $customer->name]) }}">{{ __('pos.customer_directory.edit') }}</button>
                                @endif
                                @if ($canArchive && ! $editing)
                                    <button type="button" wire:click="archive({{ $customer->id }})" wire:confirm="{{ __('pos.customer_directory.archive_confirm', ['name' => $customer->name]) }}" wire:loading.attr="disabled" wire:target="archive({{ $customer->id }})" class="{{ $dangerButton }}">{{ __('pos.customer_directory.archive') }}</button>
                                @endif
                                @if ($canRestore)
                                    <button type="button" wire:click="restore({{ $customer->id }})" wire:loading.attr="disabled" wire:target="restore({{ $customer->id }})" class="{{ $primaryButton }}">{{ __('pos.customer_directory.restore') }}</button>
                                @endif
                            </div>
                        </div>

                        @if ($editing)
                            <form wire:submit="saveEdit" class="mt-4 grid gap-3 rounded-2xl bg-pos-navy-mid p-4 ring-1 ring-pos-navy-line sm:grid-cols-2" x-data x-init="$nextTick(() => $refs.name.focus())" x-on:keydown.escape="$wire.cancelEdit()">
                                <div>
                                    <label for="customer-edit-name" class="block text-sm font-medium text-pos-ink">{{ __('pos.customer.name') }}</label>
                                    <input id="customer-edit-name" x-ref="name" type="text" dir="auto" autocomplete="off" maxlength="{{ Customer::MAX_NAME_LENGTH }}" wire:model="editName" @error('name') aria-invalid="true" aria-describedby="customer-edit-name-error" @enderror class="{{ $inputClass }} mt-1">
                                    @error('name') <p id="customer-edit-name-error" class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="customer-edit-phone" class="block text-sm font-medium text-pos-ink">{{ __('pos.customer.phone') }}</label>
                                    <input id="customer-edit-phone" type="tel" dir="ltr" inputmode="tel" autocomplete="off" maxlength="{{ Customer::MAX_PHONE_LENGTH }}" placeholder="0532 123 45 67" wire:model="editPhone" @error('phone') aria-invalid="true" aria-describedby="customer-edit-phone-error" @enderror class="{{ $inputClass }} mt-1 text-start font-mono">
                                    @error('phone') <p id="customer-edit-phone-error" class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                </div>
                                @error('status') <p class="text-sm text-red-700 sm:col-span-2" role="alert">{{ $message }}</p> @enderror
                                <div class="flex flex-wrap gap-2 sm:col-span-2">
                                    <button type="submit" wire:loading.attr="disabled" wire:target="saveEdit" class="{{ $primaryButton }}">
                                        <span wire:loading.remove wire:target="saveEdit">{{ __('pos.customer_directory.save') }}</span>
                                        <span wire:loading wire:target="saveEdit">{{ __('pos.customer_directory.saving') }}</span>
                                    </button>
                                    <button type="button" wire:click="cancelEdit" wire:loading.attr="disabled" wire:target="saveEdit" class="{{ $secondaryButton }}">{{ __('pos.customer_directory.cancel') }}</button>
                                </div>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
            <p class="border-t border-pos-navy-line px-5 py-3 text-xs text-pos-muted">
                {{ __('pos.customer_directory.showing', ['from' => $customers->firstItem(), 'to' => $customers->lastItem(), 'total' => $customers->total()]) }}
            </p>
        @endif
    </div>

    {{ $customers->links() }}
</section>
