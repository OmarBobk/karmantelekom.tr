@php
    $inputClass = 'block min-h-11 w-full rounded-lg border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500';
    $primaryButton = 'inline-flex min-h-11 items-center justify-center rounded-lg bg-blue-600 px-4 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-60';
    $secondaryButton = 'inline-flex min-h-11 items-center justify-center rounded-lg px-4 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-60';
@endphp

<section dir="{{ $textDirection }}" lang="{{ $locale }}" aria-labelledby="repair-intake-title" class="mx-auto max-w-2xl space-y-4 text-start">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 id="repair-intake-title" class="text-xl font-semibold text-gray-900">{{ __('pos.repairs.intake_title') }}</h1>
            <p class="text-sm text-gray-600">{{ __('pos.repairs.intake_help') }}</p>
        </div>
        <a href="{{ route('pos.repairs', $store) }}" class="{{ $secondaryButton }}">{{ __('pos.repairs.back_to_list') }}</a>
    </div>

    @if ($created)
        <div class="space-y-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-emerald-200" role="status">
            <p class="text-sm font-medium text-emerald-900">{{ __('pos.repairs.reference_ready') }}</p>
            <p dir="ltr" class="break-all font-mono text-3xl font-bold tracking-wide text-gray-900">{{ $created->reference }}</p>
            <div
                class="flex flex-wrap gap-2"
                x-data="{
                    reference: @js($created->reference),
                    copied: false,
                    manual: false,
                    async copy() {
                        this.manual = false;
                        this.copied = false;
                        try {
                            if (! navigator.clipboard || ! window.isSecureContext) {
                                throw new Error('clipboard unavailable');
                            }
                            await navigator.clipboard.writeText(this.reference);
                            this.copied = true;
                            setTimeout(() => this.copied = false, 2000);
                        } catch (e) {
                            this.manual = true;
                            this.$nextTick(() => this.$refs.manual?.focus());
                        }
                    },
                }"
            >
                <button type="button" class="{{ $secondaryButton }}" x-on:click="copy()">
                    <span x-text="copied ? @js(__('pos.repairs.copied_reference')) : @js(__('pos.repairs.copy_reference'))"></span>
                </button>
                <a href="{{ route('pos.repairs.ticket', [$store, $created, 'print' => 1]) }}" target="_blank" class="{{ $primaryButton }}">{{ __('pos.repairs.print_ticket') }}</a>
                <a href="{{ route('pos.repairs.show', [$store, $created]) }}" class="{{ $secondaryButton }}">{{ __('pos.repairs.open_job') }}</a>
                <a href="{{ route('pos.repairs.create', $store) }}" class="{{ $secondaryButton }}">{{ __('pos.repairs.another') }}</a>
                <div x-cloak x-show="manual" class="basis-full">
                    <label for="repair-reference-manual" class="block text-sm font-medium text-amber-900">{{ __('pos.repairs.copy_manual') }}</label>
                    <input
                        id="repair-reference-manual"
                        x-ref="manual"
                        type="text"
                        readonly
                        dir="ltr"
                        :value="reference"
                        x-on:focus="$event.target.select()"
                        class="mt-1 block min-h-11 w-full rounded-lg border-amber-300 bg-amber-50 font-mono text-base font-semibold text-gray-900 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                    >
                </div>
            </div>
        </div>
    @else
        <div class="space-y-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-200">
            @error('form')
                <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{{ $message }}</p>
            @enderror

            @if ($customerId)
                <div class="rounded-lg bg-gray-50 p-3 ring-1 ring-gray-200">
                    <p class="text-sm font-medium text-gray-800">{{ __('pos.repairs.customer_selected') }}</p>
                    <p class="mt-1 font-semibold text-gray-900">{{ $customerName }} <bdi dir="ltr" class="ms-1 font-mono text-sm font-normal text-gray-600">{{ $customerPhone }}</bdi></p>
                    <button type="button" wire:click="clearCustomer" class="mt-2 text-sm font-semibold text-blue-700 hover:underline">{{ __('pos.repairs.change_customer') }}</button>
                </div>
            @else
                <form wire:submit="searchCustomers" role="search" class="space-y-2">
                    <label for="repair-customer-search" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.customer_search') }}</label>
                    <p id="repair-customer-search-help" class="text-xs text-gray-600">{{ __('pos.repairs.customer_search_help') }}</p>
                    <div class="flex flex-wrap gap-2">
                        <input id="repair-customer-search" type="search" dir="auto" maxlength="80" autocomplete="off" wire:model="customerSearch" aria-describedby="repair-customer-search-help" class="{{ $inputClass }} min-w-0 flex-1">
                        <button type="submit" wire:loading.attr="disabled" wire:target="searchCustomers" class="{{ $secondaryButton }}">{{ __('pos.customer.search') }}</button>
                    </div>
                    @error('customer_id')
                        <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                </form>

                @if ($customerSearchedFor !== '')
                    @if ($customerResults === [])
                        <p class="text-sm text-gray-600">{{ __('pos.repairs.no_customer_matches') }}</p>
                    @else
                        <ul class="divide-y divide-gray-100 rounded-lg ring-1 ring-gray-200">
                            @foreach ($customerResults as $result)
                                <li wire:key="repair-customer-{{ $result['id'] }}">
                                    <button type="button" wire:click="selectCustomer({{ $result['id'] }})" class="flex w-full min-h-11 items-center justify-between gap-3 px-3 py-2 text-start hover:bg-gray-50">
                                        <span class="font-medium text-gray-900">{{ $result['name'] }}</span>
                                        <bdi dir="ltr" class="font-mono text-sm text-gray-600">{{ $result['phone'] }}</bdi>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif

                <form wire:submit="createCustomer" class="space-y-3 border-t border-gray-100 pt-4">
                    <div>
                        <label for="repair-customer-name" class="block text-sm font-medium text-gray-800">{{ __('pos.customer.name') }}</label>
                        <input id="repair-customer-name" type="text" dir="auto" maxlength="120" autocomplete="name" wire:model="newCustomerName" @error('customer_name') aria-invalid="true" @enderror class="{{ $inputClass }} mt-1">
                        @error('customer_name')
                            <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="repair-customer-phone" class="block text-sm font-medium text-gray-800">{{ __('pos.customer.phone') }}</label>
                        <input id="repair-customer-phone" type="tel" dir="ltr" maxlength="30" autocomplete="tel" wire:model="newCustomerPhone" @error('customer_phone') aria-invalid="true" @enderror class="{{ $inputClass }} mt-1 font-mono">
                        @error('customer_phone')
                            <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <button type="submit" wire:loading.attr="disabled" wire:target="createCustomer" class="{{ $secondaryButton }}">{{ __('pos.repairs.customer_create') }}</button>
                </form>
            @endif

            <form wire:submit="save" class="space-y-3 border-t border-gray-100 pt-4">
                <div>
                    <label for="repair-phone-model" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.phone_model') }}</label>
                    <input id="repair-phone-model" type="text" dir="auto" maxlength="120" autocomplete="off" wire:model="phoneModel" @error('phone_model') aria-invalid="true" @enderror class="{{ $inputClass }} mt-1">
                    @error('phone_model')
                        <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="repair-imei" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.imei') }}</label>
                    <p id="repair-imei-help" class="text-xs text-gray-600">{{ __('pos.repairs.imei_help') }}</p>
                    <input id="repair-imei" type="text" dir="ltr" maxlength="32" autocomplete="off" inputmode="numeric" wire:model="imei" aria-describedby="repair-imei-help" @error('imei') aria-invalid="true" @enderror class="{{ $inputClass }} mt-1 font-mono">
                    @error('imei')
                        <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="repair-fault" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.reported_fault') }}</label>
                    <textarea id="repair-fault" dir="auto" rows="3" maxlength="1000" wire:model="reportedFault" @error('reported_fault') aria-invalid="true" @enderror class="{{ $inputClass }} mt-1"></textarea>
                    @error('reported_fault')
                        <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="repair-condition" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.physical_condition') }}</label>
                    <textarea id="repair-condition" dir="auto" rows="2" maxlength="500" wire:model="physicalCondition" @error('physical_condition') aria-invalid="true" @enderror class="{{ $inputClass }} mt-1"></textarea>
                    @error('physical_condition')
                        <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="repair-accessories" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.accessories') }}</label>
                    <p id="repair-accessories-help" class="text-xs text-gray-600">{{ __('pos.repairs.accessories_help') }}</p>
                    <textarea id="repair-accessories" dir="auto" rows="2" maxlength="500" wire:model="accessoriesReceived" aria-describedby="repair-accessories-help" @error('accessories_received') aria-invalid="true" @enderror class="{{ $inputClass }} mt-1"></textarea>
                    @error('accessories_received')
                        <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <button type="submit" wire:loading.attr="disabled" wire:target="save" class="{{ $primaryButton }} w-full">
                    <span wire:loading.remove wire:target="save">{{ __('pos.repairs.save_intake') }}</span>
                    <span wire:loading wire:target="save">{{ __('pos.repairs.saving') }}</span>
                </button>
            </form>
        </div>
    @endif
</section>
