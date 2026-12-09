@php
    $posLocale = \App\Livewire\Backend\OperationalLocale::resolve();
    $posDirection = \App\Livewire\Backend\OperationalLocale::direction();
    $posStore = $posStore ?? null;
    // Store-scoped pages keep the branch in session so global POS pages (customer directory) can keep Counter/Sales/More.
    if ($posStore instanceof \App\Models\Store) {
        session(['pos.last_store_id' => $posStore->id]);
    }
    $navBase = 'inline-flex min-h-10 shrink-0 items-center justify-center whitespace-nowrap rounded-xl px-3 text-sm font-medium transition-colors';
    // Idle uses ink (not muted) so Arabic labels stay readable on the paper header.
    $navIdle = $navBase.' text-pos-ink/80 hover:bg-white hover:text-pos-ink';
    $navActive = $navBase.' bg-pos-gold text-white shadow-sm';
    $menuItem = 'flex min-h-11 w-full items-center rounded-xl px-3 text-sm font-medium text-pos-ink hover:bg-pos-navy-mid';
    $menuItemActive = 'flex min-h-11 w-full items-center rounded-xl bg-pos-gold px-3 text-sm font-medium text-white';

    $moreLinks = [];
    $moreActive = false;
    $canViewCustomerDirectory = (bool) auth()->user()?->can('viewAny', \App\Models\Customer::class);
    if ($posStore) {
        if (auth()->user()?->can('discoverListings', $posStore)) {
            $isActive = request()->routeIs('pos.network');
            $moreActive = $moreActive || $isActive;
            $moreLinks[] = ['href' => route('pos.network', $posStore), 'label' => __('network.nav'), 'active' => $isActive];
        }
        if (auth()->user()?->can('requestReservations', $posStore)) {
            $isActive = request()->routeIs('pos.reservations');
            $moreActive = $moreActive || $isActive;
            $moreLinks[] = ['href' => route('pos.reservations', $posStore), 'label' => __('network.reservations.nav'), 'active' => $isActive];
        }
        if (\App\Actions\Storefront\BranchOrderHolds::enabled()) {
            $isActive = request()->routeIs('pos.storefront-orders');
            $moreActive = $moreActive || $isActive;
            $moreLinks[] = ['href' => route('pos.storefront-orders', $posStore), 'label' => __('storefront.orders.nav'), 'active' => $isActive];
        }
        if (auth()->user()?->can('manageCustomerRepairs', $posStore)) {
            $isActive = request()->routeIs('pos.repairs*');
            $moreActive = $moreActive || $isActive;
            $moreLinks[] = ['href' => route('pos.repairs', $posStore), 'label' => __('pos.nav.repairs'), 'active' => $isActive];
        }
        if (auth()->user()?->can('receiveCustomerPayments', $posStore)) {
            $isActive = request()->routeIs('pos.customers*');
            $moreActive = $moreActive || $isActive;
            $moreLinks[] = ['href' => route('pos.customers', $posStore), 'label' => __('pos.nav.customers'), 'active' => $isActive];
        }
        if ($canViewCustomerDirectory) {
            $isActive = request()->routeIs('pos.customer-directory');
            $moreActive = $moreActive || $isActive;
            $moreLinks[] = ['href' => route('pos.customer-directory'), 'label' => __('pos.nav.customer_directory'), 'active' => $isActive];
        }
        if (auth()->user()?->can('manageCashbox', $posStore)) {
            $isActive = request()->routeIs('pos.cashbox');
            $moreActive = $moreActive || $isActive;
            $moreLinks[] = ['href' => route('pos.cashbox', $posStore), 'label' => __('pos.nav.cashbox'), 'active' => $isActive];
        }
        if (auth()->user()?->can('manageExpenses', $posStore)) {
            $isActive = request()->routeIs('pos.expenses');
            $moreActive = $moreActive || $isActive;
            $moreLinks[] = ['href' => route('pos.expenses', $posStore), 'label' => __('pos.nav.expenses'), 'active' => $isActive];
        }
    }

    $activeMoreItem = collect($moreLinks)->firstWhere('active');
    $activeMoreLabel = is_array($activeMoreItem) ? ($activeMoreItem['label'] ?? __('pos.nav.more')) : __('pos.nav.more');
    $canOpenAdmin = auth()->user()?->hasRole('admin');
