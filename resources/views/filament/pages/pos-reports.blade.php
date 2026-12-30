<x-filament-panels::page>
    <form method="GET" action="{{ url()->current() }}" class="mb-5 grid grid-cols-1 gap-3 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm dark:border-gray-800 dark:bg-gray-900 sm:grid-cols-2 sm:gap-4 sm:p-4 lg:grid-cols-3 2xl:grid-cols-4">
        <label class="grid gap-1 text-sm font-medium">
            {{ __('Almacén') }}
            <select name="warehouse_id" class="fi-input min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                <option value="">{{ __('Todos los almacenes autorizados') }}</option>
                @foreach ($warehouses as $warehouse)
                    <option value="{{ $warehouse->id }}" @selected($filters['warehouse_id'] === $warehouse->id)>{{ $warehouse->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="grid gap-1 text-sm font-medium">
            {{ __('Terminal') }}
            <select name="terminal_id" class="fi-input min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                <option value="">{{ __('Todos los terminales') }}</option>
                @foreach ($terminals as $terminal)
                    <option value="{{ $terminal->id }}" @selected($filters['terminal_id'] === $terminal->id)>{{ $terminal->name }} · {{ $terminal->code }}</option>
                @endforeach
            </select>
        </label>
        <label class="grid gap-1 text-sm font-medium">
            {{ __('Cajero') }}
            <select name="cashier_id" class="fi-input min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                <option value="">{{ __('Todos los cajeros') }}</option>
                @foreach ($cashiers as $cashier)
                    <option value="{{ $cashier->id }}" @selected($filters['cashier_id'] === $cashier->id)>{{ $cashier->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="grid gap-1 text-sm font-medium">
            {{ __('Moneda') }}
            <select name="currency" class="fi-input min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                <option value="">{{ __('Todas las monedas') }}</option>
                @foreach (['CUP', 'USD'] as $code)
                    <option value="{{ $code }}" @selected($filters['currency'] === $code)>{{ $code }}</option>
                @endforeach
            </select>
        </label>
        <label class="grid gap-1 text-sm font-medium">
            {{ __('Desde') }}
            <input type="date" name="from" value="{{ $filters['from'] }}" class="fi-input min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
        </label>
        <label class="grid gap-1 text-sm font-medium">
            {{ __('Hasta') }}
            <input type="date" name="to" value="{{ $filters['to'] }}" class="fi-input min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
        </label>
        <div class="flex flex-col items-stretch gap-2 sm:col-span-2 sm:flex-row sm:items-end lg:col-span-3 2xl:col-span-4">
            <button type="submit" class="fi-btn fi-btn-color-primary flex-1 justify-center">{{ __('Aplicar filtros') }}</button>
            <button
                type="button"
                wire:click="exportCsv(@js($filters['from']), @js($filters['to']), @js($filters['warehouse_id']), @js($filters['terminal_id']), @js($filters['cashier_id']), @js($filters['currency']))"
                wire:loading.attr="disabled"
                class="fi-btn fi-btn-color-gray justify-center"
            >{{ __('Exportar CSV') }}</button>
        </div>
        <p class="text-xs text-gray-500 sm:col-span-2 lg:col-span-3 2xl:col-span-4">{{ __('Los importes se muestran en CUP y USD por separado, sin conversiones. El filtro de moneda afecta las ventas; los cobros reflejan siempre la moneda realmente recibida. Rango máximo: 366 días.') }}</p>
    </form>

    <section class="mb-6 space-y-3">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <div>
                <h2 class="text-lg font-semibold">{{ __('Resumen de ventas') }}</h2>
                <p class="text-xs text-gray-500">{{ $filters['from'] }} — {{ $filters['to'] }} · {{ __('Importes en moneda del ticket') }}</p>
            </div>
            <p class="text-xs text-gray-500">{{ __('Comparación con :from — :to', ['from' => $previousFrom->toDateString(), 'to' => $previousTo->toDateString()]) }}</p>
        </div>
        <div class="grid grid-cols-2 gap-3 2xl:grid-cols-3">
            @forelse ($sales as $sale)
                @php($previous = $previousSales->firstWhere('currency', $sale->currency))
                @php($previousAmount = (int) ($previous?->total_amount ?? 0))
                @php($refundAmount = (int) ($refunds->firstWhere('currency', $sale->currency)?->amount ?? 0))
                @php($netAfterRefunds = (int) $sale->total_amount - $refundAmount)
                @php($difference = (int) $sale->total_amount - $previousAmount)
                <article class="rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ __('Ventas después de descuentos') }} · {{ $sale->currency }}</p>
                    <p class="mt-2 text-2xl font-bold tabular-nums">{{ number_format($sale->total_amount / 100, 2) }} {{ $sale->currency }}</p>
                    <div class="mt-3 grid grid-cols-2 gap-3 text-sm">
                        <div><p class="text-xs text-gray-500">{{ __('Pedidos pagados') }}</p><p class="font-semibold">{{ $sale->orders_count }}</p></div>
                        <div><p class="text-xs text-gray-500">{{ __('Descuentos') }}</p><p class="font-semibold tabular-nums">{{ number_format($sale->discounts_amount / 100, 2) }} {{ $sale->currency }}</p></div>
                        <div><p class="text-xs text-gray-500">{{ __('Reembolsos en moneda del ticket') }}</p><p class="font-semibold tabular-nums">{{ number_format($refundAmount / 100, 2) }} {{ $sale->currency }}</p></div>
                        <div><p class="text-xs text-gray-500">{{ __('Neto tras reembolsos') }}</p><p class="font-semibold tabular-nums">{{ number_format($netAfterRefunds / 100, 2) }} {{ $sale->currency }}</p></div>
                    </div>
                    <div class="mt-3 border-t border-gray-100 pt-3 text-xs dark:border-gray-800">
                        <span class="text-gray-500">{{ __('Período anterior') }}:</span>
                        <span class="font-semibold tabular-nums">{{ number_format($previousAmount / 100, 2) }} {{ $sale->currency }}</span>
                        <span class="{{ $difference >= 0 ? 'text-emerald-600' : 'text-rose-600' }} font-semibold">({{ $difference >= 0 ? '+' : '−' }}{{ number_format(abs($difference) / 100, 2) }})</span>
                    </div>
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-gray-300 p-6 text-sm text-gray-500 dark:border-gray-700">{{ __('No hay ventas POS pagadas en el período seleccionado.') }}</div>
            @endforelse
        </div>
    </section>

    <section class="mb-6 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
        <div class="mb-3">
            <h2 class="text-base font-semibold">{{ __('Cobros por moneda realmente recibida') }}</h2>
            <p class="text-xs text-gray-500">{{ __('El efectivo se informa en la moneda registrada en caja; los pagos electrónicos, en la moneda del pago.') }}</p>
        </div>
        <div class="grid grid-cols-2 gap-3 2xl:grid-cols-3">
            @forelse ($payments->groupBy('currency') as $code => $rows)
                <article class="rounded-xl bg-gray-50 p-3 dark:bg-gray-800">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $code }}</p>
                    <p class="mt-1 text-2xl font-bold tabular-nums">{{ number_format($rows->sum('amount') / 100, 2) }} {{ $code }}</p>
                    <p class="mt-1 text-xs text-gray-500">{{ __('Operaciones') }}: {{ $rows->sum('payments_count') }}</p>
                </article>
            @empty
                <p class="text-sm text-gray-500">{{ __('No hay cobros en el período.') }}</p>
            @endforelse
        </div>
    </section>

    <section class="mb-6 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
        <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
            <div>
                <h2 class="text-base font-semibold">{{ __('Balance de mercancía por producto') }}</h2>
                <p class="text-xs text-gray-500">{{ __('Existencias reconstruidas según el libro de movimientos · :from — :to', ['from' => $filters['from'], 'to' => $filters['to']]) }}</p>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[52rem] text-sm">
                <thead><tr class="border-b text-left text-xs uppercase tracking-wide text-gray-500">
                    <th class="py-3 pr-3">{{ __('Almacén') }}</th><th class="py-3 pr-3">{{ __('Producto') }}</th><th class="py-3 pr-3">{{ __('SKU') }}</th>
                    <th class="px-2 py-3 text-right">{{ __('Inicio') }}</th><th class="px-2 py-3 text-right">{{ __('Entradas') }}</th>
                    <th class="px-2 py-3 text-right">{{ __('Vendidos') }}</th><th class="px-2 py-3 text-right">{{ __('Salidas a PDV') }}</th><th class="px-2 py-3 text-right">{{ __('Mermas') }}</th>
                    <th class="py-3 pl-2 text-right">{{ __('Final') }}</th>
                </tr></thead>
                <tbody>
                    @forelse ($stockBalances as $row)
                        <tr class="border-b border-gray-100 dark:border-gray-800">
                            <td class="py-3 pr-3">{{ $row->warehouse }}</td><td class="py-3 pr-3 font-medium">{{ $row->product }}</td><td class="py-3 pr-3 text-gray-500">{{ $row->sku }}</td>
                            <td class="px-2 py-3 text-right tabular-nums">{{ number_format($row->opening, 0) }}</td>
                            <td class="px-2 py-3 text-right tabular-nums text-emerald-600">{{ number_format($row->entries, 0) }}</td>
                            <td class="px-2 py-3 text-right tabular-nums">{{ number_format($row->sold, 0) }}</td>
                            <td class="px-2 py-3 text-right tabular-nums">{{ number_format($row->pos_out, 0) }}</td>
                            <td class="px-2 py-3 text-right tabular-nums text-rose-600">{{ number_format($row->wastage, 0) }}</td>
                            <td class="py-3 pl-2 text-right font-semibold tabular-nums">{{ number_format($row->closing, 0) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="py-6 text-center text-gray-500">{{ __('No hay productos registrados en los almacenes seleccionados.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs text-gray-500">{{ __('El balance usa el libro de movimientos. Vendidos corresponde a pedidos no POS; Salidas a PDV identifica las ventas registradas en terminales POS; Mermas son pérdidas registradas por ubicación. Los ajustes manuales también afectan la existencia final, pero se conservan como movimientos de ajuste y no se clasifican como merma.') }}</p>
    </section>

    <section class="mb-6 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
        <h2 class="mb-3 text-base font-semibold">{{ __('Margen bruto estimado') }}</h2>
        <div class="grid grid-cols-2 gap-3 2xl:grid-cols-3">
            @forelse ($grossMargin as $margin)
                <div class="rounded-xl bg-gray-50 p-3 dark:bg-gray-800">
                    <p class="text-xs font-semibold text-gray-500">{{ $margin->currency }}</p>
                    @if ($margin->margin_amount === null)
                        <p class="mt-1 font-semibold text-amber-700 dark:text-amber-300">{{ __('No disponible: faltan costos históricos') }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ __('Líneas sin costo: :count', ['count' => $margin->missing_cost_lines]) }}</p>
                    @else
                        <p class="mt-1 text-xl font-bold tabular-nums">{{ number_format($margin->margin_amount / 100, 2) }} {{ $margin->currency }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ __('Ingresos de líneas') }} {{ number_format($margin->item_revenue / 100, 2) }} {{ $margin->currency }} · {{ __('Costo') }} {{ number_format($margin->cost_amount / 100, 2) }} {{ $margin->currency }}</p>
                    @endif
                </div>
            @empty
                <p class="text-sm text-gray-500">{{ __('No hay datos de margen en el período.') }}</p>
            @endforelse
        </div>
        <p class="mt-3 text-xs text-gray-500">{{ __('El cálculo usa el costo histórico guardado en cada línea de venta y descuenta el descuento global. Si alguna línea no tiene costo histórico, no se presenta un margen total incompleto.') }}</p>
    </section>

    <div class="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3">
        <div class="col-span-full border-b border-gray-200 pb-1 pt-1 text-xs font-bold uppercase tracking-wider text-gray-500 dark:border-gray-800">{{ __('Desglose comercial') }}</div>
        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Ventas por almacén') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Almacén') }}</th><th>{{ __('Moneda') }}</th><th>{{ __('Pedidos') }}</th><th class="text-right">{{ __('Ventas') }}</th></tr></thead>
                <tbody>@forelse ($salesByWarehouse as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->posWarehouse?->name ?? '—' }}</td><td>{{ $row->currency }}</td><td>{{ $row->orders_count }}</td><td class="text-right tabular-nums">{{ number_format($row->total_amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin datos') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Ventas por terminal') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Terminal') }}</th><th>{{ __('Almacén') }}</th><th>{{ __('Moneda') }}</th><th class="text-right">{{ __('Ventas') }}</th></tr></thead>
                <tbody>@forelse ($salesByTerminal as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->posTerminal?->name ?? '—' }}</td><td>{{ $row->posWarehouse?->name ?? '—' }}</td><td>{{ $row->currency }}</td><td class="text-right tabular-nums">{{ number_format($row->total_amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin datos') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Ventas por cajero') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Cajero') }}</th><th>{{ __('Moneda') }}</th><th>{{ __('Pedidos') }}</th><th class="text-right">{{ __('Ventas') }}</th></tr></thead>
                <tbody>@forelse ($salesByCashier as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->cashier?->name ?? '—' }}</td><td>{{ $row->currency }}</td><td>{{ $row->orders_count }}</td><td class="text-right tabular-nums">{{ number_format($row->total_amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin datos') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Cobros por método de pago y moneda recibida') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Método') }}</th><th>{{ __('Moneda') }}</th><th>{{ __('Operaciones') }}</th><th class="text-right">{{ __('Neto recibido') }}</th></tr></thead>
                <tbody>@forelse ($payments as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->method_name }}</td><td>{{ $row->currency }}</td><td>{{ $row->payments_count }}</td><td class="text-right tabular-nums">{{ number_format($row->amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin pagos confirmados') }}</td></tr>@endforelse</tbody>
            </table></div>
            <p class="mt-2 text-xs text-gray-500">{{ __('Los cobros y reembolsos se agrupan por la moneda realmente recibida o devuelta y por la fecha del movimiento.') }}</p>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Ventas por producto y variante') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Producto') }}</th><th>{{ __('SKU') }}</th><th>{{ __('Unidades') }}</th><th class="text-right">{{ __('Importe') }}</th></tr></thead>
                <tbody>@forelse ($salesByProduct as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->product_name }} @if($row->variant_name)<span class="text-xs text-gray-500">· {{ $row->variant_name }}</span>@endif</td><td>{{ $row->sku }}</td><td>{{ $row->quantity_sold }}</td><td class="text-right tabular-nums">{{ number_format($row->sales_amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin datos') }}</td></tr>@endforelse</tbody>
            </table></div>
            <p class="mt-2 text-xs text-gray-500">{{ __('Importes por artículo después del descuento de línea y antes de distribuir descuentos globales del pedido. Se muestran separados por moneda.') }}</p>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900 md:col-span-2">
            <h2 class="mb-1 text-base font-semibold">{{ __('Unidades vendidas por precio') }}</h2>
            <p class="mb-3 text-xs text-gray-500">{{ __('Cada fila conserva el precio que tenía el producto al registrar la venta. Cambiar el precio actual no modifica estos resultados.') }}</p>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[42rem] text-sm">
                    <thead><tr class="border-b text-left">
                        <th class="py-2">{{ __('Producto') }}</th>
                        <th>{{ __('SKU') }}</th>
                        <th class="text-right">{{ __('Precio de lista') }}</th>
                        <th class="text-right">{{ __('Precio cobrado') }}</th>
                        <th class="text-right">{{ __('Unidades') }}</th>
                        <th class="text-right">{{ __('Importe') }}</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($salesByPrice as $row)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2">{{ $row->product_name }} @if($row->variant_name)<span class="text-xs text-gray-500">· {{ $row->variant_name }}</span>@endif</td>
                                <td>{{ $row->sku }}</td>
                                <td class="text-right tabular-nums">{{ number_format($row->catalog_price_amount / 100, 2) }} {{ $row->currency }}</td>
                                <td class="text-right tabular-nums">{{ number_format($row->sold_unit_price_amount / 100, 2) }} {{ $row->currency }}</td>
                                <td class="text-right tabular-nums font-semibold">{{ number_format($row->quantity_sold, 0) }}</td>
                                <td class="text-right tabular-nums">{{ number_format($row->sales_amount / 100, 2) }} {{ $row->currency }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-4 text-center text-gray-500">{{ __('Sin datos') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-xs text-gray-500">{{ __('El precio cobrado refleja descuentos de línea. Los descuentos globales del pedido se muestran en el resumen de ventas.') }}</p>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Ventas por categoría') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Categoría') }}</th><th>{{ __('Moneda') }}</th><th>{{ __('Unidades') }}</th><th class="text-right">{{ __('Importe') }}</th></tr></thead>
                <tbody>@forelse ($salesByCategory as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->category_name }}</td><td>{{ $row->currency }}</td><td>{{ $row->quantity_sold }}</td><td class="text-right tabular-nums">{{ number_format($row->sales_amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin datos') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Ventas por marca') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Marca') }}</th><th>{{ __('Moneda') }}</th><th>{{ __('Unidades') }}</th><th class="text-right">{{ __('Importe') }}</th></tr></thead>
                <tbody>@forelse ($salesByBrand as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->brand_name }}</td><td>{{ $row->currency }}</td><td>{{ $row->quantity_sold }}</td><td class="text-right tabular-nums">{{ number_format($row->sales_amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin datos') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <div class="col-span-full border-b border-gray-200 pb-1 pt-3 text-xs font-bold uppercase tracking-wider text-gray-500 dark:border-gray-800">{{ __('Devoluciones y control de caja') }}</div>
        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Reembolsos por almacén') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Almacén') }}</th><th>{{ __('Moneda') }}</th><th>{{ __('Cantidad') }}</th><th class="text-right">{{ __('Reembolsado') }}</th></tr></thead>
                <tbody>@forelse ($refundsByWarehouse as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->warehouse_name }}</td><td>{{ $row->currency }}</td><td>{{ $row->refunds_count }}</td><td class="text-right tabular-nums">{{ number_format($row->amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin reembolsos') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Diferencias de caja') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Moneda') }}</th><th>{{ __('Cierres') }}</th><th class="text-right">{{ __('Diferencia neta') }}</th><th class="text-right">{{ __('Diferencia absoluta') }}</th></tr></thead>
                <tbody>@forelse ($cashDiscrepancies as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->currency }}</td><td>{{ $row->sessions_count }}</td><td class="text-right tabular-nums">{{ number_format($row->difference_amount / 100, 2) }} {{ $row->currency }}</td><td class="text-right tabular-nums">{{ number_format($row->absolute_difference_amount / 100, 2) }} {{ $row->currency }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('No hay arqueos cerrados en el período') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Sesiones de caja y arqueos') }}</h2>
            <div class="max-h-[28rem] overflow-auto overscroll-contain"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Terminal') }}</th><th>{{ __('Turno') }}</th><th>{{ __('Apertura') }}</th><th>{{ __('Cajero') }}</th><th>{{ __('Aprobó cierre') }}</th><th>{{ __('Estado') }}</th><th class="text-right">{{ __('Diferencia') }}</th></tr></thead>
                <tbody>@forelse ($sessions as $session)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $session->terminal?->name ?? '—' }}</td><td>{{ $session->shift_label ?: '—' }}</td><td>{{ $session->opened_at?->format('d/m/Y H:i') }}</td><td>{{ $session->opener?->name ?? '—' }}</td><td>{{ $session->closeApprover?->name ?? '—' }}</td><td>{{ __($session->status) }} @if($session->close_requested_at && !$session->closed_at)<span class="text-xs text-amber-600">· {{ __('Pendiente de aprobación') }}</span>@endif</td><td class="text-right tabular-nums">{{ $session->difference_amount === null ? '—' : number_format($session->difference_amount / 100, 2).' '.$session->currency }}</td></tr>
                @empty <tr><td colspan="7" class="py-4 text-center text-gray-500">{{ __('Sin sesiones') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Movimientos de inventario') }}</h2>
            <div class="max-h-[28rem] overflow-auto overscroll-contain"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Almacén') }}</th><th>{{ __('Producto') }}</th><th>{{ __('Tipo') }}</th><th class="text-right">{{ __('Variación') }}</th></tr></thead>
                <tbody>@forelse ($inventoryMovements as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ $row->inventory?->warehouse?->name ?? '—' }}</td><td>{{ $row->inventory?->variant?->name ?? $row->inventory?->product?->name ?? '—' }}</td><td>{{ __($row->type) }}</td><td class="text-right tabular-nums">{{ $row->quantity_delta }}</td></tr>
                @empty <tr><td colspan="4" class="py-4 text-center text-gray-500">{{ __('Sin movimientos') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>

        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="mb-3 text-base font-semibold">{{ __('Transferencias por estado') }}</h2>
            <div class="overflow-x-auto"><table class="w-full min-w-[30rem] text-sm">
                <thead><tr class="border-b text-left"><th class="py-2">{{ __('Estado') }}</th><th class="text-right">{{ __('Cantidad') }}</th></tr></thead>
                <tbody>@forelse ($transfers as $row)
                    <tr class="border-b border-gray-100 dark:border-gray-800"><td class="py-2">{{ __($row->status) }}</td><td class="text-right">{{ $row->transfers_count }}</td></tr>
                @empty <tr><td colspan="2" class="py-4 text-center text-gray-500">{{ __('Sin transferencias') }}</td></tr>@endforelse</tbody>
            </table></div>
        </section>
    </div>
</x-filament-panels::page>
