@php
    use App\Models\Sale;
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $textDirection }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>{{ __('pos.repairs.ticket.title', ['reference' => $repair->reference]) }}</title>
        @vite(['resources/css/app.css'])
        <style>
            @page { size: 80mm auto; margin: 3mm; }
            @media print {
                html, body { background: #fff !important; }
                .slip { width: 74mm !important; max-width: none !important; box-shadow: none !important; margin: 0 !important; padding: 0 !important; border: 0 !important; }
            }
        </style>
    </head>
    <body class="bg-gray-100 text-gray-900">
        <nav class="mx-auto flex max-w-sm flex-wrap items-center gap-2 p-3 print:hidden" aria-label="{{ __('pos.repairs.ticket.actions') }}">
            <a href="{{ route('pos.repairs.show', [$store, $repair]) }}" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-white">{{ __('pos.repairs.ticket.back') }}</a>
            <button type="button" onclick="window.print()" class="ms-auto inline-flex min-h-11 items-center rounded-lg bg-blue-600 px-4 text-sm font-semibold text-white hover:bg-blue-700">{{ __('pos.repairs.ticket.print') }}</button>
        </nav>

        <article class="slip mx-auto mb-6 max-w-sm bg-white p-4 text-[12px] leading-snug shadow-sm ring-1 ring-gray-200" aria-label="{{ __('pos.repairs.ticket.title', ['reference' => $repair->reference]) }}">
            <header class="border-b border-dashed border-gray-400 pb-2 text-center">
                <p class="text-sm font-bold">{{ config('app.name') }}</p>
                <p>{{ $store->name }} (<bdi dir="ltr">{{ $store->code }}</bdi>)</p>
                <p class="mt-1 font-semibold">{{ __('pos.repairs.ticket.heading') }}</p>
                <p class="text-[11px] text-gray-700">{{ __('pos.repairs.ticket.internal') }}</p>
            </header>

            <dl class="grid grid-cols-2 gap-x-2 border-b border-dashed border-gray-400 py-2">
                <dt>{{ __('pos.repairs.fields.reference') }}</dt>
                <dd dir="ltr" class="text-end font-mono text-sm font-bold">{{ $repair->reference }}</dd>
                <dt>{{ __('pos.fields.date') }}</dt>
                <dd dir="ltr" class="text-end">{{ Sale::displayTime($repair->received_at) }}</dd>
                <dt>{{ __('pos.fields.cashier') }}</dt>
                <dd class="text-end">{{ $repair->receiver?->name }}</dd>
            </dl>

            <dl class="space-y-1 border-b border-dashed border-gray-400 py-2">
                <div class="flex justify-between gap-2">
                    <dt>{{ __('pos.repairs.fields.customer') }}</dt>
                    <dd class="text-end font-semibold">{{ $repair->customer?->name }}</dd>
                </div>
                <div class="flex justify-between gap-2">
                    <dt>{{ __('pos.customer.phone') }}</dt>
                    <dd dir="ltr" class="text-end font-mono">{{ $repair->customer?->maskedPhone() }}</dd>
                </div>
                <div class="flex justify-between gap-2">
                    <dt>{{ __('pos.repairs.fields.phone_model') }}</dt>
                    <dd class="text-end">{{ $repair->phone_model }}</dd>
                </div>
                @if ($repair->imei)
                    <div class="flex justify-between gap-2">
                        <dt>{{ __('pos.repairs.fields.imei') }}</dt>
                        <dd dir="ltr" class="text-end font-mono">{{ $repair->imei }}</dd>
                    </div>
                @endif
            </dl>

            <div class="border-b border-dashed border-gray-400 py-2">
                <p class="font-semibold">{{ __('pos.repairs.fields.reported_fault') }}</p>
                <p class="whitespace-pre-wrap">{{ $repair->reported_fault }}</p>
            </div>
            <div class="py-2">
                <p class="font-semibold">{{ __('pos.repairs.fields.physical_condition') }}</p>
                <p class="whitespace-pre-wrap">{{ $repair->physical_condition }}</p>
                @if ($repair->accessories_received)
                    <p class="mt-2 font-semibold">{{ __('pos.repairs.fields.accessories') }}</p>
                    <p class="whitespace-pre-wrap">{{ $repair->accessories_received }}</p>
                @endif
            </div>
        </article>

        @if ($autoPrint)
            <script>window.addEventListener('load', () => window.print());</script>
        @endif
    </body>
</html>
