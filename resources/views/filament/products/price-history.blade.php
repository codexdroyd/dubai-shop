<div class="space-y-3">
    <p class="text-sm text-gray-500">{{ __('Se muestran los últimos 100 cambios registrados. Las ventas anteriores conservan el precio guardado en su ticket.') }}</p>
    <div class="overflow-x-auto">
        <table class="w-full min-w-[38rem] text-sm">
            <thead>
                <tr class="border-b text-left text-xs uppercase tracking-wide text-gray-500">
                    <th class="py-2 pr-3">{{ __('Fecha efectiva') }}</th>
                    <th class="py-2 pr-3">{{ __('Variante / SKU') }}</th>
                    <th class="py-2 pr-3">{{ __('Precio anterior') }}</th>
                    <th class="py-2 pr-3">{{ __('Precio nuevo') }}</th>
                    <th class="py-2">{{ __('Usuario') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($history as $entry)
                    <tr class="border-b border-gray-100 dark:border-gray-800">
                        <td class="py-2 pr-3 whitespace-nowrap">{{ $entry->effective_at?->format('d/m/Y H:i:s') }}</td>
                        <td class="py-2 pr-3">{{ $entry->variant_name ?: $entry->sku ?: '—' }}</td>
                        <td class="py-2 pr-3 tabular-nums">
                            @if ($entry->previous_price_amount !== null)
                                {{ number_format($entry->previous_price_amount / 100, 2) }} {{ $entry->previous_currency }}
                            @else
                                —
                            @endif
                        </td>
                        <td class="py-2 pr-3 font-semibold tabular-nums">{{ number_format($entry->new_price_amount / 100, 2) }} {{ $entry->currency }}</td>
                        <td class="py-2">{{ $entry->changedBy?->name ?? __('Sistema') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-5 text-center text-gray-500">{{ __('Todavía no hay cambios de precio registrados.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
