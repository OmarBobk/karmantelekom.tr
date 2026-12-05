@php
    $posLocale = \App\Livewire\Backend\OperationalLocale::resolve();
    $posDirection = \App\Livewire\Backend\OperationalLocale::direction();
    $posStore = $posStore ?? null;
    $navBase = 'inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-medium transition-colors';
    $navIdle = $navBase.' text-pos-muted hover:bg-white hover:text-pos-ink';
    $navActive = $navBase.' bg-pos-gold text-white shadow-sm';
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

        <header class="sticky top-0 z-40 border-b border-pos-navy-line/80 bg-pos-paper/95 backdrop-blur-md print:hidden">
            <div class="mx-auto flex max-w-[1600px] flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5 sm:px-4">
                <a href="{{ route('pos.home') }}" class="flex min-h-11 items-center gap-2.5 text-base font-semibold text-pos-ink">
                    <img src="{{ asset('assets/images/karmantelekom_logo.png') }}" class="h-8 w-auto" alt="">
                    <span class="leading-snug">
                        <span class="block text-[0.75rem] font-medium text-pos-muted">Karman Telekom</span>
                        <span>{{ __('pos.title') }}</span>
                    </span>
                </a>

                @if ($posStore)
                    <span class="rounded-full bg-white px-3 py-1.5 text-sm font-medium text-pos-ink ring-1 ring-pos-navy-line">
                        <bdi dir="ltr" class="font-mono">{{ $posStore->code }}</bdi>
                        <span class="text-pos-muted">·</span>
                        {{ $posStore->name }}
                    </span>
                    <nav aria-label="{{ __('pos.nav.label') }}" class="flex flex-wrap items-center gap-1">
                        <a href="{{ route('pos.counter', $posStore) }}" @class([request()->routeIs('pos.counter') ? $navActive : $navIdle]) @if (request()->routeIs('pos.counter')) aria-current="page" @endif>{{ __('pos.nav.counter') }}</a>
                        <a href="{{ route('pos.sales', $posStore) }}" @class([request()->routeIs('pos.sales*') ? $navActive : $navIdle]) @if (request()->routeIs('pos.sales*')) aria-current="page" @endif>{{ __('pos.nav.sales') }}</a>
                        @can('discoverListings', $posStore)
                            <a href="{{ route('pos.network', $posStore) }}" @class([request()->routeIs('pos.network') ? $navActive : $navIdle]) @if (request()->routeIs('pos.network')) aria-current="page" @endif>{{ __('network.nav') }}</a>
                        @endcan
                        @can('requestReservations', $posStore)
                            <a href="{{ route('pos.reservations', $posStore) }}" @class([request()->routeIs('pos.reservations') ? $navActive : $navIdle]) @if (request()->routeIs('pos.reservations')) aria-current="page" @endif>{{ __('network.reservations.nav') }}</a>
                        @endcan
                        @if (\App\Actions\Storefront\BranchOrderHolds::enabled())
                            <a href="{{ route('pos.storefront-orders', $posStore) }}" @class([request()->routeIs('pos.storefront-orders') ? $navActive : $navIdle]) @if (request()->routeIs('pos.storefront-orders')) aria-current="page" @endif>{{ __('storefront.orders.nav') }}</a>
                        @endif
                        @can('manageCustomerRepairs', $posStore)
                            <a href="{{ route('pos.repairs', $posStore) }}" @class([request()->routeIs('pos.repairs*') ? $navActive : $navIdle]) @if (request()->routeIs('pos.repairs*')) aria-current="page" @endif>{{ __('pos.nav.repairs') }}</a>
                        @endcan
                        @can('receiveCustomerPayments', $posStore)
                            <a href="{{ route('pos.customers', $posStore) }}" @class([request()->routeIs('pos.customers*') ? $navActive : $navIdle]) @if (request()->routeIs('pos.customers*')) aria-current="page" @endif>{{ __('pos.nav.customers') }}</a>
                        @endcan
                        @can('manageCashbox', $posStore)
                            <a href="{{ route('pos.cashbox', $posStore) }}" @class([request()->routeIs('pos.cashbox') ? $navActive : $navIdle]) @if (request()->routeIs('pos.cashbox')) aria-current="page" @endif>{{ __('pos.nav.cashbox') }}</a>
                        @endcan
                        @can('manageExpenses', $posStore)
                            <a href="{{ route('pos.expenses', $posStore) }}" @class([request()->routeIs('pos.expenses') ? $navActive : $navIdle]) @if (request()->routeIs('pos.expenses')) aria-current="page" @endif>{{ __('pos.nav.expenses') }}</a>
                        @endcan
                    </nav>
                @endif

                <div class="ms-auto flex items-center gap-1.5">
                    <form method="POST" action="{{ route('pos.locale') }}" class="flex items-center">
                        @csrf
                        <input type="hidden" name="locale" value="{{ $posLocale === 'ar' ? 'en' : 'ar' }}">
                        <button type="submit" class="inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-medium text-pos-muted hover:bg-white hover:text-pos-ink" lang="{{ $posLocale === 'ar' ? 'en' : 'ar' }}">
                            {{ $posLocale === 'ar' ? 'English' : 'العربية' }}
                        </button>
                    </form>
                    <span class="hidden text-sm text-pos-muted sm:inline">{{ auth()->user()->name }}</span>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-medium text-pos-muted hover:bg-white hover:text-pos-ink">{{ __('pos.nav.logout') }}</button>
                    </form>
                </div>
            </div>
        </header>

        <main class="mx-auto max-w-[1600px] p-3 sm:p-4">
            {{ $slot }}
        </main>
    </body>
</html>
