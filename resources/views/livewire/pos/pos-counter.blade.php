@php
    use App\Livewire\Pos\PosCounter;
    use App\Models\Sale;
    use App\Services\Purchasing\LocalizedMoney;
    use App\Services\Purchasing\Money;
    $money = fn (?int $minor) => PosCounter::formatMoney($minor);
    $inputClass = 'block min-h-11 w-full rounded-2xl border-pos-navy-line bg-white text-base text-pos-ink shadow-sm focus:border-pos-gold focus:ring-pos-gold/40';
    $primaryButton = 'inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl bg-pos-gold px-5 text-base font-semibold text-white shadow-sm hover:bg-pos-gold-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold disabled:cursor-not-allowed disabled:opacity-60';
    $accentButton = 'inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl bg-pos-gold px-5 text-base font-semibold text-white shadow-sm hover:bg-pos-gold-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold disabled:cursor-not-allowed disabled:opacity-60';
    $secondaryButton = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-2xl bg-white px-4 text-sm font-medium text-pos-ink shadow-sm ring-1 ring-pos-navy-line hover:bg-pos-navy-mid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold disabled:cursor-not-allowed disabled:opacity-60';
    $railInputClass = 'block min-h-11 w-full rounded-2xl border-pos-navy-line bg-white text-base text-pos-ink shadow-sm placeholder:text-pos-muted focus:border-pos-gold focus:ring-pos-gold/40';
    $railSecondaryButton = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-2xl bg-pos-navy-mid px-4 text-sm font-medium text-pos-ink ring-1 ring-pos-navy-line hover:bg-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold disabled:cursor-not-allowed disabled:opacity-60';
    $panelClass = 'rounded-3xl bg-white shadow-sm ring-1 ring-pos-navy-line';
@endphp

<div
    dir="{{ $textDirection }}"
    lang="{{ $locale }}"
    class="text-start"
    x-data="{
        code: '',
        timer: null,
        pendingScans: 0,
        uncertain: false,
        index: [],
        indexReady: false,
        indexTruncated: false,
        indexError: false,
        suggestions: [],
        suggestionTerm: '',
        suggestionLoading: false,
        suggestionError: false,
        searchGen: 0,
        categoryId: null,
        catalogLimit: 48,
        storeCode: @js($store->code),
        labels: {
            results: @js(__('pos.scan.search_results', ['term' => '__TERM__'])),
            empty: @js(__('pos.scan.no_search_results', ['term' => '__TERM__'])),
            loading: @js(__('pos.scan.search_loading')),
            error: @js(__('pos.scan.search_error')),
            available: @js(__('pos.catalog.available', ['count' => '__COUNT__'])),
            emptyCatalog: @js(__('pos.catalog.empty')),
            emptyFilter: @js(__('pos.catalog.empty_filter')),
            uncategorized: @js(__('pos.catalog.uncategorized')),
            matchedBy: {
                barcode: @js(__('pos.scan.matched_by.barcode')),
                sku: @js(__('pos.scan.matched_by.sku')),
                name: @js(__('pos.scan.matched_by.name')),
            },
        },
        init() {
            $wire.$intercept('finalize', ({ onSend, onFailure, onError, onSuccess }) => {
                onSend(() => { this.uncertain = false; });
                onFailure(() => { this.uncertain = true; });
                onError(({ response, preventDefault }) => {
                    if (response.status === 419 || response.status >= 500) {
                        preventDefault();
                        this.uncertain = true;
                    }
                });
            });
            this.$nextTick(() => {
                this.$refs.code?.focus();
                this.loadIndex();
            });
        },
        label(template, term) {
            return template.replaceAll('__TERM__', term);
        },
        availableLabel(count) {
            return this.labels.available.replaceAll('__COUNT__', String(count));
        },
        normalizeDigits(value) {
            return String(value)
                .replace(/[٠-٩]/g, (digit) => '٠١٢٣٤٥٦٧٨٩'.indexOf(digit))
                .replace(/[۰-۹]/g, (digit) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit));
        },
        async loadIndex() {
            try {
                const payload = await $wire.productIndex();
                this.index = payload.items ?? [];
                this.indexTruncated = !!payload.truncated;
                this.indexReady = true;
                this.indexError = false;
                if (this.code.trim().length >= 2 && this.pendingScans === 0) {
                    this.refreshSuggestions(this.code, ++this.searchGen);
                }
            } catch (e) {
                this.indexError = true;
                this.indexReady = false;
            }
        },
        categories() {
            const map = new Map();
            for (const product of this.index) {
                if (product.category_id == null || ! product.category) {
                    continue;
                }
                map.set(product.category_id, product.category);
            }
            return [...map.entries()]
                .map(([id, name]) => ({ id, name }))
                .sort((a, b) => String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' }));
        },
        stockFor(product) {
            if (! Array.isArray(product.branches)) {
                return 0;
            }
            const branch = product.branches.find((row) => row.code === this.storeCode);
            return branch ? Number(branch.quantity) || 0 : 0;
        },
        matchReason(product, term) {
            const raw = term.trim();
            const normalized = this.normalizeDigits(raw);
            const needle = raw.toLocaleLowerCase();
            const barcode = product.barcode == null ? null : String(product.barcode);
            const sku = product.sku == null ? null : String(product.sku);

            if (barcode !== null && (barcode === raw || barcode === normalized)) {
                return 'barcode';
            }
            if (sku !== null && (sku === raw || sku === normalized)) {
                return 'sku';
            }
            if (String(product.name).toLocaleLowerCase().includes(needle)
                || (product.model && String(product.model).toLocaleLowerCase().includes(needle))) {
                return 'name';
            }
            return null;
        },
        matchLocal(term, limit = 48) {
            const results = [];
            for (const product of this.filterCategory(this.index)) {
                const match = this.matchReason(product, term);
                if (match) {
                    results.push({ ...product, match });
                }
                if (results.length >= limit) {
                    break;
                }
            }
            return results;
        },
        filterCategory(rows) {
            if (this.categoryId == null) {
                return rows;
            }
            return rows.filter((product) => product.category_id === this.categoryId);
        },
        mergeSuggestions(localRows, serverRows) {
            const merged = [];
            const seen = new Set();

            for (const row of [...localRows, ...serverRows]) {
                if (seen.has(row.id)) {
                    continue;
                }
                seen.add(row.id);
                merged.push(row);
                if (merged.length >= this.catalogLimit) {
                    break;
                }
            }

            return merged;
        },
        displayedProducts() {
            const term = this.code.trim();
            if (term.length >= 2 && this.suggestions.length > 0) {
                return this.filterCategory(this.suggestions).slice(0, this.catalogLimit);
            }
            if (! this.indexReady) {
                return [];
            }
            if (term.length >= 1) {
                return this.matchLocal(term, this.catalogLimit);
            }
            return this.filterCategory(this.index).slice(0, this.catalogLimit);
        },
        typed() {
            clearTimeout(this.timer);
            const gen = ++this.searchGen;
            const term = this.code;

            if (term.trim().length < 2) {
                this.suggestions = [];
                this.suggestionTerm = '';
                this.suggestionLoading = false;
                this.suggestionError = false;
                return;
            }

            this.refreshSuggestions(term, gen);
        },
        refreshSuggestions(term, gen) {
            this.suggestionError = false;
            this.suggestionTerm = term;

            if (this.indexReady) {
                this.suggestions = this.matchLocal(term, this.catalogLimit);
                const needsServer = this.suggestions.length === 0 || this.indexTruncated;
                if (! needsServer) {
                    this.suggestionLoading = false;
                    return;
                }
            } else {
                this.suggestions = [];
            }

            this.suggestionLoading = true;
            this.timer = setTimeout(async () => {
                try {
                    const rows = await $wire.suggestProducts(term);
                    if (gen !== this.searchGen || this.pendingScans > 0) {
                        return;
                    }
                    const local = this.indexReady ? this.matchLocal(term, this.catalogLimit) : [];
                    this.suggestions = this.indexTruncated || local.length === 0
                        ? this.mergeSuggestions(local, rows ?? [])
                        : local;
                    this.suggestionTerm = term;
                    this.suggestionLoading = false;
                    this.suggestionError = false;
                } catch (e) {
                    if (gen !== this.searchGen || this.pendingScans > 0) {
                        return;
                    }
                    this.suggestionLoading = false;
                    this.suggestionError = this.suggestions.length === 0;
                }
            }, 350);
        },
        submit() {
            clearTimeout(this.timer);
            this.searchGen++;
            this.suggestions = [];
            this.suggestionTerm = '';
            this.suggestionLoading = false;
            this.suggestionError = false;
            const value = this.code;
            this.code = '';
            if (value.trim() === '') { return; }
            this.pendingScans++;
            $wire.scan(value).finally(() => { this.pendingScans--; });
            this.$refs.code.focus();
        },
        pick(definitionId) {
            clearTimeout(this.timer);
            this.searchGen++;
            this.suggestions = [];
            this.suggestionTerm = '';
            this.suggestionLoading = false;
            this.suggestionError = false;
            this.code = '';
            $wire.selectSuggestion(definitionId);
            this.$nextTick(() => this.$refs.code?.focus());
        },
        async checkStatus() {
            await $wire.checkStatus();
            this.uncertain = false;
        },
    }"