@endphp
<!DOCTYPE html>
<html lang="{{ $posLocale }}" dir="{{ $posDirection }}">
    <head>
        <meta charset="utf-8">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <link rel="icon" type="image/png" href="{{ asset('assets/images/karmantelekom_logo.png') }}">
        <title>{{ $title ?? __('pos.title') }}</title>
        <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
        <link href="https://fonts.bunny.net/css?family=readex-pro:400,500,600,700|noto-sans-arabic:400,500,600,700&display=swap" rel="stylesheet">
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <style>[x-cloak] { display: none !important; }</style>
        <script>
            document.addEventListener('alpine:init', () => {
                Alpine.data('posNavMenu', (options = {}) => ({
                    open: false,
                    menuStyle: '',
                    align: options.align === 'end' ? 'end' : 'start',
                    toggle() {
                        if (this.open) {
                            this.close();
                            return;
                        }
                        this.place();
                        this.open = true;
                    },
                    close() {
                        this.open = false;
                    },
                    place() {
                        const trigger = this.$refs.trigger;
                        if (! trigger) {
                            return;
                        }
                        const rect = trigger.getBoundingClientRect();
                        const rtl = document.documentElement.dir === 'rtl';
                        const top = `${Math.round(rect.bottom + 4)}px`;
                        if (this.align === 'end') {
                            this.menuStyle = rtl
                                ? `top:${top};left:${Math.round(rect.left)}px;right:auto;`
                                : `top:${top};right:${Math.round(window.innerWidth - rect.right)}px;left:auto;`;
                            return;
                        }
                        this.menuStyle = rtl
                            ? `top:${top};right:${Math.round(window.innerWidth - rect.right)}px;left:auto;`
                            : `top:${top};left:${Math.round(rect.left)}px;right:auto;`;
                    },
                }));
            });
        </script>
    </head>
    <body class="pos-ui min-h-screen bg-pos-paper font-sans text-pos-ink antialiased">
        <div
            x-data="{
                notifications: [],
                add(detail) {
                    const message = Array.isArray(detail) ? detail[0] : detail;
                    if (! message || ! message.message) { return; }
                    const id = Date.now() + Math.random();
                    this.notifications.push({ id, type: message.type ?? 'info', message: message.message });
                    setTimeout(() => this.notifications = this.notifications.filter(n => n.id !== id), message.sec ?? 4000);
                },
            }"
            x-on:notify.window="add($event.detail)"
            aria-live="polite"
            class="pointer-events-none fixed inset-x-0 top-3 z-50 flex flex-col items-center gap-2 px-3"
        >
            <template x-for="notification in notifications" :key="notification.id">
                <p
                    dir="auto"
                    class="pointer-events-auto w-full max-w-md rounded-2xl px-4 py-3 text-sm font-medium shadow-md"
                    :class="{
                        'bg-emerald-600 text-white': notification.type === 'success',
                        'bg-red-600 text-white': notification.type === 'error',
                        'bg-amber-50 text-amber-950 ring-1 ring-amber-200': notification.type === 'warning',
                        'bg-white text-pos-ink ring-1 ring-pos-navy-line': notification.type === 'info',
                    }"
                    x-text="notification.message"
                ></p>
            </template>
        </div>

        {{-- Priority+ header: brand + primary destinations stay visible; secondary pages collapse into More. --}}
        {{-- Solid bg (no backdrop-blur): blur creates a containing block that clips absolute menus in Chromium. --}}
        <header class="sticky top-0 z-40 overflow-visible border-b border-pos-navy-line/80 bg-pos-paper print:hidden">
            {{-- Below sm the nav drops to its own full-width row; from sm up everything shares one row. --}}
            <div class="pos-shell flex flex-wrap items-center gap-x-2 gap-y-2 overflow-visible py-2.5 sm:flex-nowrap sm:gap-3">
                <a href="{{ route('pos.home') }}" class="order-1 flex min-h-10 shrink-0 items-center gap-2 text-sm font-semibold text-pos-ink sm:order-none sm:text-base">
                    <img src="{{ asset('assets/images/karmantelekom_logo.png') }}" class="h-7 w-auto sm:h-8" alt="{{ $posStore ? __('pos.title') : '' }}">
                    <span @class(['leading-snug', 'hidden sm:inline' => $posStore])>
                        <span class="hidden text-[0.7rem] font-medium text-pos-muted sm:block">Karman Telekom</span>
                        <span>{{ __('pos.title') }}</span>
                    </span>
                </a>

                @if ($posStore)
                    <span class="order-1 inline-flex min-w-0 flex-1 truncate rounded-full bg-white px-2.5 py-1.5 text-xs font-medium text-pos-ink ring-1 ring-pos-navy-line sm:order-none sm:max-w-[14rem] sm:flex-none sm:text-sm md:max-w-none">
                        <bdi dir="ltr" class="shrink-0 font-mono">{{ $posStore->code }}</bdi>
                        <span class="mx-1 text-pos-muted">·</span>
                        <span class="truncate">{{ $posStore->name }}</span>
                    </span>

                    {{-- No overflow-x here: it clips absolute dropdown panels. Priority+ keeps this row short. --}}
                    <nav aria-label="{{ __('pos.nav.label') }}" class="order-3 flex w-full min-w-0 flex-nowrap items-center gap-1 overflow-visible max-sm:[&>*]:flex-1 sm:order-none sm:w-auto sm:flex-1">
                        <a href="{{ route('pos.counter', $posStore) }}" @class([request()->routeIs('pos.counter') ? $navActive : $navIdle]) @if (request()->routeIs('pos.counter')) aria-current="page" @endif>{{ __('pos.nav.counter') }}</a>
                        <a href="{{ route('pos.sales', $posStore) }}" @class([request()->routeIs('pos.sales*') ? $navActive : $navIdle]) @if (request()->routeIs('pos.sales*')) aria-current="page" @endif>{{ __('pos.nav.sales') }}</a>

                        @if ($moreLinks !== [])
                            <div
                                class="relative shrink-0"
                                x-data="posNavMenu()"
                                x-on:keydown.escape.window="close()"
                            >
                                <button
                                    type="button"
                                    x-ref="trigger"
                                    class="{{ $moreActive ? $navActive : $navIdle }} gap-1 max-sm:w-full"
                                    x-on:click="toggle()"
                                    x-bind:aria-expanded="open.toString()"
                                    aria-haspopup="menu"
                                    aria-controls="pos-nav-more"
                                >
                                    <span>{{ $moreActive ? $activeMoreLabel : __('pos.nav.more') }}</span>
                                    <svg class="h-4 w-4 opacity-70" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
                                    </svg>
                                </button>
                                <template x-teleport="body">
                                    <div
                                        id="pos-nav-more"
                                        x-cloak
                                        x-show="open"
                                        x-transition.opacity.duration.150ms
                                        x-on:click.outside="if (! $refs.trigger.contains($event.target)) close()"
                                        role="menu"
                                        aria-label="{{ __('pos.nav.more_menu') }}"
                                        class="fixed z-[80] w-56 rounded-2xl bg-white p-1.5 shadow-lg ring-1 ring-pos-navy-line"
                                        x-bind:style="menuStyle"
                                    >
                                        @foreach ($moreLinks as $link)
                                            <a href="{{ $link['href'] }}" role="menuitem" @class([$link['active'] ? $menuItemActive : $menuItem]) @if ($link['active']) aria-current="page" @endif>{{ $link['label'] }}</a>
                                        @endforeach
                                    </div>
                                </template>
                            </div>
                        @endif
                    </nav>
                @else
                    <nav aria-label="{{ __('pos.nav.label') }}" class="order-3 flex w-full min-w-0 items-center gap-1 sm:order-none sm:w-auto sm:flex-1">
                        @if ($canViewCustomerDirectory)
                            <a href="{{ route('pos.customer-directory') }}" @class([request()->routeIs('pos.customer-directory') ? $navActive : $navIdle]) @if (request()->routeIs('pos.customer-directory')) aria-current="page" @endif>{{ __('pos.nav.customer_directory') }}</a>
                        @endif
                    </nav>
                @endif

                <div
                    class="relative order-2 ms-auto shrink-0 sm:order-none"
                    x-data="posNavMenu({ align: 'end' })"
                    x-on:keydown.escape.window="close()"
                >
                    <button
                        type="button"
                        x-ref="trigger"
                        class="{{ $navIdle }} gap-1"
                        x-on:click="toggle()"
                        x-bind:aria-expanded="open.toString()"
                        aria-haspopup="menu"
                        aria-controls="pos-nav-account"
                    >
                        <span class="max-w-[7rem] truncate sm:max-w-[10rem]">{{ auth()->user()->name }}</span>
                        <svg class="h-4 w-4 opacity-70" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
                        </svg>
                    </button>
                    <template x-teleport="body">
                        <div
                            id="pos-nav-account"
                            x-cloak
                            x-show="open"
                            x-transition.opacity.duration.150ms
                            x-on:click.outside="if (! $refs.trigger.contains($event.target)) close()"
                            role="menu"
                            aria-label="{{ __('pos.nav.account') }}"
                            class="fixed z-[80] w-52 rounded-2xl bg-white p-1.5 shadow-lg ring-1 ring-pos-navy-line"
                            x-bind:style="menuStyle"
                        >
                            <form method="POST" action="{{ route('pos.locale') }}" role="none">
                                @csrf
                                <input type="hidden" name="locale" value="{{ $posLocale === 'ar' ? 'en' : 'ar' }}">
                                <button type="submit" role="menuitem" class="{{ $menuItem }}" lang="{{ $posLocale === 'ar' ? 'en' : 'ar' }}">
                                    {{ $posLocale === 'ar' ? 'English' : 'العربية' }}
                                </button>
                            </form>
                            @if ($canOpenAdmin)
                                <a href="{{ route('subdomain.main') }}" role="menuitem" class="{{ $menuItem }}">{{ __('pos.nav.admin') }}</a>
                            @endif
                            <form method="POST" action="{{ route('logout') }}" role="none">
                                @csrf
                                <button type="submit" role="menuitem" class="{{ $menuItem }}">{{ __('pos.nav.logout') }}</button>
                            </form>
                        </div>
                    </template>
                </div>
            </div>
        </header>

        <main class="pos-shell py-5 sm:py-6 lg:py-8">
            <div class="pos-page">
                {{ $slot }}
            </div>
        </main>
    </body>
</html>
