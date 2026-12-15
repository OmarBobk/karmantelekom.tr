@php
    use App\Enums\CustomerRepairPaymentMethod;
    use App\Enums\CustomerRepairStatus;
    use App\Models\Sale;
    use App\Services\Purchasing\LocalizedMoney;
    $inputClass = 'block min-h-11 w-full rounded-lg border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500';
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
    @error('cashbox')
        <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{{ $message }}</p>
    @enderror
    @error('method')
        <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{{ $message }}</p>
    @enderror

    @if ($repair->isOpen() && $repair->status !== CustomerRepairStatus::READY)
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
    @elseif ($repair->status === CustomerRepairStatus::READY)
        <div class="space-y-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-emerald-200">
            <div>
                <h2 class="text-lg font-semibold text-gray-900">{{ __('pos.repairs.collect_title') }}</h2>
                <p class="mt-1 text-sm text-gray-600">{{ __('pos.repairs.collect_help') }}</p>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                <x-operations.money-input
                    id="repair-final-fee"
                    wire:model="finalFee"
                    :label="__('pos.repairs.fields.final_fee')"
                    error="final_fee"
                    :placeholder="LocalizedMoney::EXAMPLE"
                />
                <div>
                    <label for="repair-method" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.method') }}</label>
                    <select id="repair-method" wire:model.live="method" class="{{ $inputClass }} mt-1" @disabled($cashIntake || $repair->hasStartedTerminalPayment() || $repair->cardApproval)">
                        <option value="{{ CustomerRepairPaymentMethod::CASH->value }}">{{ CustomerRepairPaymentMethod::CASH->label() }}</option>
                        <option value="{{ CustomerRepairPaymentMethod::CARD->value }}">{{ CustomerRepairPaymentMethod::CARD->label() }}</option>
                    </select>
                </div>
            </div>

            <p class="text-sm text-gray-800">
                {{ __('pos.repairs.profit') }}:
                @if ($previewProfitMinor === null)
                    <span class="font-medium text-amber-900">{{ __('pos.repairs.profit_unknown') }}</span>
                @else
                    <span dir="ltr" class="font-semibold tabular-nums text-gray-900">{{ LocalizedMoney::format($previewProfitMinor) }} TRY</span>
                @endif
            </p>

            @if ($method === CustomerRepairPaymentMethod::CASH->value)
                @if ($cashIntake)
                    <div
                        wire:key="repair-cash-intake-{{ $cashIntake->id }}"
                        data-cash-intake="{{ $takeCashNow ? 'take' : 'verify' }}"
                        @class([
                            'rounded-lg p-3 text-sm ring-2',
                            'bg-sky-50 text-sky-950 ring-sky-500' => $takeCashNow,
                            'bg-amber-50 text-amber-950 ring-amber-500' => ! $takeCashNow,
                        ])
                        role="status"
                        aria-live="polite"
                    >
                        @if ($takeCashNow)
                            <p class="text-base font-semibold">{{ __('pos.repairs.cash_intake_title', ['amount' => LocalizedMoney::format($cashIntake->amountMinor())]) }}</p>
                            <p class="mt-1">{{ __('pos.repairs.cash_intake_detail') }}</p>
                        @else
                            <p class="text-base font-semibold">{{ __('pos.repairs.cash_intake_verify_title', ['amount' => LocalizedMoney::format($cashIntake->amountMinor())]) }}</p>
                            <p class="mt-1">{{ __('pos.cashbox.intake_verify', ['amount' => LocalizedMoney::format($cashIntake->amountMinor()), 'time' => Sale::displayTime($cashIntake->started_at)]) }}</p>
                        @endif
                        <p class="mt-1 text-xs">{{ __('pos.cashbox.intake_release_hint') }}</p>
                        <button type="button" wire:click="confirmHandover" wire:loading.attr="disabled" wire:target="confirmHandover" class="{{ $primaryButton }} mt-3">
                            {{ __('pos.repairs.confirm_cash_handover') }}
                        </button>
                    </div>
                @elseif ($cashSessionOpen)
                    <div>
                        <button type="button" wire:click="startCashIntake" wire:loading.attr="disabled" wire:target="startCashIntake" class="{{ $primaryButton }}">
                            {{ __('pos.cashbox.take_cash', ['amount' => $finalFee !== '' ? $finalFee : '—']) }}
                        </button>
                        <p class="mt-1 text-xs text-gray-600">{{ __('pos.cashbox.take_cash_help') }}</p>
                    </div>
                @else
                    <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-950 ring-1 ring-amber-300" role="status">
                        {{ __('pos.cashbox.counter_no_session') }}
                    </p>
                @endif
            @else
                @if ($repair->cardApproval)
                    <div class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-950 ring-1 ring-emerald-300" role="status">
                        <p class="font-semibold">{{ __('pos.payment.record_card') }} · <bdi dir="ltr" class="font-mono">{{ $repair->cardApproval->reference }}</bdi></p>
                        <button type="button" wire:click="confirmHandover" wire:loading.attr="disabled" wire:target="confirmHandover" class="{{ $primaryButton }} mt-3">
                            {{ __('pos.repairs.confirm_card_handover') }}
                        </button>
                    </div>
                @elseif ($repair->hasStartedTerminalPayment())
                    @php
                        $pendingPayment = [
                            'amount' => LocalizedMoney::format((int) $repair->terminalPaymentAmountMinor()),
                            'terminal' => $repair->terminalPaymentTerminal?->displayName() ?? '—',
                        ];
                    @endphp
                    <div
                        wire:key="repair-terminal-payment-{{ $repair->terminal_payment_key }}"
                        data-terminal-payment="{{ $chargeNow ? 'charge' : 'verify' }}"
                        @class([
                            'rounded-lg p-3 text-sm ring-2',
                            'bg-sky-50 text-sky-950 ring-sky-500' => $chargeNow,
                            'bg-amber-50 text-amber-950 ring-amber-500' => ! $chargeNow,
                        ])
                        role="status"
                        aria-live="polite"
                    >
                        @if ($chargeNow)
                            <p class="text-base font-semibold">{{ __('pos.payment.terminal_pending_title') }}</p>
                            <p class="mt-1">{{ __('pos.payment.terminal_pending_detail', $pendingPayment) }}</p>
                        @else
                            <p class="text-base font-semibold">{{ __('pos.payment.terminal_verify_title') }}</p>
                            <p class="mt-1">{{ __('pos.payment.terminal_verify_detail', $pendingPayment) }}</p>
                            <p class="mt-1 font-semibold">{{ __('pos.payment.do_not_charge_again') }}</p>
                        @endif
                        <p class="mt-1">{{ __('pos.payment.terminal_pending_help') }}</p>
                        <div class="mt-3">
                            <label for="repair-card-reference" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.card_reference') }}</label>
                            <input id="repair-card-reference" type="text" dir="ltr" autocomplete="off" maxlength="40" wire:model="cardReference" class="{{ $inputClass }} mt-1 font-mono uppercase">
                            @error('card_reference') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <button type="button" wire:click="recordCard" wire:loading.attr="disabled" wire:target="recordCard" class="{{ $primaryButton }} mt-3">
                            {{ __('pos.repairs.record_card') }}
                        </button>
                        @if ($canResolveTerminal)
                            <form wire:submit="resolveTerminalPayment" class="mt-4 space-y-3 border-t border-sky-200/70 pt-4">
                                <div>
                                    <label for="repair-terminal-outcome" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.terminal_outcome') }}</label>
                                    <select id="repair-terminal-outcome" wire:model="terminalOutcome" class="{{ $inputClass }} mt-1">
                                        <option value="">—</option>
                                        @foreach (\App\Enums\TerminalPaymentOutcome::cases() as $outcome)
                                            <option value="{{ $outcome->value }}">{{ __('pos.terminal_outcomes.'.$outcome->value) }}</option>
                                        @endforeach
                                    </select>
                                    @error('terminal_outcome') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="repair-void-reference" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.void_reference') }}</label>
                                    <input id="repair-void-reference" type="text" dir="ltr" maxlength="40" wire:model="voidReference" class="{{ $inputClass }} mt-1 font-mono uppercase">
                                    @error('void_reference') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="repair-void-note" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.void_note') }}</label>
                                    <textarea id="repair-void-note" wire:model="voidNote" rows="3" maxlength="500" class="{{ $inputClass }} mt-1"></textarea>
                                    @error('void_note') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                </div>
                                <button type="submit" wire:loading.attr="disabled" wire:target="resolveTerminalPayment" class="{{ $secondaryButton }}">
                                    {{ __('pos.recovery.resolve_terminal') }}
                                </button>
                            </form>
                        @endif
                    </div>
                @else
                    @if ($terminals->isEmpty())
                        <p class="text-sm text-gray-700">{{ __('pos.payment.no_terminals') }}</p>
                    @else
                        <div>
                            <label for="repair-card-terminal" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.terminal') }}</label>
                            <select id="repair-card-terminal" wire:model="cardTerminalId" class="{{ $inputClass }} mt-1">
                                <option value="">{{ __('pos.payment.choose_terminal') }}</option>
                                @foreach ($terminals as $terminal)
                                    <option value="{{ $terminal->id }}">{{ $terminal->displayName() }}</option>
                                @endforeach
                            </select>
                            @error('card_terminal') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <button type="button" wire:click="startCard" wire:loading.attr="disabled" wire:target="startCard" class="{{ $secondaryButton }}">
                            {{ __('pos.repairs.start_card') }}
                        </button>
                    @endif
                @endif
            @endif

            <button type="button" wire:click="returnUnrepaired" wire:confirm="{{ __('pos.repairs.actions.return_unrepaired') }}" wire:loading.attr="disabled" wire:target="returnUnrepaired" class="{{ $dangerButton }}">
                {{ __('pos.repairs.actions.return_unrepaired') }}
            </button>
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        <dl class="space-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-200">
            <div>
                <dt class="text-sm text-gray-600">{{ __('pos.repairs.fields.customer') }}</dt>
                <dd class="flex flex-wrap items-center gap-x-3 gap-y-1 font-medium text-gray-900">
                    <span data-repair-contact>
                        {{ $repair->contactName() }}
                        <bdi dir="ltr" class="ms-1 font-mono text-sm text-gray-600">{{ $repair->maskedContactPhone() }}</bdi>
                    </span>
                    @if ($repair->isOpen() && ! $editingContact)
                        <button type="button" wire:click="editContact" wire:loading.attr="disabled" wire:target="editContact" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-semibold text-blue-700 hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">
                            {{ __('pos.repairs.edit_contact') }}
                        </button>
                    @endif
                </dd>
                @if ($repair->isOpen() && $editingContact)
                    <form wire:submit="saveContact" class="mt-2 space-y-3 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-200">
                        <div>
                            <label for="repair-contact-name" class="block text-sm font-medium text-gray-800">{{ __('pos.customer.name') }}</label>
                            <input id="repair-contact-name" type="text" dir="auto" autocomplete="off" maxlength="{{ \App\Models\Customer::MAX_NAME_LENGTH }}" wire:model="contactName" class="{{ $inputClass }} mt-1">
                            @error('contact_name') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="repair-contact-phone" class="block text-sm font-medium text-gray-800">{{ __('pos.customer.phone') }}</label>
                            <input id="repair-contact-phone" type="tel" dir="ltr" autocomplete="off" inputmode="tel" maxlength="{{ \App\Models\Customer::MAX_PHONE_LENGTH }}" wire:model="contactPhone" class="{{ $inputClass }} mt-1 text-start" placeholder="{{ $repair->maskedContactPhone() }}">
                            <p class="mt-1 text-xs text-gray-600">{{ __('pos.repairs.edit_contact_help') }}</p>
                            @error('contact_phone') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" wire:loading.attr="disabled" wire:target="saveContact" class="{{ $primaryButton }}">{{ __('pos.repairs.save_contact') }}</button>
                            <button type="button" wire:click="cancelContactEdit" wire:loading.attr="disabled" wire:target="saveContact" class="{{ $secondaryButton }}">{{ __('pos.repairs.cancel_contact') }}</button>
                        </div>
                    </form>
                @endif
            </div>
            @if ($canEditRepairDetails && $editingDetails)
                <form wire:submit="saveRepairDetails" class="space-y-3 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-200">
                    <div>
                        <label for="repair-details-model" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.phone_model') }}</label>
                        <input id="repair-details-model" type="text" dir="auto" autocomplete="off" maxlength="{{ \App\Models\CustomerRepair::MAX_MODEL_LENGTH }}" wire:model="phoneModel" class="{{ $inputClass }} mt-1">
                        @error('phone_model') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="repair-details-imei" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.imei') }}</label>
                        <p id="repair-details-imei-help" class="text-xs text-gray-600">{{ __('pos.repairs.imei_help') }}</p>
                        <input id="repair-details-imei" type="text" dir="ltr" autocomplete="off" inputmode="numeric" maxlength="{{ \App\Models\CustomerRepair::MAX_IMEI_LENGTH }}" wire:model="imei" aria-describedby="repair-details-imei-help" class="{{ $inputClass }} mt-1 font-mono">
                        @error('imei') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="repair-details-fault" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.reported_fault') }}</label>
                        <textarea id="repair-details-fault" dir="auto" rows="3" maxlength="{{ \App\Models\CustomerRepair::MAX_FAULT_LENGTH }}" wire:model="reportedFault" class="{{ $inputClass }} mt-1"></textarea>
                        @error('reported_fault') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="repair-details-condition" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.physical_condition') }}</label>
                        <textarea id="repair-details-condition" dir="auto" rows="2" maxlength="{{ \App\Models\CustomerRepair::MAX_CONDITION_LENGTH }}" wire:model="physicalCondition" class="{{ $inputClass }} mt-1"></textarea>
                        @error('physical_condition') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="repair-details-accessories" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.accessories') }}</label>
                        <p id="repair-details-accessories-help" class="text-xs text-gray-600">{{ __('pos.repairs.accessories_help') }}</p>
                        <textarea id="repair-details-accessories" dir="auto" rows="2" maxlength="{{ \App\Models\CustomerRepair::MAX_ACCESSORIES_LENGTH }}" wire:model="accessoriesReceived" aria-describedby="repair-details-accessories-help" class="{{ $inputClass }} mt-1"></textarea>
                        @error('accessories_received') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <x-operations.money-input
                        id="repair-details-estimate"
                        wire:model="detailsEstimate"
                        :label="__('pos.repairs.fields.estimate')"
                        error="estimated_amount"
                        :placeholder="LocalizedMoney::EXAMPLE"
                    />
                    <div class="flex flex-wrap gap-2">
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveRepairDetails" class="{{ $primaryButton }}">{{ __('pos.repairs.save_details') }}</button>
                        <button type="button" wire:click="cancelRepairDetailsEdit" wire:loading.attr="disabled" wire:target="saveRepairDetails" class="{{ $secondaryButton }}">{{ __('pos.repairs.cancel_details') }}</button>
                    </div>
                </form>
            @else
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <dt class="text-sm font-semibold text-gray-900">{{ __('pos.repairs.device') }}</dt>
                    @if ($canEditRepairDetails)
                        <button type="button" wire:click="editRepairDetails" wire:loading.attr="disabled" wire:target="editRepairDetails" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-semibold text-blue-700 hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">
                            {{ __('pos.repairs.edit_details') }}
                        </button>
                    @endif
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
            @endif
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
                <h2 class="text-sm font-semibold text-gray-900">{{ __('pos.repairs.costs') }}</h2>
                <p class="mt-1 text-xs text-gray-600">{{ $repair->canCompleteDirectCosts() ? __('pos.repairs.complete_costs_help') : __('pos.repairs.costs_help') }}</p>
                @if ($repair->isOpen())
                    <form wire:submit="saveCosts" class="mt-3 space-y-3">
                        <x-operations.money-input
                            id="repair-parts-cost"
                            wire:model="partsCost"
                            :label="__('pos.repairs.fields.parts_cost')"
                            error="parts_cost"
                            :placeholder="LocalizedMoney::EXAMPLE"
                        />
                        <x-operations.money-input
                            id="repair-technician-cost"
                            wire:model="technicianCost"
                            :label="__('pos.repairs.fields.technician_cost')"
                            error="technician_cost"
                            :placeholder="LocalizedMoney::EXAMPLE"
                        />
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveCosts" class="{{ $secondaryButton }}">{{ __('pos.repairs.save_costs') }}</button>
                    </form>
                @elseif ($repair->canCompleteDirectCosts())
                    <form wire:submit="completeCosts" class="mt-3 space-y-3">
                        @if ($repair->parts_cost === null)
                            <div>
                                <x-operations.money-input
                                    id="repair-parts-cost-complete"
                                    wire:model="partsCost"
                                    :label="__('pos.repairs.fields.parts_cost')"
                                    error="parts_cost"
                                    :placeholder="LocalizedMoney::EXAMPLE"
                                />
                                <button type="button" wire:click="markNoPartsCost" class="mt-2 text-sm font-semibold text-blue-700 hover:underline">{{ __('pos.repairs.no_cost') }}</button>
                            </div>
                        @else
                            <div class="flex justify-between gap-3 text-sm">
                                <dt class="text-gray-600">{{ __('pos.repairs.fields.parts_cost') }}</dt>
                                <dd dir="ltr" class="tabular-nums text-gray-900">{{ LocalizedMoney::format($repair->partsCostMinor()) }} TRY</dd>
                            </div>
                        @endif
                        @if ($repair->technician_cost === null)
                            <div>
                                <x-operations.money-input
                                    id="repair-technician-cost-complete"
                                    wire:model="technicianCost"
                                    :label="__('pos.repairs.fields.technician_cost')"
                                    error="technician_cost"
                                    :placeholder="LocalizedMoney::EXAMPLE"
                                />
                                <button type="button" wire:click="markNoTechnicianCost" class="mt-2 text-sm font-semibold text-blue-700 hover:underline">{{ __('pos.repairs.no_cost') }}</button>
                            </div>
                        @else
                            <div class="flex justify-between gap-3 text-sm">
                                <dt class="text-gray-600">{{ __('pos.repairs.fields.technician_cost') }}</dt>
                                <dd dir="ltr" class="tabular-nums text-gray-900">{{ LocalizedMoney::format($repair->technicianCostMinor()) }} TRY</dd>
                            </div>
                        @endif
                        <p class="text-sm text-gray-800">
                            {{ __('pos.repairs.profit') }}:
                            @if ($previewProfitMinor === null)
                                <span class="font-medium text-amber-900">{{ __('pos.repairs.profit_unknown') }}</span>
                            @else
                                <span dir="ltr" class="font-semibold tabular-nums text-gray-900">{{ LocalizedMoney::format($previewProfitMinor) }} TRY</span>
                            @endif
                        </p>
                        @error('status')
                            <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                        @enderror
                        <button type="submit" wire:loading.attr="disabled" wire:target="completeCosts" class="{{ $secondaryButton }}">{{ __('pos.repairs.complete_costs') }}</button>
                    </form>
                @else
                    <dl class="mt-3 space-y-2 text-sm">
                        <div class="flex justify-between gap-3">
                            <dt class="text-gray-600">{{ __('pos.repairs.fields.parts_cost') }}</dt>
                            <dd dir="ltr" class="tabular-nums text-gray-900">{{ $repair->parts_cost === null ? '—' : LocalizedMoney::format($repair->partsCostMinor()).' TRY' }}</dd>
                        </div>
                        <div class="flex justify-between gap-3">
                            <dt class="text-gray-600">{{ __('pos.repairs.fields.technician_cost') }}</dt>
                            <dd dir="ltr" class="tabular-nums text-gray-900">{{ $repair->technician_cost === null ? '—' : LocalizedMoney::format($repair->technicianCostMinor()).' TRY' }}</dd>
                        </div>
                        <div class="flex justify-between gap-3 border-t border-gray-100 pt-2">
                            <dt class="font-medium text-gray-800">{{ __('pos.repairs.profit') }}</dt>
                            <dd class="font-semibold text-gray-900">
                                @if ($repair->directProfitMinor() === null)
                                    {{ __('pos.repairs.profit_unknown') }}
                                @else
                                    <span dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($repair->directProfitMinor()) }} TRY</span>
                                @endif
                            </dd>
                        </div>
                    </dl>
                @endif
            </div>

            @if ($repair->payment)
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-200">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-semibold text-gray-900">{{ __('pos.repairs.payment') }}</h2>
                        @if ($canCorrectSettlement && ! $editingSettlement)
                            <button type="button" wire:click="editSettlement" wire:loading.attr="disabled" wire:target="editSettlement" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-semibold text-blue-700 hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">
                                {{ __('pos.repairs.correct_settlement') }}
                            </button>
                        @endif
                    </div>
                    @if ($canCorrectSettlement && $editingSettlement)
                        <form wire:submit="saveSettlement" class="mt-3 space-y-3 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-200">
                            <p class="text-xs text-gray-600">{{ __('pos.repairs.correct_settlement_help') }}</p>
                            <x-operations.money-input
                                id="repair-settlement-parts"
                                wire:model.live="settlementPartsCost"
                                :label="__('pos.repairs.fields.parts_cost')"
                                error="parts_cost"
                                :placeholder="LocalizedMoney::EXAMPLE"
                            />
                            <x-operations.money-input
                                id="repair-settlement-technician"
                                wire:model.live="settlementTechnicianCost"
                                :label="__('pos.repairs.fields.technician_cost')"
                                error="technician_cost"
                                :placeholder="LocalizedMoney::EXAMPLE"
                            />
                            <x-operations.money-input
                                id="repair-settlement-received"
                                wire:model.live="receivedAmount"
                                :label="__('pos.repairs.fields.received_amount')"
                                error="received_amount"
                                :placeholder="LocalizedMoney::EXAMPLE"
                            />
                            <div>
                                <label for="repair-settlement-reason" class="block text-sm font-medium text-gray-800">{{ __('pos.repairs.fields.correction_reason') }}</label>
                                <textarea id="repair-settlement-reason" dir="auto" rows="2" maxlength="500" wire:model="correctionReason" class="{{ $inputClass }} mt-1"></textarea>
                                @error('correction_reason') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                            </div>
                            <p class="text-sm text-gray-800">
                                {{ __('pos.repairs.profit') }}:
                                @if ($settlementPreviewProfitMinor === null)
                                    <span class="font-medium text-amber-900">{{ __('pos.repairs.profit_unknown') }}</span>
                                @else
                                    <span dir="ltr" class="font-semibold tabular-nums text-gray-900">{{ LocalizedMoney::format($settlementPreviewProfitMinor) }} TRY</span>
                                @endif
                            </p>
                            <div class="flex flex-wrap gap-2">
                                <button type="submit" wire:loading.attr="disabled" wire:target="saveSettlement" class="{{ $primaryButton }}">{{ __('pos.repairs.save_settlement') }}</button>
                                <button type="button" wire:click="cancelSettlementEdit" wire:loading.attr="disabled" wire:target="saveSettlement" class="{{ $secondaryButton }}">{{ __('pos.repairs.cancel_settlement') }}</button>
                            </div>
                        </form>
                    @else
                        <dl class="mt-3 space-y-2 text-sm text-gray-800">
                            <div class="flex justify-between gap-3">
                                <dt>{{ __('pos.repairs.fields.final_fee') }}</dt>
                                <dd dir="ltr" class="font-semibold tabular-nums">{{ LocalizedMoney::format($repair->payment->effectiveAmountMinor()) }} TRY</dd>
                            </div>
                            @if ($repair->payment->latestSettlementCorrection && $repair->payment->latestSettlementCorrection->amountChanged())
                                <div class="flex justify-between gap-3 text-xs text-gray-600">
                                    <dt>{{ __('pos.repairs.original_fee') }}</dt>
                                    <dd dir="ltr" class="tabular-nums">{{ LocalizedMoney::format($repair->payment->amountMinor()) }} TRY</dd>
                                </div>
                            @endif
                            <div class="flex justify-between gap-3">
                                <dt>{{ __('pos.repairs.fields.method') }}</dt>
                                <dd>{{ $repair->payment->method->label() }}</dd>
                            </div>
                            <div>
                                <dt class="text-gray-600">{{ __('pos.repairs.closed_by', ['name' => $repair->payment->receiver?->name, 'time' => Sale::displayTime($repair->payment->received_at)]) }}</dt>
                            </div>
                            @if ($repair->payment->latestSettlementCorrection)
                                <div>
                                    <dt class="text-gray-600">{{ __('pos.repairs.settlement_corrected_by', ['name' => $repair->payment->latestSettlementCorrection->adjuster?->name, 'time' => Sale::displayTime($repair->payment->latestSettlementCorrection->adjusted_at)]) }}</dt>
                                </div>
                            @endif
                        </dl>
                    @endif
                </div>
            @endif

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