>
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-sm font-medium text-pos-muted">Karman Telekom / {{ __('pos.title') }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-pos-ink sm:text-3xl">{{ __('pos.nav.counter') }}</h1>
            <p class="sr-only">{{ __('pos.counter.title', ['store' => $store->code]) }}</p>
        </div>
        <span class="rounded-full bg-white px-3 py-1.5 text-sm font-medium text-pos-ink shadow-sm ring-1 ring-black/5">
            <bdi dir="ltr" class="font-mono">{{ $store->code }}</bdi>
            <span class="text-pos-muted">·</span>
            {{ $store->name }}
        </span>
    </div>

    <div
        x-show="uncertain"
        x-cloak
        role="alert"
        class="mb-4 rounded-3xl bg-amber-50 p-4 text-amber-950 ring-1 ring-amber-200"
    >
        <p class="text-base font-semibold">{{ __('pos.recovery.uncertain_title') }}</p>
        <p class="mt-1 text-sm">{{ __('pos.recovery.uncertain_help') }}</p>
        <button type="button" x-on:click="checkStatus()" class="{{ $primaryButton }} mt-3 bg-amber-700 hover:bg-amber-800">
            {{ __('pos.recovery.check_status') }}
        </button>
    </div>

    <div class="grid items-start gap-4 lg:grid-cols-12">
        {{-- Browse / search catalog --}}
        <section aria-labelledby="pos-scan-title" class="space-y-4 lg:col-span-7">
            <form role="search" x-on:submit.prevent="submit()" class="{{ $panelClass }} p-4 sm:p-5">
                <label id="pos-scan-title" for="pos-code" class="block text-sm font-semibold text-pos-ink">{{ __('pos.scan.label') }}</label>
                <p id="pos-code-help" class="mt-0.5 text-xs text-pos-muted">{{ __('pos.scan.help') }}</p>
                <fieldset class="mt-2 min-w-0" @disabled(! $cartEditable)>
                    <div class="flex gap-2" wire:ignore>
                        <input
                            x-ref="code"
                            x-model="code"
                            x-on:input="typed()"
                            id="pos-code"
                            type="search"
                            inputmode="search"
                            enterkeyhint="go"
                            maxlength="80"
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                            data-scan
                            aria-describedby="pos-code-help"
                            placeholder="{{ __('pos.scan.placeholder') }}"
                            class="block min-h-12 min-w-0 flex-1 rounded-2xl border-pos-navy-line bg-white text-lg text-pos-ink shadow-sm focus:border-pos-gold focus:ring-pos-gold/40 disabled:bg-pos-navy-mid"
                        >
                        <button type="submit" class="{{ $accentButton }}">{{ __('pos.scan.submit') }}</button>
                    </div>
                </fieldset>

                <div class="mt-3 flex flex-wrap gap-2" x-show="categories().length > 0" x-cloak role="toolbar" aria-label="{{ __('pos.catalog.all') }}">
                    <button
                        type="button"
                        class="inline-flex min-h-10 items-center rounded-full px-3.5 text-sm font-medium transition"
                        x-bind:class="categoryId === null ? 'bg-pos-gold text-white shadow-sm' : 'bg-white text-pos-ink ring-1 ring-pos-navy-line hover:bg-pos-navy-mid'"
                        x-on:click="categoryId = null"
                    >{{ __('pos.catalog.all') }}</button>
                    <template x-for="category in categories()" :key="category.id">
                        <button
                            type="button"
                            class="inline-flex min-h-10 items-center rounded-full px-3.5 text-sm font-medium transition"
                            x-bind:class="categoryId === category.id ? 'bg-pos-gold text-white shadow-sm' : 'bg-white text-pos-ink ring-1 ring-pos-navy-line hover:bg-pos-navy-mid'"
                            x-on:click="categoryId = category.id"
                            x-text="category.name"
                        ></button>
                    </template>
                </div>

                {{-- Catalog stays local until Enter/click; hide while a scan is in flight so a late reply cannot replace it. --}}
                <div class="mt-4" x-show="pendingScans === 0" x-cloak>
                    <div x-show="!indexReady && !indexError" aria-live="polite">
                        <p class="text-sm text-pos-muted" x-text="labels.loading"></p>
                    </div>
                    <div x-show="indexError && displayedProducts().length === 0" role="alert">
                        <p class="text-sm text-red-700" x-text="labels.error"></p>
                    </div>
                    <div x-show="suggestionLoading && displayedProducts().length === 0" aria-live="polite">
                        <p class="text-sm text-pos-muted" x-text="labels.loading"></p>
                    </div>
                    <div x-show="!suggestionLoading && suggestionError && displayedProducts().length === 0" role="alert">
                        <p class="text-sm text-red-700" x-text="labels.error"></p>
                    </div>

                    <div x-show="displayedProducts().length > 0" aria-live="polite">
                        <p class="text-xs font-medium text-pos-muted" x-show="suggestionTerm.trim().length >= 2" x-text="label(labels.results, suggestionTerm)"></p>
                        <ul class="mt-2 grid gap-3 sm:grid-cols-2 xl:grid-cols-3" data-pos-suggestions>
                            <template x-for="item in displayedProducts()" :key="item.id">
                                <li>
                                    <button
                                        type="button"
                                        class="flex min-h-[8.5rem] w-full flex-col justify-between gap-3 rounded-2xl bg-pos-paper/80 px-4 py-3.5 text-start ring-1 ring-pos-navy-line transition hover:bg-white hover:ring-pos-gold/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pos-gold"
                                        x-on:click="pick(item.id)"
                                        @disabled(! $cartEditable)
                                    >
                                        <span class="min-w-0">
                                            <span class="block text-xs text-pos-muted" x-text="item.category || labels.uncategorized"></span>
                                            <span class="mt-1 block text-base font-semibold text-pos-ink">
                                                <span x-text="item.name"></span>
                                                <span class="font-medium text-pos-muted" x-show="item.model"> · <span x-text="item.model"></span></span>
                                            </span>
                                        </span>
                                        <span class="text-xs text-pos-muted" x-text="availableLabel(stockFor(item))"></span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                        <p class="mt-2 text-xs text-pos-muted" x-show="suggestionLoading">{{ __('pos.scan.search_updating') }}</p>
                        <p class="mt-2 text-xs text-pos-muted" x-show="indexTruncated && code.trim().length < 1">{{ __('pos.catalog.truncated') }}</p>
                    </div>

                    <p
                        class="text-sm text-pos-muted"
                        aria-live="polite"
                        x-show="indexReady && !suggestionLoading && !suggestionError && displayedProducts().length === 0 && code.trim().length >= 2"
                        x-text="label(labels.empty, code.trim())"
                    ></p>
                    <p
                        class="text-sm text-pos-muted"
                        aria-live="polite"
                        x-show="indexReady && !suggestionLoading && displayedProducts().length === 0 && code.trim().length < 2"
                        x-text="categoryId === null ? labels.emptyCatalog : labels.emptyFilter"
                    ></p>
                </div>
            </form>
        </section>

        {{-- Invoice rail: cart, payment, completion, recovery --}}
        <section aria-labelledby="pos-cart-title" class="space-y-4 lg:col-span-5">
            <div class="overflow-hidden rounded-3xl bg-pos-navy text-pos-rail-text shadow-sm ring-1 ring-pos-navy-line lg:sticky lg:top-20 lg:max-h-[calc(100dvh-6rem)] lg:overflow-y-auto">
                <div class="flex items-start justify-between gap-3 border-b border-pos-navy-line px-5 py-4">
                    <div>
                        <h2 id="pos-cart-title" class="text-lg font-semibold">{{ __('pos.cart.rail_title') }}</h2>
                        <p class="mt-0.5 text-sm text-pos-rail-muted">
                            <bdi dir="ltr" class="font-mono">{{ $store->code }}</bdi>
                            <span aria-hidden="true">·</span>
                            {{ $store->name }}
                        </p>
                    </div>
                    <span class="rounded-full bg-pos-navy-mid px-2.5 py-1 text-xs font-medium text-pos-rail-muted">
                        {{ __('pos.cart.items_label') }}:
                        <span class="font-semibold tabular-nums text-pos-rail-text">{{ count($cartLines) }}</span>
                    </span>
                </div>

                {{-- Customer belongs with the sale/checkout, not the product browser. --}}
                <div class="border-b border-pos-navy-line px-5 py-3" aria-labelledby="pos-customer-title" role="group">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <p id="pos-customer-title" class="text-xs font-medium text-pos-rail-muted">{{ __('pos.customer.title') }}</p>
                            @if ($selectedCustomer)
                                <p class="mt-0.5 text-sm text-pos-rail-text">
                                    <span class="font-semibold">{{ $selectedCustomer->name }}</span>
                                    <bdi dir="ltr" class="ms-1 font-mono text-xs text-pos-rail-muted">{{ $selectedCustomer->maskedPhone() }}</bdi>
                                </p>
                            @else
                                <p class="mt-0.5 text-sm text-pos-rail-muted">{{ __('pos.customer.walk_in') }}</p>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" wire:click="openCustomer" @disabled(! $cartEditable) aria-haspopup="dialog" class="{{ $railSecondaryButton }}">
                                {{ $selectedCustomer ? __('pos.customer.change') : __('pos.customer.choose') }}
                            </button>
                            @if ($selectedCustomer)
                                <button type="button" wire:click="clearCustomer" @disabled(! $cartEditable) class="{{ $railSecondaryButton }}">{{ __('pos.customer.remove') }}</button>
                            @endif
                        </div>
                    </div>
                    @error('customer')
                        <p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                    @if (($canSellOnCredit && $selectedCustomer) || $creditAmount !== '')
                        <fieldset class="mt-3 min-w-0 border-t border-pos-navy-line pt-3" @disabled(! $cartEditable)>
                            <x-operations.money-input
                                id="pos-credit-amount"
                                wire:model="creditAmount"
                                error="credit_amount"
                                :label="__('pos.credit.label')"
                                placeholder="0"
                            />
                            <p class="mt-1 text-xs text-pos-rail-muted">{{ __('pos.credit.help') }}</p>
                        </fieldset>
                    @endif
                </div>

                @if (! $cartEditable)
                    <p class="border-b border-amber-200 bg-amber-50 px-5 py-2 text-sm text-amber-900">{{ __('pos.errors.attempt_frozen') }}</p>
                @endif

                @if ($reservationId !== null)
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-indigo-200 bg-indigo-50 px-5 py-2 text-sm text-indigo-900" data-testid="reservation-link">
                        <p>{{ __('network.reservation.counter_link', ['number' => $reservationId]) }}</p>
                        @if ($cartEditable)
                            <button type="button" wire:click="unlinkReservation" class="inline-flex min-h-11 items-center rounded-xl px-3 font-semibold text-indigo-900 hover:bg-indigo-100">{{ __('network.reservation.unlink') }}</button>
                        @endif
                    </div>
                @endif

                @if ($storefrontOrderId !== null)
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-emerald-200 bg-emerald-50 px-5 py-2 text-sm text-emerald-900" data-testid="storefront-order-link">
                        <p>{{ __('storefront.orders.counter_link', ['number' => $storefrontOrderNumber ?? $storefrontOrderId]) }}</p>
                        @if ($cartEditable)
                            <button type="button" wire:click="unlinkStorefrontOrder" wire:confirm="{{ __('storefront.orders.unlink_confirm') }}" class="inline-flex min-h-11 items-center rounded-xl px-3 font-semibold text-emerald-900 hover:bg-emerald-100">{{ __('storefront.orders.unlink') }}</button>
                        @endif
                    </div>
                @endif

                @error('cart')
                    <p class="px-5 pt-3 text-sm text-red-700" role="alert">{{ $message }}</p>
                @enderror
                @error('reservation')
                    <p class="px-5 pt-3 text-sm text-red-700" role="alert">{{ $message }}</p>
                @enderror
                @error('storefront_order')
                    <p class="px-5 pt-3 text-sm text-red-700" role="alert">{{ $message }}</p>
                @enderror

                @if ($step !== 'done')
                    @if ($cartLines === [])
                        <p class="px-5 py-10 text-center text-sm text-pos-rail-muted">{{ __('pos.cart.empty') }}</p>
                    @else
                        <ul class="divide-y divide-pos-navy-line">
                            @foreach ($cartLines as $line)
                                <li wire:key="cart-{{ $line['key'] }}" class="px-5 py-3">
                                    <div class="flex flex-wrap items-start gap-3">
                                        <div class="min-w-0 flex-1">
                                            <p class="font-semibold text-pos-rail-text">{{ $line['name'] }}@if ($line['model']) <span class="font-normal text-pos-rail-muted">· {{ $line['model'] }}</span>@endif</p>
                                            @if ($line['identifier'])
                                                <p class="mt-0.5 text-sm text-pos-rail-muted">
                                                    <bdi dir="ltr" class="font-mono">{{ $line['identifier'] }}</bdi>
                                                    @if ($line['condition'])
                                                        · {{ __('inventory.conditions.'.$line['condition']) }}
                                                    @endif
                                                </p>
                                            @endif
                                            <p class="mt-0.5 text-sm text-pos-rail-muted">
                                                @if ($line['list_price'] === null)
                                                    <span class="rounded-lg bg-red-50 px-1.5 py-0.5 text-xs font-medium text-red-800 ring-1 ring-red-200">{{ __('pos.cart.not_priced') }}</span>
                                                @elseif ($line['adjusted_price'] !== '' && $line['unit_price'] < $line['list_price'])
                                                    <s class="text-pos-muted" dir="ltr">{{ $money($line['list_price']) }}</s>
                                                    <span dir="ltr" class="font-semibold text-pos-gold">{{ $money($line['unit_price']) }}</span>
                                                    <span class="rounded-lg bg-emerald-50 px-1.5 py-0.5 text-xs font-medium text-emerald-800 ring-1 ring-emerald-200">{{ __('pos.cart.discount_each', ['amount' => $money($line['list_price'] - $line['unit_price'])]) }}</span>
                                                    <span class="text-xs text-pos-rail-muted">· {{ $line['adjustment_reason'] }}</span>
                                                @else
                                                    <span dir="ltr">{{ $money($line['unit_price']) }}</span>
                                                @endif
                                            </p>
                                            @foreach (['item', 'quantity', 'price', 'adjusted_price', 'adjustment_reason'] as $field)
                                                @error('lines.'.$line['key'].'.'.$field)
                                                    <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p>
                                                @enderror
                                            @endforeach
                                        </div>

                                        <div class="flex items-center gap-2">
                                            @if ($line['unit_id'] === null)
                                                <div class="flex items-center rounded-xl bg-pos-navy-mid ring-1 ring-pos-navy-line" role="group" aria-label="{{ __('pos.cart.quantity_for', ['name' => $line['name']]) }}">
                                                    <button type="button" wire:click="setQuantity('{{ $line['key'] }}', {{ $line['quantity'] - 1 }})" @disabled(! $cartEditable) class="inline-flex min-h-11 min-w-11 items-center justify-center text-lg text-pos-rail-text hover:bg-pos-navy-mid disabled:opacity-50" aria-label="{{ __('pos.cart.decrease') }}">−</button>
                                                    <span class="min-w-8 text-center font-semibold tabular-nums" aria-live="polite">{{ $line['quantity'] }}</span>
                                                    <button type="button" wire:click="setQuantity('{{ $line['key'] }}', {{ $line['quantity'] + 1 }})" @disabled(! $cartEditable) class="inline-flex min-h-11 min-w-11 items-center justify-center text-lg text-pos-rail-text hover:bg-pos-navy-mid disabled:opacity-50" aria-label="{{ __('pos.cart.increase') }}">+</button>
                                                </div>
                                            @endif
                                            <span dir="ltr" class="min-w-20 text-end font-semibold tabular-nums text-pos-rail-text">{{ $money($line['line_total']) }}</span>
                                        </div>
                                    </div>

                                    <div class="mt-2 flex flex-wrap gap-2">
                                        @if ($canDiscount && $line['list_price'] !== null)
                                            <button type="button" wire:click="openDiscount('{{ $line['key'] }}')" @disabled(! $cartEditable) aria-haspopup="dialog" class="{{ $railSecondaryButton }}">{{ __('pos.cart.discount') }}</button>
                                        @endif
                                        @if ($line['adjusted_price'] !== '')
                                            <button type="button" wire:click="removeDiscount('{{ $line['key'] }}')" @disabled(! $cartEditable) class="{{ $railSecondaryButton }}">{{ __('pos.cart.remove_discount') }}</button>
                                        @endif
                                        <button type="button" wire:click="removeLine('{{ $line['key'] }}')" @disabled(! $cartEditable) class="{{ $railSecondaryButton }} text-red-700">{{ __('pos.cart.remove') }}</button>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <div class="border-t border-pos-navy-line px-5 py-4">
                        <div class="flex items-end justify-between gap-3">
                            <div>
                                <p class="text-xs font-medium text-pos-rail-muted">{{ __('pos.cart.estimated_total') }}</p>
                                <p dir="ltr" class="mt-1 text-2xl font-semibold tabular-nums text-pos-gold">{{ $money($cartTotal) }} <span class="text-lg font-semibold">TRY</span></p>
                            </div>
                            <p class="text-sm text-pos-rail-muted">{{ trans_choice('pos.cart.count', count($cartLines), ['count' => count($cartLines)]) }}</p>
                        </div>
                        @if ($step === 'cart')
                            <button type="button" wire:click="review" wire:loading.attr="disabled" wire:target="review" class="{{ $accentButton }} mt-4 w-full">
                                <span wire:loading.remove wire:target="review">{{ __('pos.cart.review') }}</span>
                                <span wire:loading wire:target="review">{{ __('pos.cart.reviewing') }}</span>
                            </button>
                        @endif
                    </div>
                @endif

            @if ($step === 'done' && $lastSale)
                <div class="border-t border-pos-navy-line p-5" role="status">
                    <h2 id="pos-payment-title" class="text-lg font-semibold text-emerald-700">{{ __('pos.done.title') }}</h2>
                    <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                        <dt class="text-pos-rail-muted">{{ __('pos.fields.sale_number') }}</dt>
                        <dd dir="ltr" class="text-start font-mono font-semibold text-pos-rail-text">{{ $lastSale->number }}</dd>
                        <dt class="text-pos-rail-muted">{{ __('pos.fields.total') }}</dt>
                        <dd dir="ltr" class="text-start font-semibold tabular-nums text-pos-gold">{{ $money($lastSale->totalMinor()) }} TRY</dd>
                        @if ($lastSale->creditMinor() > 0)
                            <dt class="text-pos-rail-muted">{{ __('pos.fields.amount_paid') }}</dt>
                            <dd dir="ltr" class="text-start tabular-nums text-pos-rail-text">{{ $money($lastSale->paidMinor()) }} TRY</dd>
                            <dt class="font-semibold text-amber-800">{{ __('pos.fields.credit') }}</dt>
                            <dd dir="ltr" class="text-start font-semibold tabular-nums text-amber-800">{{ $money($lastSale->creditMinor()) }} TRY</dd>
                        @endif
                        @if ($lastSale->cash_tendered !== null)
                            <dt class="text-pos-rail-muted">{{ __('pos.fields.change') }}</dt>
                            <dd dir="ltr" class="text-start text-2xl font-semibold tabular-nums text-pos-gold">{{ $money(Money::fromDecimal($lastSale->change_given)) }} TRY</dd>
                        @endif
                    </dl>
                    <div class="mt-4 flex flex-wrap gap-2">
                        <a href="{{ route('pos.sales.show', [$store, $lastSale]) }}?print=1" target="_blank" rel="noopener" class="{{ $accentButton }}">{{ __('pos.done.print') }}</a>
                        <button type="button" wire:click="newSale" class="{{ $railSecondaryButton }} min-h-12">{{ __('pos.done.new_sale') }}</button>
                    </div>
                </div>
            @elseif ($step === 'payment' && $attempt && $payment)
                <div class="border-t border-pos-navy-line">
                    <div class="flex items-center justify-between gap-3 border-b border-pos-navy-line px-5 py-3">
                        <h2 id="pos-payment-title" class="text-base font-semibold text-pos-rail-text">{{ __('pos.payment.title') }}</h2>
                        <span class="font-mono text-xs text-pos-rail-muted" dir="ltr">#{{ Str::limit($attempt->key, 8, '') }} · r{{ $attempt->revision }}</span>
                    </div>

                    <div class="space-y-4 p-5">
                        @error('attempt')
                            <p class="rounded-2xl bg-red-50 px-3 py-2 text-sm text-red-800 ring-1 ring-red-200" role="alert">{{ $message }}</p>
                        @enderror

                        @if ($attempt->failure_message)
                            <div class="rounded-2xl bg-red-50 px-3 py-2 text-sm text-red-900 ring-1 ring-red-200" role="alert">
                                <p class="font-semibold">{{ __('pos.payment.not_completed') }}</p>
                                <p>{{ $attempt->failure_message }}</p>
                                @if ($attempt->cardApproval)
                                    <p class="mt-2 font-semibold">{{ __('pos.payment.failed_with_card', ['reference' => $attempt->cardApproval->reference]) }}</p>
                                @endif
                            </div>
                        @endif

                        @if ($attempt->cardApproval)
                            <div class="rounded-2xl bg-amber-50 px-3 py-3 text-sm text-amber-950 ring-1 ring-amber-200" role="status">
                                <p class="font-semibold">{{ __('pos.payment.card_approved_title') }}</p>
                                <p class="mt-1">{{ __('pos.payment.card_approved_detail', [
                                    'amount' => $money($attempt->cardApproval->amountMinor()),
                                    'terminal' => $attempt->cardApproval->terminal?->displayName(),
                                    'reference' => $attempt->cardApproval->reference,
                                ]) }}</p>
                                <p class="mt-1 font-semibold">{{ __('pos.payment.do_not_charge_again') }}</p>
                            </div>
                        @endif

                        <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
                            <dt class="text-pos-rail-muted">{{ __('pos.customer.title') }}</dt>
                            <dd class="text-end text-pos-rail-text">
                                @if ($attempt->customer)
                                    {{ $attempt->customer->name }} <bdi dir="ltr" class="font-mono text-pos-rail-muted">{{ $attempt->customer->maskedPhone() }}</bdi>
                                @else
                                    {{ __('pos.customer.walk_in') }}
                                @endif
                            </dd>
                            <dt class="text-pos-rail-muted">{{ __('pos.fields.subtotal') }}</dt>
                            <dd dir="ltr" class="text-end tabular-nums text-pos-rail-text">{{ $money($attempt->subtotalMinor()) }}</dd>
                            @if ($attempt->discountTotalMinor() > 0)
                                <dt class="text-pos-rail-muted">{{ __('pos.fields.discount') }}</dt>
                                <dd dir="ltr" class="text-end tabular-nums text-pos-rail-text">-{{ $money($attempt->discountTotalMinor()) }}</dd>
                            @endif
                            <dt class="font-semibold text-pos-rail-text">{{ __('pos.fields.total') }}</dt>
                            <dd dir="ltr" class="text-end text-xl font-semibold tabular-nums text-pos-gold">{{ $money($payment['total']) }} TRY</dd>
                            @if ($payment['credit'] > 0)
                                <dt class="font-semibold text-amber-800">{{ __('pos.fields.credit') }}</dt>
                                <dd dir="ltr" class="text-end font-semibold tabular-nums text-amber-800">{{ $money($payment['credit']) }}</dd>
                                <dt class="text-pos-rail-muted">{{ __('pos.fields.to_pay_now') }}</dt>
                                <dd dir="ltr" class="text-end tabular-nums text-pos-rail-text">{{ $money($payment['payable']) }}</dd>
                            @endif
                            @if ($payment['card'] > 0)
                                <dt class="text-pos-rail-muted">{{ __('pos.fields.card') }}</dt>
                                <dd dir="ltr" class="text-end tabular-nums text-pos-rail-text">{{ $money($payment['card']) }}</dd>
                            @endif
                            <dt class="font-semibold text-pos-rail-text">{{ __('pos.fields.cash_due') }}</dt>
                            <dd dir="ltr" class="text-end text-lg font-semibold tabular-nums text-pos-rail-text">{{ $money($payment['cash_due']) }}</dd>
                        </dl>

                        @if ($terminalPending)
                            @php
                                $pendingPayment = [
                                    'amount' => $money($attempt->terminalPaymentAmountMinor()),
                                    'terminal' => $attempt->terminalPaymentTerminal?->displayName(),
                                ];
                            @endphp
                            <div
                                wire:key="terminal-payment-{{ $attempt->terminal_payment_key }}"
                                data-terminal-payment="{{ $chargeNow ? 'charge' : 'verify' }}"
                                @class([
                                    'rounded-2xl p-3 text-sm ring-1',
                                    'bg-sky-50 text-sky-950 ring-sky-200' => $chargeNow,
                                    'bg-amber-50 text-amber-950 ring-amber-200' => ! $chargeNow,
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
                                    <label for="pos-card-reference" class="block text-sm font-medium text-pos-rail-text">{{ __('pos.fields.card_reference') }}</label>
                                    <input id="pos-card-reference" type="text" dir="ltr" autocomplete="off" maxlength="40" wire:model="cardReference" class="{{ $railInputClass }} mt-1 font-mono uppercase">
                                    @error('card_reference') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                    @error('card_terminal') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                    @error('card_amount') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                </div>
                                <button type="button" wire:click="recordCardApproval" wire:loading.attr="disabled" wire:target="recordCardApproval" class="{{ $accentButton }} mt-3 w-full">{{ __('pos.payment.record_card') }}</button>
                            </div>
                        @elseif (! $attempt->cardApproval && ! $cashIntake && $payment['payable'] > 0)
                            <fieldset class="rounded-2xl p-3 ring-1 ring-pos-navy-line">
                                <legend class="px-1 text-sm font-semibold text-pos-rail-text">{{ __('pos.payment.card_title') }}</legend>
                                <p class="text-xs text-pos-rail-muted">{{ __('pos.payment.card_help') }}</p>
                                @if ($terminals->isEmpty())
                                    <p class="mt-2 text-sm text-pos-rail-muted">{{ __('pos.payment.no_terminals') }}</p>
                                @else
                                    <form wire:submit="startTerminalPayment">
                                        <div class="mt-2 space-y-3">
                                            <div>
                                                <label for="pos-card-terminal" class="block text-sm font-medium text-pos-rail-text">{{ __('pos.fields.terminal') }}</label>
                                                <select id="pos-card-terminal" wire:model="cardTerminalId" class="{{ $railInputClass }} mt-1">
                                                    <option value="">{{ __('pos.payment.choose_terminal') }}</option>
                                                    @foreach ($terminals as $terminal)
                                                        <option value="{{ $terminal->id }}">{{ $terminal->displayName() }}</option>
                                                    @endforeach
                                                </select>
                                                @error('card_terminal') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                                            </div>
                                            <x-operations.money-input
                                                id="pos-card-amount"
                                                wire:model="cardAmount"
                                                error="card_amount"
                                                :label="__('pos.fields.card_charge_amount')"
                                                :placeholder="LocalizedMoney::input($payment['payable'])"
                                                label-class="block text-sm font-medium text-pos-rail-text"
                                            />
                                        </div>
                                        <button type="submit" wire:loading.attr="disabled" wire:target="startTerminalPayment" class="{{ $railSecondaryButton }} mt-3 w-full">{{ __('pos.payment.start_card') }}</button>
                                    </form>
                                @endif
                            </fieldset>
                        @endif

                        @error('cashbox')
                            <p class="rounded-2xl bg-red-50 px-3 py-2 text-sm text-red-800 ring-1 ring-red-200" role="alert">{{ $message }}</p>
                        @enderror

                        @unless ($terminalPending)
                        @if ($payment['cash_due'] > 0 && $cashTracked && ! $cashIntake)
                            @if ($cashSessionOpen)
                                <div>
                                    <button type="button" wire:click="startCashIntake" wire:loading.attr="disabled" wire:target="startCashIntake" class="{{ $accentButton }} w-full">{{ __('pos.cashbox.take_cash', ['amount' => $money($payment['cash_due'])]) }}</button>
                                    <p class="mt-1 text-xs text-pos-rail-muted">{{ __('pos.cashbox.take_cash_help') }}</p>
                                </div>
                            @else
                                <p class="rounded-2xl bg-amber-50 px-3 py-2 text-sm text-amber-950 ring-1 ring-amber-300" role="status">{{ __('pos.cashbox.counter_no_session') }}</p>
                            @endif
                        @else
                            @if ($cashIntake)
                                <div
                                    wire:key="cash-intake-{{ $cashIntake->id }}"
                                    data-cash-intake="{{ $takeCashNow ? 'take' : 'verify' }}"
                                    @class([
                                        'rounded-2xl p-3 text-sm ring-1',
                                        'bg-sky-50 text-sky-950 ring-sky-200' => $takeCashNow,
                                        'bg-amber-50 text-amber-950 ring-amber-200' => ! $takeCashNow,
                                    ])
                                    role="status"
                                    aria-live="polite"
                                >
                                    <p class="text-base font-semibold">{{ __('pos.cashbox.intake_title', ['amount' => $money($cashIntake->amountMinor())]) }}</p>
                                    <p class="mt-1">{{ $takeCashNow
                                        ? __('pos.cashbox.intake_detail')
                                        : __('pos.cashbox.intake_verify', ['amount' => $money($cashIntake->amountMinor()), 'time' => Sale::displayTime($cashIntake->started_at)]) }}</p>
                                    <p class="mt-1 text-xs">{{ __('pos.cashbox.intake_release_hint') }}</p>
                                </div>
                            @endif
                            <form wire:submit="finalize" class="space-y-4">
                                @if ($payment['cash_due'] > 0)
                                    {{-- The change preview is presentation only; finalize checks the tendered cash on the server. --}}
                                    <div x-data="{
                                        due: @js($payment['cash_due']),
                                        get change() {
                                            const tendered = $tryMoney.toMinor($wire.cashTendered);
                                            return tendered === null || tendered < this.due ? null : tendered - this.due;
                                        },
                                    }">
                                        <x-operations.money-input
                                            id="pos-cash-tendered"
                                            wire:model="cashTendered"
                                            error="cash_tendered"
                                            :label="__('pos.fields.cash_tendered')"
                                            label-class="block text-sm font-semibold text-pos-rail-text"
                                            input-class="text-lg"
                                            :placeholder="LocalizedMoney::input($payment['cash_due'])"
                                        />
                                        <p class="mt-2 text-sm text-pos-rail-muted" x-show="change !== null" @if ($payment['change'] === null) x-cloak @endif aria-live="polite">
                                            {{ __('pos.fields.change') }}:
                                            <span dir="ltr" class="text-xl font-semibold tabular-nums text-pos-gold"><span x-text="change === null ? '' : $tryMoney.format(change)">{{ $payment['change'] === null ? '' : $money($payment['change']) }}</span> TRY</span>
                                        </p>
                                    </div>
                                @endif
                                <button type="submit" wire:loading.attr="disabled" wire:target="finalize" class="{{ $accentButton }} w-full">
                                    <span wire:loading.remove wire:target="finalize">{{ __('pos.payment.complete') }}</span>
                                    <span wire:loading wire:target="finalize">{{ __('pos.payment.completing') }}</span>
                                </button>
                            </form>
                        @endif
                        @endunless

                        <div class="flex flex-wrap gap-2">
                            <button type="button" x-on:click="checkStatus()" class="{{ $railSecondaryButton }}">{{ __('pos.recovery.check_status') }}</button>
                            @if (! $attempt->isFrozen())
                                <button type="button" wire:click="backToCart" class="{{ $railSecondaryButton }}">{{ __('pos.payment.edit_cart') }}</button>
                                <button type="button" wire:click="cancelAttempt" wire:confirm="{{ __('pos.payment.cancel_confirm') }}" class="{{ $railSecondaryButton }} text-red-700">{{ __('pos.payment.cancel') }}</button>
                            @elseif ($canResolve && $terminalPending)
                                <button type="button" wire:click="openResolveTerminal('{{ $attempt->key }}')" class="{{ $railSecondaryButton }} text-red-700">{{ __('pos.recovery.resolve_terminal') }}</button>
                            @elseif ($canResolve && $attempt->cardApproval)
                                <button type="button" wire:click="openResolve('{{ $attempt->key }}')" class="{{ $railSecondaryButton }} text-red-700">{{ __('pos.recovery.resolve_void') }}</button>
                            @endif
                        </div>
                    </div>
                </div>
            @elseif ($lastSale)
                <div class="border-t border-pos-navy-line px-5 py-4">
                    <h2 id="pos-payment-title" class="sr-only">{{ __('pos.payment.title') }}</h2>
                    <p class="text-sm text-pos-rail-muted">
                        {{ __('pos.done.last_sale') }}
                        <a href="{{ route('pos.sales.show', [$store, $lastSale]) }}" class="font-mono font-semibold text-pos-gold underline" dir="ltr">{{ $lastSale->number }}</a>
                    </p>
                </div>
            @else
                <h2 id="pos-payment-title" class="sr-only">{{ __('pos.payment.title') }}</h2>
            @endif
            </div>

            @if ($recoverable->isNotEmpty())
                <div class="{{ $panelClass }} ring-amber-300/70">
                    <h2 class="border-b border-amber-100 px-4 py-3 text-base font-semibold text-pos-ink">{{ __('pos.recovery.title') }}</h2>
                    <p class="px-4 pt-2 text-xs text-pos-muted">{{ __('pos.recovery.help') }}</p>
                    <ul class="divide-y divide-black/5">
                        @foreach ($recoverable as $open)
                            <li wire:key="recover-{{ $open->id }}" class="px-4 py-3 text-sm">
                                <p class="text-pos-ink">
                                    <span dir="ltr" class="font-semibold tabular-nums">{{ $money($open->totalMinor()) }} TRY</span>
                                    · {{ trans_choice('pos.cart.count', count($open->lines), ['count' => count($open->lines)]) }}
                                    · <time dir="ltr" datetime="{{ $open->updated_at->toIso8601String() }}">{{ Sale::displayTime($open->updated_at) }}</time>
                                    @if ($open->user_id !== auth()->id())
                                        · {{ $open->cashier?->name }}
                                    @endif
                                </p>
                                @if ($open->cardApproval)
                                    <p class="mt-1 font-semibold text-amber-900">{{ __('pos.payment.card_approved_detail', [
                                        'amount' => $money($open->cardApproval->amountMinor()),
                                        'terminal' => $open->cardApproval->terminal?->displayName(),
                                        'reference' => $open->cardApproval->reference,
                                    ]) }} {{ __('pos.payment.do_not_charge_again') }}</p>
                                @elseif ($open->hasPendingTerminalPayment())
                                    <p class="mt-1 font-semibold text-sky-900">{{ __('pos.recovery.open_terminal_pending', [
                                        'amount' => $money($open->terminalPaymentAmountMinor()),
                                        'terminal' => $open->terminalPaymentTerminal?->displayName(),
                                    ]) }}</p>
                                @endif
                                @if ($open->pendingCashIntake)
                                    <p class="mt-1 font-semibold text-sky-900">{{ __('pos.cashbox.recovery_intake', ['amount' => $money($open->pendingCashIntake->amountMinor())]) }}</p>
                                @endif
                                @if ($open->failure_code)
                                    <p class="mt-1 text-red-800">{{ __('pos.recovery.failures.'.$open->failure_code) }}</p>
                                @endif
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @if ($open->user_id === auth()->id())
                                        <button type="button" wire:click="resumeAttempt('{{ $open->key }}')" class="{{ $secondaryButton }}">{{ __('pos.recovery.resume') }}</button>
                                    @endif
                                    @if ($canResolve && $open->cardApproval)
                                        <button type="button" wire:click="openResolve('{{ $open->key }}')" class="{{ $secondaryButton }} text-red-700">{{ __('pos.recovery.resolve_void') }}</button>
                                    @elseif ($canResolve && $open->hasPendingTerminalPayment())
                                        <button type="button" wire:click="openResolveTerminal('{{ $open->key }}')" class="{{ $secondaryButton }} text-red-700">{{ __('pos.recovery.resolve_terminal') }}</button>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </section>
    </div>

    <x-operations.dialog :id="PosCounter::CHOOSER_DIALOG" :title="__('pos.scan.choose_title')" :direction="$textDirection">
        <p class="text-sm text-gray-700">{!! __('pos.scan.choose_help', ['code' => '<bdi dir="ltr" class="font-mono font-semibold">'.e($choicesFor).'</bdi>']) !!}</p>
        <ul class="mt-3 max-h-[60vh] divide-y divide-gray-100 overflow-y-auto rounded-lg ring-1 ring-gray-200">
            @foreach ($choices as $choice)
                @include('livewire.pos.partials.target-option', ['option' => $choice, 'keyPrefix' => 'choice'])
            @endforeach
        </ul>
    </x-operations.dialog>

    <x-operations.dialog :id="PosCounter::CUSTOMER_DIALOG" :title="__('pos.customer.dialog_title')" :direction="$textDirection">
        <form wire:submit="searchCustomers" role="search">
            <label for="pos-customer-search" class="block text-sm font-medium text-gray-800">{{ __('pos.customer.search_label') }}</label>
            <p id="pos-customer-search-help" class="mt-0.5 text-xs text-gray-600">{{ __('pos.customer.search_help') }}</p>
            <div class="mt-1 flex gap-2">
                <input id="pos-customer-search" type="search" dir="auto" autofocus autocomplete="off" maxlength="80" enterkeyhint="search" wire:model="customerSearch" aria-describedby="pos-customer-search-help" class="{{ $inputClass }} min-w-0 flex-1">
                <button type="submit" wire:loading.attr="disabled" wire:target="searchCustomers" class="{{ $secondaryButton }}">{{ __('pos.customer.search') }}</button>
            </div>
        </form>

        <div aria-live="polite">
            @if ($customerResults !== [])
                <ul class="mt-3 max-h-64 divide-y divide-gray-100 overflow-y-auto rounded-lg ring-1 ring-gray-200">
                    @foreach ($customerResults as $result)
                        <li wire:key="customer-{{ $result['id'] }}">
                            <button type="button" wire:click="selectCustomer({{ $result['id'] }})" class="flex min-h-11 w-full items-center justify-between gap-3 px-3 py-2 text-start hover:bg-blue-50 focus-visible:bg-blue-50 focus-visible:outline-none">
                                <span class="font-medium text-gray-900">{{ $result['name'] }}</span>
                                <bdi dir="ltr" class="font-mono text-sm text-gray-600">{{ $result['phone'] }}</bdi>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @elseif ($customerSearchedFor !== '')
                <p class="mt-3 text-sm text-gray-600">{{ __('pos.customer.no_results', ['term' => $customerSearchedFor]) }}</p>
            @endif
        </div>

        <form wire:submit="createCustomer" class="mt-4 space-y-3 border-t border-gray-100 pt-4">
            <p class="text-sm font-semibold text-gray-900">{{ __('pos.customer.new_title') }}</p>
            <div>
                <label for="pos-customer-name" class="block text-sm font-medium text-gray-800">{{ __('pos.customer.name') }} <span class="text-red-700" aria-hidden="true">*</span></label>
                <input id="pos-customer-name" type="text" dir="auto" required autocomplete="off" maxlength="{{ \App\Models\Customer::MAX_NAME_LENGTH }}" wire:model="newCustomerName" @error('customer_name') aria-invalid="true" aria-describedby="pos-customer-name-error" @enderror class="{{ $inputClass }} mt-1">
                @error('customer_name') <p id="pos-customer-name-error" class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="pos-customer-phone" class="block text-sm font-medium text-gray-800">{{ __('pos.customer.phone') }} <span class="text-red-700" aria-hidden="true">*</span></label>
                <input id="pos-customer-phone" type="tel" dir="ltr" inputmode="tel" required autocomplete="off" maxlength="{{ \App\Models\Customer::MAX_PHONE_LENGTH }}" placeholder="0532 123 45 67" wire:model="newCustomerPhone" @error('customer_phone') aria-invalid="true" aria-describedby="pos-customer-phone-error" @enderror class="{{ $inputClass }} mt-1 font-mono">
                @error('customer_phone') <p id="pos-customer-phone-error" class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
            </div>
            <button type="submit" wire:loading.attr="disabled" wire:target="createCustomer" class="{{ $primaryButton }} w-full">{{ __('pos.customer.save') }}</button>
        </form>
    </x-operations.dialog>

    @if ($canDiscount)
        <x-operations.dialog :id="PosCounter::DISCOUNT_DIALOG" :title="__('pos.cart.discount_title')" :direction="$textDirection">
            {{-- The discount preview is presentation only; applyDiscount checks the price on the server. --}}
            <form
                wire:submit="applyDiscount"
                class="space-y-3"
                x-data="{
                    get discountMinor() {
                        const final = $tryMoney.toMinor($wire.discountPrice);
                        const list = $wire.discountListPrice;
                        return final === null || list === null || final > list ? null : list - final;
                    },
                }"
            >
                <p class="font-medium text-gray-900">{{ $cart[$discountLineKey]['name'] ?? '' }}</p>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 rounded-lg bg-gray-50 p-3 text-sm">
                    <dt class="text-gray-700">{{ __('pos.discount.original_price') }}</dt>
                    <dd dir="ltr" class="text-end font-mono font-semibold tabular-nums text-gray-900">{{ $money($discountListPrice) }} TRY</dd>
                    <dt class="text-gray-700">{{ __('pos.discount.lowest_price') }}</dt>
                    <dd dir="ltr" class="text-end font-mono font-semibold tabular-nums text-gray-900">{{ $money($discountLowestPrice) }} TRY</dd>
                    <dt class="text-gray-700">{{ __('pos.discount.amount') }}</dt>
                    <dd dir="ltr" class="text-end font-mono tabular-nums text-emerald-800" aria-live="polite" x-text="discountMinor === null ? '—' : '-' + $tryMoney.format(discountMinor) + ' TRY'">—</dd>
                </dl>
                @if ($discountLimit !== '')
                    <p class="text-xs text-gray-600">{{ __('pos.discount.limits.'.$discountLimit) }}</p>
                @endif
                <x-operations.money-input
                    id="pos-discount-price"
                    wire:model="discountPrice"
                    error="discountPrice"
                    :label="__('pos.discount.final_price')"
                />

                <div>
                    <label for="pos-discount-reason" class="block text-sm font-medium text-gray-800">{{ __('pos.discount.reason') }}</label>
                    <textarea id="pos-discount-reason" dir="auto" rows="2" maxlength="500" wire:model="discountReason" @error('discountReason') aria-invalid="true" aria-describedby="pos-discount-reason-error" @enderror class="{{ $inputClass }} mt-1"></textarea>
                    @error('discountReason') <p id="pos-discount-reason-error" class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                </div>

                @if ($discountNeedsBelowCostConfirm || $discountConfirmBelowCost)
                    <div class="rounded-lg border border-amber-200 bg-amber-50 p-3">
                        <label for="pos-discount-below-cost" class="flex items-start gap-2 text-sm text-amber-950">
                            <input id="pos-discount-below-cost" type="checkbox" wire:model="discountConfirmBelowCost" class="mt-1 rounded border-amber-400 text-amber-800 focus:ring-amber-600">
                            <span>{{ __('pos.discount.below_cost_confirm') }}</span>
                        </label>
                    </div>
                @endif

                <button type="submit" wire:loading.attr="disabled" wire:target="applyDiscount" class="{{ $primaryButton }} w-full">{{ __('pos.discount.apply') }}</button>
            </form>
        </x-operations.dialog>
    @endif

    @if ($canResolve)
        <x-operations.dialog :id="PosCounter::RESOLVE_DIALOG" :title="__('pos.recovery.resolve_title')" :direction="$textDirection">
            <form wire:submit="resolveVoid" class="space-y-3">
                <p class="text-sm text-gray-700">{{ __('pos.recovery.resolve_help') }}</p>
                @error('attempt') <p class="text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                <div>
                    <label for="pos-void-reference" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.void_reference') }}</label>
                    <input id="pos-void-reference" type="text" dir="ltr" maxlength="40" autocomplete="off" wire:model="voidReference" class="{{ $inputClass }} mt-1 font-mono uppercase">
                    @error('void_reference') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="pos-void-note" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.void_note') }}</label>
                    <textarea id="pos-void-note" dir="auto" rows="2" maxlength="500" wire:model="voidNote" class="{{ $inputClass }} mt-1"></textarea>
                    @error('void_note') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                </div>
                <button type="submit" class="{{ $primaryButton }} w-full bg-red-700 hover:bg-red-800">{{ __('pos.recovery.confirm_void') }}</button>
            </form>
        </x-operations.dialog>

        <x-operations.dialog :id="PosCounter::RESOLVE_TERMINAL_DIALOG" :title="__('pos.recovery.resolve_terminal_title')" :direction="$textDirection">
            <form wire:submit="resolveTerminalPayment" class="space-y-3" x-data="{ outcome: $wire.entangle('terminalOutcome') }">
                <p class="text-sm text-gray-700">{{ __('pos.recovery.resolve_terminal_help') }}</p>
                @if ($resolvePaymentSummary !== '')
                    <p class="rounded-lg bg-gray-50 px-3 py-2 text-sm font-semibold text-gray-900 ring-1 ring-gray-200">{{ $resolvePaymentSummary }}</p>
                @endif
                @error('attempt') <p class="text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                <fieldset>
                    <legend class="block text-sm font-medium text-gray-800">{{ __('pos.fields.terminal_outcome') }}</legend>
                    <div class="mt-1 space-y-2">
                        @foreach (\App\Enums\TerminalPaymentOutcome::cases() as $outcome)
                            <label wire:key="outcome-{{ $outcome->value }}" class="flex min-h-11 items-center gap-2 rounded-lg px-3 ring-1 ring-gray-200">
                                <input type="radio" name="terminal-outcome" value="{{ $outcome->value }}" x-model="outcome" class="text-blue-600 focus:ring-blue-500">
                                <span class="text-sm text-gray-900">{{ $outcome->label() }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('terminal_outcome') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                </fieldset>
                <div x-show="outcome === '{{ \App\Enums\TerminalPaymentOutcome::VOIDED->value }}'" x-cloak>
                    <label for="pos-terminal-void-reference" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.void_reference') }}</label>
                    <input id="pos-terminal-void-reference" type="text" dir="ltr" maxlength="40" autocomplete="off" wire:model="voidReference" class="{{ $inputClass }} mt-1 font-mono uppercase">
                    @error('void_reference') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="pos-terminal-note" class="block text-sm font-medium text-gray-800">{{ __('pos.fields.void_note') }}</label>
                    <textarea id="pos-terminal-note" dir="auto" rows="2" maxlength="500" wire:model="voidNote" class="{{ $inputClass }} mt-1"></textarea>
                    @error('void_note') <p class="mt-1 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                </div>
                <button type="submit" class="{{ $primaryButton }} w-full bg-red-700 hover:bg-red-800">{{ __('pos.recovery.confirm_terminal') }}</button>
            </form>
        </x-operations.dialog>
    @endif
</div>
