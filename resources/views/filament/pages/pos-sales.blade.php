<x-filament-panels::page>
    @php($session = $this->currentSession())
    @php($sessions = $this->openSessions())
    @php($products = $this->products())
    @php($categories = $this->categories())
    @php($cartItems = $this->cartItems())
    @php($methods = $this->cashPaymentMethods())
    @php($elToqueRates = $this->elToqueRates())

    <div class="space-y-5">
        @if ($lastOrderNumber)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm">
                <div class="flex items-center gap-2 text-emerald-700 dark:text-emerald-300">
                    <x-heroicon-o-check-circle class="h-5 w-5" />
                    <span>{{ __('Última venta registrada: :number', ['number' => $lastOrderNumber]) }}</span>
                </div>
                <a href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('index') }}" class="text-sm font-semibold underline">{{ __('Ver pedidos y recibos') }}</a>
            </div>
        @endif

        @if (! $session)
            <section class="mx-auto max-w-2xl rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <div class="mb-5 flex items-center gap-3">
                    <div class="rounded-xl bg-amber-500/10 p-3 text-amber-500"><x-heroicon-o-calculator class="h-7 w-7" /></div>
                    <div>
                        <h2 class="text-xl font-semibold">{{ __('Preparar caja para vender') }}</h2>
                        <p class="text-sm text-gray-500">{{ __('Selecciona el terminal, la moneda y el fondo inicial.') }}</p>
                    </div>
                </div>
                @if ($this->availableTerminals()->isEmpty())
                    <div class="rounded-xl bg-amber-500/10 p-4 text-sm text-amber-800 dark:text-amber-200">
                        {{ __('No tienes terminales activos autorizados. Solicita al administrador acceso POS al almacén y verifica la configuración del terminal.') }}
                    </div>
                @else
                    <form wire:submit="openCashSession" class="space-y-4">
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Terminal') }}</label>
                            <select id="pos-terminal" wire:model="terminalId" class="fi-input w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950" required>
                                <option value="">{{ __('Selecciona un terminal') }}</option>
                                @foreach ($this->availableTerminals() as $terminal)
                                    <option value="{{ $terminal->id }}">{{ $terminal->name }} · {{ $terminal->location->name }} · {{ $terminal->warehouse->name }}</option>
                                @endforeach
                            </select>
                            @error('terminalId') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block text-sm font-medium">{{ __('Moneda') }}
                                <select wire:model="openingCurrency" class="fi-input mt-1 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                                    <option value="CUP">CUP</option><option value="USD">USD</option><option value="EUR">EUR</option>
                                </select>
                            </label>
                            <label class="block text-sm font-medium">{{ __('Fondo inicial') }}
                                <input type="number" min="0" step="0.01" wire:model="openingAmount" class="fi-input mt-1 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                                @error('openingAmount') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                            </label>
                            <label class="block text-sm font-medium">{{ __('Turno / jornada') }}
                                <input type="text" maxlength="120" wire:model="shiftLabel" placeholder="{{ __('Ej. Mañana · Turno 1') }}" class="fi-input mt-1 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                            </label>
                        </div>
                        <button type="submit" class="fi-btn fi-btn-color-primary w-full justify-center" wire:loading.attr="disabled">
                            <x-heroicon-o-lock-open class="h-4 w-4" /> {{ __('Abrir caja y comenzar') }}
                        </button>
                    </form>
                @endif
            </section>
        @else
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-500/30 bg-gradient-to-r from-gray-950 to-gray-900 px-4 py-4 text-white shadow-lg">
                <div class="flex items-center gap-3">
                    <div class="rounded-xl bg-amber-400/15 p-3 text-amber-300"><x-heroicon-o-shopping-bag class="h-6 w-6" /></div>
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-amber-300">{{ __('Clásico Dubai · Punto de venta') }}</p>
                        <h2 class="text-lg font-semibold">{{ $session->terminal->name }}</h2>
                        <p class="text-xs text-gray-300">{{ $session->terminal->location->name }} · {{ $session->terminal->warehouse->name }} · {{ $session->shift_label ?: __('Turno sin nombre') }}</p>
                        @if (($cashLimit = $session->terminal->cashLimitFor($session->currency)) !== null)
                            <p class="mt-1 text-[11px] text-amber-200">{{ __('Límite de efectivo') }}: {{ number_format($cashLimit / 100, 2) }} {{ $session->currency }}</p>
                        @endif
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <div class="w-[220px] min-w-[220px] shrink-0 rounded-xl border border-amber-400/25 bg-gray-950/80 px-4 py-3 shadow-sm">
                        <div class="mb-2 flex items-center justify-between gap-3 border-b border-white/10 pb-2">
                            <div class="flex items-center gap-2">
                                <span class="inline-flex h-2 w-2 rounded-full {{ ($elToqueRates['stale'] ?? false) ? 'bg-amber-400' : 'bg-emerald-400' }}"></span>
                                <p class="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-300">{{ __('elTOQUE · tasas') }}</p>
                            </div>
                            <span class="text-[9px] font-medium uppercase tracking-wide text-gray-500">{{ __('Referencia') }}</span>
                        </div>
                        @if ($elToqueRates['available'])
                            <div class="space-y-1.5">
                                @foreach (['USD', 'EUR', 'MLC'] as $code)
                                    @if (isset($elToqueRates['rates'][$code]))
                                        <div class="flex w-full items-center justify-between gap-4 whitespace-nowrap">
                                            <span class="shrink-0 text-xs font-semibold tracking-wide text-gray-300">{{ $code }}</span>
                                            <span class="shrink-0 text-right text-sm font-bold tabular-nums text-white">{{ number_format((float) $elToqueRates['rates'][$code], 2) }}</span>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                            <p class="mt-2 border-t border-white/10 pt-2 text-[9px] text-gray-500">{{ __('Actualizado') }} {{ $elToqueRates['updated_at'] }}</p>
                            @if ($elToqueRates['stale'] ?? false)
                                <p class="mt-1 text-[9px] font-semibold text-amber-300">{{ __('Tasa anterior · elTOQUE no responde; se conserva el último valor válido.') }}</p>
                            @endif
                        @elseif (! $elToqueRates['configured'])
                            <p class="text-[11px] text-amber-200">{{ __('Configura ELTOQUE_API_TOKEN') }}</p>
                        @else
                            <p class="text-[11px] text-gray-400">{{ __('Tasas no disponibles · reintentar en unos minutos') }}</p>
                        @endif
                    </div>
                    @if ($sessions->count() > 1)
                        <select wire:model.live="cashSessionId" class="rounded-lg border border-white/20 bg-gray-900 px-3 py-2 text-sm text-white">
                            @foreach ($sessions as $openSession)
                                <option value="{{ $openSession->id }}">{{ $openSession->terminal->name }} · {{ $openSession->currency }}</option>
                            @endforeach
                        </select>
                    @endif
                    <div class="rounded-lg border border-white/15 bg-white/5 px-3 py-2 text-right">
                        <p class="text-[11px] uppercase tracking-wide text-gray-400">{{ __('Efectivo esperado') }}</p>
                        <p class="font-semibold tabular-nums">{{ $this->formatMoney($this->cashBalance($session), $session->currency) }}</p>
                    </div>
                    <span class="rounded-full bg-emerald-400/15 px-3 py-1 text-xs font-semibold text-emerald-300">{{ __('Caja abierta') }}</span>
                </div>
            </div>

            <div class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_390px]">
                <section class="min-w-0 space-y-4">
                    <div class="flex flex-col gap-3 sm:flex-row">
                        <label class="relative min-w-0 flex-1">
                            <x-heroicon-o-magnifying-glass class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400" />
                            <input type="search" wire:model.live.debounce.300ms="search" wire:keydown.enter.prevent="scanBarcode" x-ref="posSearch" placeholder="{{ __('Buscar por nombre o SKU…') }}" class="fi-input w-full rounded-xl border-gray-300 py-3 pl-10 dark:border-gray-700 dark:bg-gray-900">
                        </label>
                        <select wire:model.live="categoryId" class="fi-input rounded-xl border-gray-300 dark:border-gray-700 dark:bg-gray-900 sm:w-56">
                            <option value="">{{ __('Todas las categorías') }}</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-base font-semibold">{{ __('Catálogo mayorista') }}</h3>
                            <p class="text-xs text-gray-500">{{ __('Precios en :currency · Existencias del almacén de esta caja', ['currency' => $session->currency]) }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <label class="text-xs font-medium text-gray-500">{{ __('Cantidad rápida') }}
                                <input type="number" min="1" max="1000000" step="1" wire:model="bulkQuantity" class="fi-input mt-1 w-28 rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950" aria-label="{{ __('Cantidad rápida para agregar al carrito') }}">
                            </label>
                            <span class="self-end text-xs text-gray-500">{{ $products->count() }} / 60</span>
                        </div>
                    </div>

                    @if ($products->isEmpty())
                        <div class="rounded-2xl border border-dashed border-gray-300 px-6 py-12 text-center dark:border-gray-700">
                            <x-heroicon-o-cube class="mx-auto h-10 w-10 text-gray-400" />
                            <p class="mt-3 font-medium">{{ __('No hay productos para mostrar') }}</p>
                            <p class="mt-1 text-sm text-gray-500">{{ __('Prueba otra búsqueda o revisa los productos activos en esta moneda.') }}</p>
                        </div>
                    @else
                        <div class="grid grid-cols-2 gap-3 md:grid-cols-3 2xl:grid-cols-4">
                            @foreach ($products as $product)
                                @php($selectedVariant = $product->variants->firstWhere('id', $this->variantSelections[$product->id] ?? null))
                                @php($stock = $this->availableStock($product, $selectedVariant))
                                @php($price = (int) ($selectedVariant?->price_amount ?? $product->price_amount))
                                <article wire:key="pos-product-{{ $product->id }}" class="flex min-w-0 flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm transition hover:border-amber-400/60 hover:shadow-md dark:border-gray-800 dark:bg-gray-900">
                                    <div class="relative aspect-[5/4] overflow-hidden bg-gray-100 dark:bg-gray-800">
                                        @if ($this->productImage($product))
                                            <img src="{{ $this->productImage($product) }}" alt="{{ $product->images->first()?->alt_text ?: $product->name }}" loading="lazy" class="h-full w-full object-cover">
                                        @else
                                            <div class="flex h-full items-center justify-center text-gray-400"><x-heroicon-o-cube class="h-12 w-12" /></div>
                                        @endif
                                        @if ($stock !== null)
                                            <span class="absolute left-2 top-2 rounded-full bg-gray-950/80 px-2 py-1 text-[11px] font-semibold text-white">{{ __('Disponible: :quantity', ['quantity' => $stock]) }}</span>
                                        @else
                                            <span class="absolute left-2 top-2 rounded-full bg-gray-950/75 px-2 py-1 text-[11px] text-white">{{ __('Sin control de stock') }}</span>
                                        @endif
                                    </div>
                                    <div class="flex flex-1 flex-col p-3">
                                        <p class="mb-1 truncate text-[11px] text-gray-500">{{ $product->category?->name ?: __('Sin categoría') }} · {{ $product->sku }}</p>
                                        <h4 class="line-clamp-2 min-h-10 text-sm font-semibold">{{ $product->name }}</h4>
                                        <div class="mt-2">
                                            <p class="text-base font-bold text-amber-600 dark:text-amber-400">{{ $this->formatMoney($price, $product->currency) }}</p>
                                            @if ($product->currency === 'USD' && $this->usdPriceInCup($price) !== null)
                                                <p class="text-xs font-semibold text-emerald-600 dark:text-emerald-400">≈ {{ $this->formatMoney($this->usdPriceInCup($price), 'CUP') }}</p>
                                            @elseif ($product->currency === 'USD')
                                                <p class="text-xs text-gray-500">{{ __('Equivalente CUP no disponible') }}</p>
                                            @endif
                                        </div>
                                        @if ($product->variants->isNotEmpty())
                                            <select wire:model.live="variantSelections.{{ $product->id }}" class="fi-input mt-2 w-full rounded-lg border-gray-300 text-xs dark:border-gray-700 dark:bg-gray-950">
                                                <option value="">{{ __('Seleccionar variante') }}</option>
                                                @foreach ($product->variants as $variant)
                                                    <option value="{{ $variant->id }}">{{ $variant->name }} · {{ $this->formatMoney((int) ($variant->price_amount ?? $product->price_amount), $product->currency) }}</option>
                                                @endforeach
                                            </select>
                                        @endif
                                        <button type="button" wire:click="addProduct({{ $product->id }}, {{ $selectedVariant?->id ?? 'null' }}, {{ max(1, min(1000000, (int) $this->bulkQuantity)) }})" @disabled(($stock !== null && $stock < 1) || ($product->variants->isNotEmpty() && ! $selectedVariant)) wire:loading.attr="disabled" class="mt-3 inline-flex min-h-10 w-full items-center justify-center gap-2 rounded-lg bg-gray-950 px-3 py-2 text-xs font-semibold text-amber-300 transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-amber-500 dark:text-gray-950 dark:hover:bg-amber-400">
                                            <x-heroicon-o-plus class="h-4 w-4" /> {{ __('Agregar :quantity', ['quantity' => max(1, min(1000000, (int) $this->bulkQuantity))]) }}
                                        </button>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    @endif
                </section>

                <aside class="h-fit space-y-4 xl:sticky xl:top-4">
                    <section class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-800 dark:bg-gray-900">
                        <div class="flex items-center justify-between border-b border-gray-200 px-4 py-4 dark:border-gray-800">
                            <div>
                                <h3 class="font-semibold">{{ __('Venta actual') }}</h3>
                                <p class="text-xs text-gray-500">{{ count($cartItems) }} {{ __('artículos') }}</p>
                            </div>
                            <button type="button" wire:click="clearCart" class="text-xs font-medium text-danger-600 hover:underline" @disabled(empty($cartItems))>{{ __('Vaciar') }}</button>
                        </div>
                        <div class="max-h-[360px] space-y-3 overflow-y-auto p-4">
                            @forelse ($cartItems as $item)
                                <div wire:key="pos-cart-{{ $item['key'] }}" class="flex gap-3">
                                    <div class="h-14 w-14 shrink-0 overflow-hidden rounded-lg bg-gray-100 dark:bg-gray-800">
                                        @if ($item['product']->images->first())
                                            <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($item['product']->images->first()->path) }}" alt="" class="h-full w-full object-cover">
                                        @else
                                            <div class="flex h-full items-center justify-center text-gray-400"><x-heroicon-o-cube class="h-6 w-6" /></div>
                                        @endif
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <p class="line-clamp-2 text-sm font-medium">{{ $item['product']->name }}</p>
                                        @if ($item['variant']) <p class="text-xs text-gray-500">{{ $item['variant']->name }}</p> @endif
                                        <p class="mt-1 text-xs text-gray-500">{{ $this->formatMoney($item['price'], $session->currency) }}</p>
                                        <div class="mt-2 flex items-center gap-2">
                                            <button type="button" wire:click="updateQuantity('{{ $item['key'] }}', {{ $item['quantity'] - 1 }})" class="rounded-md border border-gray-300 px-2 py-1 text-sm dark:border-gray-700" @disabled($item['quantity'] <= 1)>−</button>
                                            <input type="number" min="1" max="1000000" step="1" value="{{ $item['quantity'] }}" wire:change="updateQuantity('{{ $item['key'] }}', $event.target.value)" class="fi-input w-24 rounded-md border-gray-300 px-2 py-1 text-center text-sm font-semibold tabular-nums dark:border-gray-700 dark:bg-gray-950" aria-label="{{ __('Cantidad') }}">
                                            <button type="button" wire:click="updateQuantity('{{ $item['key'] }}', {{ $item['quantity'] + 1 }})" class="rounded-md border border-gray-300 px-2 py-1 text-sm dark:border-gray-700">+</button>
                                            <button type="button" wire:click="removeProduct('{{ $item['key'] }}')" class="ml-auto text-gray-400 hover:text-danger-600" aria-label="{{ __('Eliminar producto') }}"><x-heroicon-o-trash class="h-4 w-4" /></button>
                                        </div>
                                    </div>
                                    <p class="shrink-0 text-sm font-semibold tabular-nums">{{ $this->formatMoney($item['total'], $session->currency) }}</p>
                                </div>
                            @empty
                                <div class="py-8 text-center">
                                    <x-heroicon-o-shopping-cart class="mx-auto h-9 w-9 text-gray-300" />
                                    <p class="mt-2 text-sm text-gray-500">{{ __('El carrito está vacío') }}</p>
                                    <p class="text-xs text-gray-400">{{ __('Agrega productos del catálogo para comenzar.') }}</p>
                                </div>
                            @endforelse
                        </div>
                        @if ($this->cartPricingWarnings() !== [])
                            <div class="mx-4 mt-3 space-y-1 rounded-lg border border-amber-500/30 bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-200">
                                @foreach ($this->cartPricingWarnings() as $pricingWarning)
                                    <p>{{ $pricingWarning }}</p>
                                @endforeach
                                <p>{{ __('La venta continuará al precio normal cuando la promoción no pueda aplicarse.') }}</p>
                            </div>
                        @endif
                        <div class="space-y-3 border-t border-gray-200 p-4 dark:border-gray-800">
                            <div class="flex items-center justify-between text-sm text-gray-500"><span>{{ __('Subtotal') }}</span><span class="font-semibold text-gray-950 dark:text-white">{{ $this->formatMoney($this->cartSubtotal(), $session->currency) }}</span></div>
                            @if (($this->cartOrderDiscount() + (int) $this->loyaltyRedemptionPreview()['discount_amount']) > 0)
                                <div class="flex items-center justify-between text-sm text-emerald-700 dark:text-emerald-300"><span>{{ __('Descuento de pedido y puntos') }}</span><span class="font-semibold">−{{ $this->formatMoney($this->cartOrderDiscount() + (int) $this->loyaltyRedemptionPreview()['discount_amount'], $session->currency) }}</span></div>
                            @endif
                            <div class="flex items-center justify-between border-t border-dashed border-gray-200 pt-3 text-base font-bold dark:border-gray-700"><span>{{ __('Total a cobrar') }}</span><span class="text-xl text-amber-600 dark:text-amber-400">{{ $this->formatMoney($this->cartTotal(), $session->currency) }}</span></div>
                            <div class="space-y-2 rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                                <label class="block text-xs font-semibold text-gray-600 dark:text-gray-300">{{ __('Cliente (opcional)') }}</label>
                                <input wire:model.live.debounce.300ms="customerSearch" placeholder="{{ __('Buscar cliente por nombre o correo') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                @if (! $customerUserId && $this->customerMatches()->isNotEmpty())
                                    <div class="max-h-40 space-y-1 overflow-y-auto">
                                        @foreach ($this->customerMatches() as $customer)
                                            <button type="button" wire:click="selectCustomer({{ $customer->id }})" class="flex w-full items-center justify-between rounded-lg px-2 py-2 text-left text-sm hover:bg-gray-100 dark:hover:bg-gray-800">
                                                <span><span class="block font-medium">{{ $customer->name }}</span><span class="text-xs text-gray-500">{{ $customer->email }}</span></span>
                                                <span class="text-xs text-amber-600">{{ __('Seleccionar') }}</span>
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                                @if (! $customerUserId && $this->frequentCustomers()->isNotEmpty())
                                    <div class="space-y-1 border-t border-gray-100 pt-2 dark:border-gray-700">
                                        <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">{{ __('Clientes frecuentes · últimos 90 días') }}</p>
                                        @foreach ($this->frequentCustomers() as $frequentCustomer)
                                            <button type="button" wire:click="selectCustomer({{ $frequentCustomer->id }})" class="flex w-full justify-between rounded-lg px-2 py-1.5 text-left text-xs hover:bg-gray-100 dark:hover:bg-gray-800">
                                                <span>{{ $frequentCustomer->name }}</span><span class="text-gray-500">{{ $frequentCustomer->pos_orders_count }} {{ __('ventas') }}</span>
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                                @if ($customerUserId)
                                    <div class="flex items-center justify-between rounded-lg bg-amber-50 p-2 text-xs dark:bg-amber-500/10">
                                        <span class="font-medium">{{ __('Cuenta vinculada') }} · {{ $customerEmail }}</span>
                                        <button type="button" wire:click="clearCustomer" class="font-semibold text-amber-700 dark:text-amber-300">{{ __('Quitar') }}</button>
                                    </div>
                                    <div class="space-y-2 rounded-lg border border-amber-500/30 bg-amber-50/60 p-3 dark:bg-amber-500/5">
                                        <div class="flex items-center justify-between text-xs">
                                            <span class="font-semibold text-gray-700 dark:text-gray-200">{{ __('Puntos disponibles') }}</span>
                                            <span class="font-bold text-amber-700 dark:text-amber-300">{{ number_format($this->loyaltyAvailablePoints()) }}</span>
                                        </div>
                                        @if ($this->loyaltyPointDebt() > 0)
                                            <p class="text-[11px] text-amber-700 dark:text-amber-300">{{ __('Saldo por compensar: :points puntos. No se puede canjear hasta compensarlo.', ['points' => number_format($this->loyaltyPointDebt())]) }}</p>
                                        @endif
                                            @if ($this->loyaltyExpiringPoints() > 0)
                                                <p class="text-[11px] font-medium text-amber-700 dark:text-amber-300">{{ __('Aviso: :points puntos de este cliente vencen en los próximos 30 días.', ['points' => number_format($this->loyaltyExpiringPoints())]) }}</p>
                                            @endif
                                        @if ($this->loyaltyAvailablePoints() >= 100)
                                            <label class="block text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Puntos que deseas canjear (mínimo 100)') }}
                                                <input type="number" min="0" step="1" wire:model.live.debounce.300ms="loyaltyPointsToRedeem" class="fi-input mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                            </label>
                                            @php($loyaltyPreview = $this->loyaltyRedemptionPreview())
                                            @if ($loyaltyPreview['error'])
                                                <p class="text-xs text-danger-600">{{ $loyaltyPreview['error'] }}</p>
                                            @elseif ($loyaltyPreview['discount_amount'] > 0)
                                                <p class="text-xs font-medium text-emerald-700 dark:text-emerald-300">{{ __('Descuento por puntos: :amount', ['amount' => $this->formatMoney($loyaltyPreview['discount_amount'], $session->currency)]) }}</p>
                                            @endif
                                            @error('loyaltyPointsToRedeem') <p class="text-xs text-danger-600">{{ $message }}</p> @enderror
                                            <p class="text-[11px] text-gray-500">{{ __('El canje está limitado al 20 % del subtotal después de promociones.') }}</p>
                                        @else
                                            <p class="text-[11px] text-gray-500">{{ __('Se necesitan al menos 100 puntos para canjear.') }}</p>
                                        @endif
                                    </div>
                                    <input wire:model="customerPhone" placeholder="{{ __('Teléfono para esta venta (opcional)') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    @if ($this->customerHistory()->isNotEmpty())
                                        <div class="space-y-1 border-t border-gray-100 pt-2 dark:border-gray-700">
                                            <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">{{ __('Últimas compras') }}</p>
                                            @foreach ($this->customerHistory() as $historyOrder)
                                                <div class="flex items-center justify-between gap-2 text-xs">
                                                    <span class="truncate">{{ $historyOrder->number }} · {{ $historyOrder->placed_at?->format('d/m/Y') }}</span>
                                                    <span class="font-medium">{{ $this->formatMoney((int) $historyOrder->total_amount, $historyOrder->currency) }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                @else
                                    <input wire:model="customerName" placeholder="{{ __('Nombre del cliente ocasional') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <input wire:model="customerPhone" placeholder="{{ __('Teléfono') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <input wire:model="customerEmail" type="email" placeholder="{{ __('Correo electrónico') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <button type="button" wire:click="registerCustomer" class="w-full rounded-lg bg-gray-900 px-3 py-2 text-sm font-semibold text-white hover:bg-gray-800 dark:bg-amber-500 dark:text-gray-950 dark:hover:bg-amber-400">{{ __('Crear y vincular cliente') }}</button>
                                @endif
                            </div>
                            <label class="block text-xs font-medium text-gray-500">{{ __('Método de cobro') }}
                                <select wire:model="paymentMethodId" class="fi-input mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    @foreach ($this->paymentMethods() as $method)
                                        <option value="{{ $method->id }}">{{ $method->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @if ($this->selectedPaymentMethod()?->driver === 'cash_on_delivery')
                                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="mixedPayment"> {{ __('Dividir pago entre efectivo y Zelle') }}</label>
                            @endif
                            @if ($mixedPayment)
                                <div class="space-y-2 rounded-xl border border-amber-500/30 bg-amber-50/50 p-3 dark:bg-amber-500/5">
                                    <label class="block text-xs font-medium">{{ __('Parte en efectivo') }}<input type="number" min="0.01" step="0.01" wire:model="mixedCashAmount" class="fi-input mt-1 w-full"></label>
                                    <label class="block text-xs font-medium">{{ __('Parte en Zelle') }}<input type="number" min="0.01" step="0.01" wire:model="mixedZelleAmount" class="fi-input mt-1 w-full"></label>
                                    <label class="block text-xs font-medium">{{ __('Efectivo entregado (opcional)') }}<input type="number" min="0.01" step="0.01" wire:model.live.debounce.250ms="cashReceivedAmount" class="fi-input mt-1 w-full"></label>
                                    @if ($this->cashTenderShortfall() !== null)
                                        <p class="text-sm font-semibold text-red-700 dark:text-red-300">{{ __('Efectivo insuficiente para la parte en efectivo') }}: {{ $this->formatMoney($this->cashTenderShortfall(), $session->currency) }}</p>
                                    @elseif ($this->cashChangePreview() !== null)
                                        <p class="text-sm font-semibold text-emerald-700 dark:text-emerald-300">{{ __('Cambio a devolver') }}: {{ $this->formatMoney($this->cashChangePreview(), $session->currency) }}</p>
                                    @endif
                                    <input wire:model="zelleSenderName" placeholder="{{ __('Nombre del remitente') }}" class="fi-input w-full">
                                    <input wire:model="zelleReference" placeholder="{{ __('Referencia Zelle') }}" class="fi-input w-full">
                                    <input type="date" wire:model="zelleTransferDate" class="fi-input w-full">
                                    <input type="file" wire:model="zelleProof" accept=".jpg,.jpeg,.png,.pdf" class="fi-input w-full">
                                    @foreach (['mixedCashAmount','mixedZelleAmount','cashReceivedAmount','zelleSenderName','zelleReference','zelleTransferDate','zelleProof'] as $field)
                                        @error($field) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    @endforeach
                                    <p class="text-xs text-gray-500">{{ __('La parte Zelle queda pendiente. La mercancía no se entrega hasta su aprobación.') }}</p>
                                </div>
                            @elseif ($this->selectedPaymentMethod()?->driver === 'cash_on_delivery')
                                <label class="block text-xs font-medium text-gray-500">{{ __('Moneda en la que paga el cliente') }}
                                    <select wire:model.live="cashTenderCurrency" class="fi-input mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                        @foreach (['CUP' => 'CUP', 'USD' => 'USD', 'EUR' => 'EUR'] as $currencyCode => $currencyName)
                                            <option value="{{ $currencyCode }}">{{ $currencyName }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <p class="text-xs text-gray-500">{{ __('Total a cobrar en efectivo') }}: {{ $this->formatMoney($this->cashDueInTenderCurrency(), $cashTenderCurrency) }}</p>
                                <label class="block text-xs font-medium text-gray-500">{{ __('Efectivo recibido (opcional; vacío = importe exacto)') }}
                                    <input type="number" min="0.01" step="0.01" wire:model.live.debounce.250ms="cashReceivedAmount" placeholder="{{ number_format($this->cashDueInTenderCurrency() / 100, 2, '.', '') }}" class="fi-input mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    @if ($this->cashTenderShortfall() !== null)
                                        <p class="mt-1 text-sm font-semibold text-red-700 dark:text-red-300">{{ __('Efectivo insuficiente') }}: {{ $this->formatMoney($this->cashTenderShortfall(), $cashTenderCurrency) }}</p>
                                    @elseif ($this->cashChangePreview() !== null)
                                        <p class="mt-1 text-sm font-semibold text-emerald-700 dark:text-emerald-300">{{ __('Cambio a devolver') }}: {{ $this->formatMoney($this->cashChangePreview(), $cashTenderCurrency) }}</p>
                                    @endif
                                    @error('cashReceivedAmount') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                                </label>
                            @elseif ($this->selectedPaymentMethod()?->driver === 'zelle_manual')
                                <div class="space-y-2 rounded-xl border border-amber-500/30 bg-amber-50/50 p-3 dark:bg-amber-500/5">
                                    <p class="text-xs font-semibold text-amber-700 dark:text-amber-300">{{ __('Pago Zelle · requiere validación antes de entregar') }}</p>
                                    <input wire:model="zelleSenderName" placeholder="{{ __('Nombre del remitente') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <input wire:model="zelleReference" placeholder="{{ __('Referencia de transferencia') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <input type="date" wire:model="zelleTransferDate" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <input type="file" wire:model="zelleProof" accept=".jpg,.jpeg,.png,.pdf" class="fi-input w-full text-sm">
                                    @error('zelleSenderName') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    @error('zelleReference') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    @error('zelleTransferDate') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    @error('zelleProof') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    <p class="text-xs text-gray-500">{{ __('El inventario quedará reservado. No se considera pagado hasta su aprobación.') }}</p>
                                </div>
                            @endif
                            <button type="button" wire:click="completeSale" wire:confirm="{{ __('¿Confirmas el cobro y registro de esta venta?') }}" wire:loading.attr="disabled" @disabled(empty($cartItems) || $this->paymentMethods()->isEmpty()) class="fi-btn fi-btn-color-primary w-full justify-center py-3 text-base font-bold disabled:opacity-50">
                                <x-heroicon-o-banknotes class="h-5 w-5" /> {{ __('Cobrar :total', ['total' => $this->formatMoney($this->cartTotal(), $session->currency)]) }} @if ($session->currency === 'USD' && $this->cartTotalInCup() !== null) · {{ $this->formatMoney($this->cartTotalInCup(), 'CUP') }} @endif
                            </button>
                            @error('cart') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                        </div>
                    </section>

                    <section class="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
                        <h3 class="mb-3 text-sm font-semibold">{{ __('Operaciones de caja') }}</h3>
                        <div class="space-y-3">
                            <section
                                wire:ignore
                                id="pos-hardware"
                                data-printer="{{ $session->terminal->printer_name }}"
                                data-drawer-enabled="{{ $session->terminal->cash_drawer_enabled ? '1' : '0' }}"
                                data-drawer-pin="{{ $session->terminal->cash_drawer_pin }}"
                                class="space-y-2 rounded-xl border border-gray-200 p-3 dark:border-gray-700"
                            >
                                <div class="flex items-center justify-between gap-2">
                                    <p class="text-xs font-semibold">{{ __('Periféricos · QZ Tray') }}</p>
                                    <span id="pos-hardware-status" class="text-[11px] text-gray-500">{{ __('No conectado') }}</span>
                                </div>
                                <p class="text-[11px] text-gray-500">{{ __('Impresora configurada: :printer', ['printer' => $session->terminal->printer_name ?: __('Sin configurar')]) }}</p>
                                <button type="button" id="pos-qz-connect" class="fi-btn fi-btn-color-gray w-full justify-center">{{ __('Conectar y probar impresora') }}</button>
                                @if ($session->terminal->cash_drawer_enabled && auth()->user()?->hasAdminPermission('pos_cash_sessions.update'))
                                    <button type="button" id="pos-qz-drawer" class="fi-btn fi-btn-color-warning w-full justify-center">{{ __('Abrir gaveta (prueba autorizada)') }}</button>
                                @elseif ($session->terminal->cash_drawer_enabled)
                                    <p class="text-xs text-warning-600">{{ __('Necesitas permiso de operaciones de caja para abrir la gaveta.') }}</p>
                                @endif
                                <p class="text-[10px] text-gray-500">{{ __('QZ Tray debe estar instalado y ejecutándose en esta computadora. La impresión no silenciosa puede solicitar confirmación.') }}</p>
                            </section>
                            <form wire:submit="recordCashMovement" class="space-y-2">
                                <select wire:model="cashMovementType" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <option value="cash_in">{{ __('Entrada de efectivo') }}</option>
                                    <option value="cash_out">{{ __('Salida de efectivo') }}</option>
                                </select>
                                <input type="number" min="0.01" step="0.01" wire:model="cashMovementAmount" placeholder="{{ __('Importe') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950" required>
                                <input wire:model="cashMovementNote" placeholder="{{ __('Motivo del movimiento') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950" required>
                                <button type="submit" class="fi-btn fi-btn-color-gray w-full justify-center">{{ __('Registrar movimiento') }}</button>
                            </form>
                            <div class="border-t border-gray-200 pt-3 dark:border-gray-800">
                                <form wire:submit="closeCashSession" class="space-y-2">
                                    <label class="block text-xs font-medium text-gray-500">{{ __('Efectivo contado al cierre') }}</label>
                                    <input type="number" min="0" step="0.01" wire:model="countedCashAmount" placeholder="0.00" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950" required>
                                    <input wire:model="closingNote" placeholder="{{ __('Observaciones del cierre') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    @if ($session->terminal->supervised_closing)
                                        <p class="text-xs text-amber-600 dark:text-amber-300">{{ __('El efectivo contado se enviará a un supervisor. La caja permanecerá bloqueada hasta su aprobación.') }}</p>
                                    @endif
                                    <button type="submit" wire:confirm="{{ $session->terminal->supervised_closing ? __('¿Enviar el cierre a aprobación de un supervisor?') : __('¿Cerrar la caja y registrar el arqueo?') }}" class="fi-btn fi-btn-color-danger w-full justify-center">{{ $session->terminal->supervised_closing ? __('Solicitar cierre supervisado') : __('Cerrar caja y arquear') }}</button>
                                </form>
                            </div>
                        </div>
                    </section>
                </aside>
            </div>
        @endif
    </div>
    <script src="https://cdn.jsdelivr.net/npm/qz-tray@2.3.0/qz-tray.js"></script>
    <script>
        (() => {
            const root = document.getElementById('pos-hardware');
            if (!root || root.dataset.qzBound === '1') return;
            root.dataset.qzBound = '1';

            const status = root.querySelector('#pos-hardware-status');
            const connectButton = root.querySelector('#pos-qz-connect');
            const drawerButton = root.querySelector('#pos-qz-drawer');
            const printerName = (root.dataset.printer || '').trim();
            const drawerEnabled = root.dataset.drawerEnabled === '1';
            const drawerPin = Number(root.dataset.drawerPin || 0);
            let connected = false;

            const connect = async () => {
                if (!window.qz) throw new Error('No se pudo cargar la biblioteca QZ Tray.');
                if (!connected) {
                    await qz.websocket.connect({ retries: 2, delay: 1 });
                    connected = true;
                }
                return connected;
            };

            connectButton?.addEventListener('click', async () => {
                try {
                    status.textContent = 'Conectando…';
                    await connect();
                    if (!printerName) {
                        status.textContent = 'QZ Tray conectado · configura una impresora';
                        return;
                    }
                    const printer = await qz.printers.find(printerName);
                    const config = qz.configs.create(printer, { encoding: 'CP1252' });
                    await qz.print(config, [
                        '\x1B\x40',
                        '\x1B\x61\x01',
                        'CLÁSICO DUBAI\n',
                        'PRUEBA DE IMPRESIÓN POS\n',
                        new Date().toLocaleString() + '\n',
                        '\n\n\n',
                        '\x1D\x56\x00'
                    ]);
                    status.textContent = 'Impresora conectada · prueba enviada';
                } catch (error) {
                    connected = false;
                    status.textContent = 'Error: ' + (error?.message || error);
                }
            });

            drawerButton?.addEventListener('click', async () => {
                if (!drawerEnabled) return;
                try {
                    status.textContent = 'Abriendo gaveta…';
                    await connect();
                    if (!printerName) throw new Error('Configura primero la impresora del terminal.');
                    const printer = await qz.printers.find(printerName);
                    const config = qz.configs.create(printer);
                    const pulse = drawerPin === 1
                        ? '\x1B\x70\x01\x19\xFA'
                        : '\x1B\x70\x00\x19\xFA';
                    await qz.print(config, [pulse]);
                    status.textContent = 'Comando de apertura enviado';
                } catch (error) {
                    connected = false;
                    status.textContent = 'Error: ' + (error?.message || error);
                }
            });

            const openCashDrawer = async (printer, pin) => {
                if (!window.qz) throw new Error('QZ Tray no está disponible.');
                if (!connected) {
                    await qz.websocket.connect({ retries: 2, delay: 1 });
                    connected = true;
                }
                const targetPrinter = await qz.printers.find(printer);
                const config = qz.configs.create(targetPrinter);
                const pulse = Number(pin) === 1
                    ? '\x1B\x70\x01\x19\xFA'
                    : '\x1B\x70\x00\x19\xFA';
                await qz.print(config, [pulse]);
                if (status) status.textContent = 'Gaveta abierta tras operación en efectivo';
            };

            const bindLivewireDrawerEvent = () => {
                if (!window.Livewire?.on) return false;
                window.Livewire.on('pos-cash-drawer-open', async (event) => {
                    try {
                        await openCashDrawer(event.printer, event.pin);
                    } catch (error) {
                        if (status) status.textContent = 'No se pudo abrir la gaveta: ' + (error?.message || error);
                    }
                });
                return true;
            };

            if (!bindLivewireDrawerEvent()) {
                document.addEventListener('livewire:init', bindLivewireDrawerEvent, { once: true });
            }
        })();
    </script>
</x-filament-panels::page>
