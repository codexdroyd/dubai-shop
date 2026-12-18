<x-filament-panels::page>
    @php($session = $this->currentSession())
    @php($sessions = $this->openSessions())
    @php($products = $this->products())
    @php($categories = $this->categories())
    @php($cartItems = $this->cartItems())
    @php($methods = $this->cashPaymentMethods())
    @php($elToqueRates = $this->elToqueRates())

    <div class="pos-tablet space-y-3">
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
                        <p class="text-sm text-gray-500">{{ __('Selecciona el terminal y el fondo inicial en CUP. Puedes cobrar ventas en CUP o USD.') }}</p>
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
                            <select id="pos-terminal" wire:model="terminalId" class="fi-input pos-select w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950" required>
                                <option value="">{{ __('Selecciona un terminal') }}</option>
                                @foreach ($this->availableTerminals() as $terminal)
                                    <option value="{{ $terminal->id }}">{{ $terminal->name }} · {{ $terminal->location->name }} · {{ $terminal->warehouse->name }}</option>
                                @endforeach
                            </select>
                            @error('terminalId') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block text-sm font-medium">{{ __('Fondo inicial CUP') }}
                                <input type="number" min="0" step="0.01" wire:model="openingAmountCUP" class="fi-input mt-1 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                                @error('openingAmountCUP') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                            </label>
                            <label class="block text-sm font-medium">{{ __('Fondo inicial USD') }}
                                <input type="number" min="0" step="0.01" wire:model="openingAmountUSD" class="fi-input mt-1 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                                @error('openingAmountUSD') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                            </label>
                        </div>
                        <label class="block text-sm font-medium">{{ __('Turno / jornada') }}
                                <input type="text" maxlength="120" wire:model="shiftLabel" placeholder="{{ __('Ej. Mañana · Turno 1') }}" class="fi-input mt-1 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                            </label>
                        <button type="submit" class="fi-btn fi-btn-color-primary w-full justify-center" wire:loading.attr="disabled">
                            <x-heroicon-o-lock-open class="h-4 w-4" /> {{ __('Abrir caja y comenzar') }}
                        </button>
                    </form>
                @endif
            </section>
        @else
            <div class="pos-workspace grid items-start gap-3 md:grid-cols-[minmax(0,1fr)_300px] xl:grid-cols-[minmax(0,1fr)_340px]">
                <section class="pos-catalog min-w-0 space-y-2">
                                <header class="pos-info-header grid min-w-0 grid-cols-1 gap-2 rounded-xl border border-amber-500/30 bg-gradient-to-r from-gray-950 to-gray-900 p-2 text-white shadow-lg">
                    <div class="pos-header-identity flex min-w-0 items-center gap-2">
                        <div class="shrink-0 rounded-lg bg-amber-400/15 p-2 text-amber-300"><x-heroicon-o-shopping-bag class="h-5 w-5" /></div>
                        <div class="min-w-0 flex-1">
                            <p class="text-[10px] font-semibold uppercase tracking-wide text-amber-300">{{ __('Clásico Dubai · POS') }}</p>
                            <h2 class="truncate text-sm font-semibold leading-tight">{{ $session->terminal->name }}</h2>
                            <p class="truncate text-[10px] text-gray-300">{{ $session->terminal->location->name }} · {{ $session->terminal->warehouse->name }}</p>
                            <p class="truncate text-[10px] text-gray-400">{{ $session->shift_label ?: __('Turno sin nombre') }}
                                @if (($cashLimit = $session->terminal->cashLimitFor($session->currency)) !== null)
                                    <span class="text-amber-200"> · {{ __('Límite') }}: {{ number_format($cashLimit / 100, 2) }} {{ $session->currency }}</span>
                                @endif
                            </p>
                            @if ($sessions->count() > 1)
                                <select wire:model.live="cashSessionId" aria-label="{{ __('Seleccionar caja') }}" class="pos-select mt-1 max-w-full rounded-md border border-white/20 bg-gray-900 px-2 py-1 text-[10px] text-white">
                                    @foreach ($sessions as $openSession)
                                        <option value="{{ $openSession->id }}">{{ $openSession->terminal->name }} · {{ $openSession->currency }}</option>
                                    @endforeach
                                </select>
                            @endif
                        </div>
                    </div>

                    <div class="pos-header-actions flex flex-wrap items-center justify-end gap-1.5">
                        @if (auth()->user()?->hasAdminPermission('orders.view'))
                            <a href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('index') }}" class="inline-flex items-center gap-1.5 rounded-lg border border-white/20 bg-white/10 px-2.5 py-2 text-[10px] font-semibold text-white transition hover:bg-white/20">
                                <x-heroicon-o-clipboard-document-list class="h-3.5 w-3.5" />
                                {{ __('Historial') }}
                            </a>
                        @endif
                        <button type="button" data-pwa-install hidden class="rounded-lg border border-amber-300/30 bg-amber-300/10 px-2.5 py-2 text-[10px] font-semibold text-amber-100 transition hover:bg-amber-300/20" aria-label="{{ __('Instalar aplicación') }}">
                            Instalar
                        </button>
                        <button type="button" data-pos-fullscreen class="rounded-lg border border-white/20 bg-white/10 px-2.5 py-2 text-[10px] font-semibold text-white transition hover:bg-white/20" aria-pressed="false">
                            Pantalla completa
                        </button>
                    </div>

                    <div class="pos-header-metrics grid min-w-0 grid-cols-2 gap-2">
                        <section aria-label="{{ __('Tasa de cambio elTOQUE') }}" class="pos-header-rate flex min-w-0 flex-col justify-center rounded-lg border border-amber-400/25 bg-gray-950/80 px-3 py-2">
                            <div class="flex items-center gap-1.5">
                                <span class="inline-flex h-2 w-2 shrink-0 rounded-full {{ ($elToqueRates['stale'] ?? false) ? 'bg-amber-400' : (($elToqueRates['available'] ?? false) ? 'bg-emerald-400' : 'bg-red-400') }}"></span>
                                <p class="text-[10px] font-bold uppercase tracking-wider text-amber-300">{{ __('elTOQUE · USD/CUP') }}</p>
                            </div>
                            @if ($elToqueRates['available'] && isset($elToqueRates['rates']['USD']))
                                <p class="mt-1 whitespace-nowrap text-lg font-extrabold leading-none tabular-nums">{{ number_format((float) $elToqueRates['rates']['USD'], 2) }} <span class="text-[10px] font-semibold text-amber-300">CUP</span></p>
                                <p class="mt-1 truncate text-[9px] text-gray-400">{{ __('Actualizada') }} · {{ $elToqueRates['updated_at'] }}</p>
                                @if ($elToqueRates['stale'] ?? false)
                                    <p class="text-[9px] font-medium text-amber-300">{{ __('Dato en caché') }}</p>
                                @endif
                            @elseif (! $elToqueRates['configured'])
                                <p class="mt-1 text-xs font-semibold text-amber-200">{{ __('Tasa no configurada') }}</p>
                                <p class="text-[9px] text-gray-400">{{ __('Configura ELTOQUE_API_TOKEN') }}</p>
                            @else
                                <p class="mt-1 text-xs font-semibold text-gray-300">{{ __('Tasa no disponible') }}</p>
                                <p class="text-[9px] text-gray-500">{{ __('Se reintentará automáticamente') }}</p>
                            @endif
                        </section>

                        <section aria-label="{{ __('Efectivo esperado por moneda') }}" class="pos-header-cash flex min-w-0 flex-col justify-center rounded-lg border border-white/15 bg-white/5 px-3 py-2">
                            <p class="text-[10px] font-semibold uppercase tracking-wider text-gray-400">{{ __('Efectivo esperado') }}</p>
                            @php($expectedCashByCurrency = $this->cashBalanceByCurrency($session))
                            <div class="mt-1 flex items-baseline justify-between gap-2">
                                <span class="text-[10px] font-bold text-emerald-300">USD</span>
                                <span class="truncate text-sm font-bold tabular-nums">{{ $this->formatMoney($expectedCashByCurrency['USD'] ?? 0, 'USD') }}</span>
                            </div>
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="text-[10px] font-bold text-amber-300">CUP</span>
                                <span class="truncate text-sm font-bold tabular-nums">{{ $this->formatMoney($expectedCashByCurrency['CUP'] ?? 0, 'CUP') }}</span>
                            </div>
                        </section>

                        <div class="pos-header-status col-span-2 flex items-center justify-between gap-2 rounded-lg border border-emerald-400/20 bg-emerald-400/10 px-3 py-1.5">
                            <span class="flex items-center gap-2 text-[10px] font-semibold text-emerald-300">
                                <span class="inline-flex h-2 w-2 rounded-full bg-emerald-400"></span>
                                {{ __('Caja abierta') }}
                            </span>
                            <span class="text-[9px] font-medium uppercase tracking-wider text-emerald-200/70">{{ __('Operativa') }}</span>
                        </div>
                    </div>
                </header>

                    <div class="flex gap-2">
                        <label class="relative min-w-0 flex-1">
                            <x-heroicon-o-magnifying-glass class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400" />
                            <input type="search" wire:model.live.debounce.300ms="search" wire:keydown.enter.prevent="scanBarcode" x-ref="posSearch" placeholder="{{ __('Buscar por nombre o SKU…') }}" class="fi-input w-full rounded-lg border-gray-300 py-2 pl-9 text-sm dark:border-gray-700 dark:bg-gray-900">
                        </label>
                        <select wire:model.live="categoryId" class="fi-input pos-select pos-category-select w-36 shrink-0 rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                            <option value="">{{ __('Todas las categorías') }}</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-base font-semibold">{{ __('Catálogo mayorista') }}</h3>
                            <p class="text-xs text-gray-500">{{ __('Precios en CUP y USD · Existencias del almacén de esta caja') }}</p>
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
                            <p class="mt-1 text-sm text-gray-500">{{ __('Prueba otra búsqueda o revisa los productos activos.') }}</p>
                        </div>
                    @else
                        <div class="pos-products grid grid-cols-2 gap-2 lg:grid-cols-3 2xl:grid-cols-4">
                            @foreach ($products as $product)
                                @php($selectedVariant = $product->variants->firstWhere('id', $this->variantSelections[$product->id] ?? null))
                                @php($stock = $this->availableStock($product, $selectedVariant))
                                @php($price = (int) ($selectedVariant?->price_amount ?? $product->price_amount))
                                <article wire:key="pos-product-{{ $product->id }}" class="flex min-w-0 flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm transition hover:border-amber-400/60 hover:shadow-md dark:border-gray-800 dark:bg-gray-900">
                                    <div class="relative aspect-[4/3] overflow-hidden bg-gray-100 dark:bg-gray-800">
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
                                    <div class="flex flex-1 flex-col p-2">
                                        <p class="mb-1 truncate text-[11px] text-gray-500">{{ $product->category?->name ?: __('Sin categoría') }} · {{ $product->sku }}</p>
                                        <h4 class="line-clamp-2 min-h-8 text-xs font-semibold leading-tight">{{ $product->name }}</h4>
                                        <div class="mt-1">
                                            <p class="text-base font-bold text-amber-600 dark:text-amber-400">{{ $this->formatMoney($price, $product->currency) }}</p>
                                            @if ($product->currency === 'USD' && $this->usdPriceInCup($price) !== null)
                                                <p class="text-xs font-semibold text-emerald-600 dark:text-emerald-400">≈ {{ $this->formatMoney($this->usdPriceInCup($price), 'CUP') }}</p>
                                            @elseif ($product->currency === 'USD')
                                                <p class="text-xs text-gray-500">{{ __('Equivalente CUP no disponible') }}</p>
                                            @endif
                                        </div>
                                        @if ($product->variants->isNotEmpty())
                                            <select wire:model.live="variantSelections.{{ $product->id }}" class="fi-input pos-select mt-2 w-full rounded-lg border-gray-300 text-xs dark:border-gray-700 dark:bg-gray-950">
                                                <option value="">{{ __('Seleccionar variante') }}</option>
                                                @foreach ($product->variants as $variant)
                                                    <option value="{{ $variant->id }}">{{ $variant->name }} · {{ $this->formatMoney((int) ($variant->price_amount ?? $product->price_amount), $product->currency) }}</option>
                                                @endforeach
                                            </select>
                                        @endif
                                        <button type="button" wire:click="addProduct({{ $product->id }}, {{ $selectedVariant?->id ?? 'null' }}, {{ max(1, min(1000000, (int) $this->bulkQuantity)) }})" @disabled(($stock !== null && $stock < 1) || ($product->variants->isNotEmpty() && ! $selectedVariant)) wire:loading.attr="disabled" class="mt-2 inline-flex min-h-9 w-full items-center justify-center gap-1 rounded-lg bg-gray-950 px-3 py-2 text-xs font-semibold text-amber-300 transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-amber-500 dark:text-gray-950 dark:hover:bg-amber-400">
                                            <x-heroicon-o-plus class="h-4 w-4" /> {{ __('Agregar :quantity', ['quantity' => max(1, min(1000000, (int) $this->bulkQuantity))]) }}
                                        </button>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    @endif
                </section>

                <aside class="pos-cart h-fit space-y-2 md:sticky md:top-2">
                    <section class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-800 dark:bg-gray-900">
                        <div class="flex items-center justify-between border-b border-gray-200 px-4 py-4 dark:border-gray-800">
                            <div>
                                <h3 class="font-semibold">{{ __('Venta actual') }}</h3>
                                <p class="text-xs text-gray-500">{{ count($cartItems) }} {{ __('artículos') }}</p>
                            </div>
                            <button type="button" wire:click="clearCart" class="text-xs font-medium text-danger-600 hover:underline" @disabled(empty($cartItems))>{{ __('Vaciar') }}</button>
                        </div>
                        <div class="pos-cart-items max-h-[30vh] space-y-2 overflow-y-auto p-3">
                            @forelse ($cartItems as $item)
                                <div wire:key="pos-cart-{{ $item['key'] }}" class="pos-cart-line flex gap-2 rounded-lg border border-gray-100 bg-gray-50/70 p-2 dark:border-gray-800 dark:bg-gray-950/40">
                                    <div class="h-10 w-10 shrink-0 overflow-hidden rounded-lg bg-gray-100 dark:bg-gray-800">
                                        @if ($item['product']->images->first())
                                            <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($item['product']->images->first()->path) }}" alt="" class="h-full w-full object-cover">
                                        @else
                                            <div class="flex h-full items-center justify-center text-gray-400"><x-heroicon-o-cube class="h-6 w-6" /></div>
                                        @endif
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <p class="line-clamp-2 text-sm font-medium">{{ $item['product']->name }}</p>
                                        @if ($item['variant']) <p class="text-xs text-gray-500">{{ $item['variant']->name }}</p> @endif
                                        <p class="mt-1 text-xs text-gray-500">{{ ($displayUnit = $this->cartDisplayLineAmount($item, true)) !== null ? $this->formatMoney($displayUnit, $this->cartDisplayCurrency()) : __('Tasa USD no disponible') }}</p>
                                        <div class="mt-1.5 flex items-center gap-1.5">
                                            <button type="button" wire:click="updateQuantity('{{ $item['key'] }}', {{ $item['quantity'] - 1 }})" class="rounded-md border border-gray-300 px-2 py-1 text-sm dark:border-gray-700" @disabled($item['quantity'] <= 1)>−</button>
                                            <input type="number" min="1" max="1000000" step="1" value="{{ $item['quantity'] }}" wire:change="updateQuantity('{{ $item['key'] }}', $event.target.value)" class="fi-input w-16 rounded-md border-gray-300 px-1 py-1 text-center text-xs font-semibold tabular-nums dark:border-gray-700 dark:bg-gray-950" aria-label="{{ __('Cantidad') }}">
                                            <button type="button" wire:click="updateQuantity('{{ $item['key'] }}', {{ $item['quantity'] + 1 }})" class="rounded-md border border-gray-300 px-2 py-1 text-sm dark:border-gray-700">+</button>
                                            <button type="button" wire:click="removeProduct('{{ $item['key'] }}')" class="ml-auto text-gray-400 hover:text-danger-600" aria-label="{{ __('Eliminar producto') }}"><x-heroicon-o-trash class="h-4 w-4" /></button>
                                        </div>
                                    </div>
                                    <p class="shrink-0 text-sm font-semibold tabular-nums">{{ ($displayLine = $this->cartDisplayLineAmount($item)) !== null ? $this->formatMoney($displayLine, $this->cartDisplayCurrency()) : '—' }}</p>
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
                        <div class="space-y-2 border-t border-gray-200 p-3 dark:border-gray-800">
                            <div class="flex items-center justify-between text-sm text-gray-500"><span>{{ __('Subtotal') }}</span><span class="font-semibold text-gray-950 dark:text-white">{{ ($displaySubtotal = $this->cartDisplayAmount($this->cartSubtotal())) !== null ? $this->formatMoney($displaySubtotal, $this->cartDisplayCurrency()) : '—' }}</span></div>
                            @if ($this->cartOrderDiscount() > 0)
                                <div class="flex items-center justify-between text-sm text-emerald-700 dark:text-emerald-300"><span>{{ __('Descuento de pedido') }}</span><span class="font-semibold">−{{ ($displayDiscount = $this->cartDisplayAmount($this->cartOrderDiscount())) !== null ? $this->formatMoney($displayDiscount, $this->cartDisplayCurrency()) : '—' }}</span></div>
                            @endif
                            <div class="flex items-center justify-between border-t border-dashed border-gray-200 pt-3 text-base font-bold dark:border-gray-700"><span>{{ __('Total a cobrar') }}</span><span class="text-xl text-amber-600 dark:text-amber-400">{{ ($displayTotal = $this->cartDisplayAmount($this->cartTotal())) !== null ? $this->formatMoney($displayTotal, $this->cartDisplayCurrency()) : '—' }}</span></div>
                            <label class="block text-xs font-medium text-gray-500">{{ __('Método de cobro') }}
                                <select wire:model="paymentMethodId" class="fi-input pos-select mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    @foreach ($this->paymentMethods() as $method)
                                        <option value="{{ $method->id }}">{{ $method->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @if ($this->selectedPaymentMethod()?->driver === 'cash_on_delivery')
                                <div class="space-y-2">
                                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="mixedCurrencyPayment"> {{ __('Dividir pago entre CUP y USD') }}</label>
                                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="mixedPayment"> {{ __('Dividir pago entre efectivo y Zelle') }}</label>
                                </div>
                            @endif
                            @if ($mixedCurrencyPayment)
                                @php($mixedPreview = $this->mixedCurrencySettlementPreview())
                                <div class="space-y-2 rounded-xl border border-sky-500/30 bg-sky-50/60 p-3 dark:bg-sky-500/5">
                                    <p class="text-xs font-semibold text-sky-800 dark:text-sky-200">{{ __('Introduce cuánto paga el cliente en cada moneda. Ambos importes se registrarán por separado en caja.') }}</p>
                                    <label class="block text-xs font-medium">{{ __('Parte en CUP') }}
                                        <input type="number" min="0.01" max="9999999.99" step="0.01" inputmode="decimal" wire:model.live.debounce.250ms="mixedCupAmount" class="fi-input mt-1 w-full">
                                        @error('mixedCupAmount') <span class="mt-1 block text-danger-600">{{ $message }}</span> @enderror
                                    </label>
                                    <label class="block text-xs font-medium">{{ __('Parte en USD') }}
                                        <input type="number" min="0.01" max="9999999.99" step="0.01" inputmode="decimal" wire:model.live.debounce.250ms="mixedUsdAmount" class="fi-input mt-1 w-full">
                                        @error('mixedUsdAmount') <span class="mt-1 block text-danger-600">{{ $message }}</span> @enderror
                                    </label>
                                    @if ($mixedPreview)
                                        <div class="rounded-lg bg-white/80 p-2 text-xs dark:bg-gray-900/80">
                                            <div class="flex justify-between gap-2"><span>{{ __('Tasa aplicada (elTOQUE + 10)') }}</span><strong>1 USD = {{ number_format($mixedPreview['rate'], 2) }} CUP</strong></div>
                                            <div class="mt-1 flex justify-between gap-2"><span>{{ __('Equivalente del pago') }}</span><strong>{{ $this->formatMoney($mixedPreview['total_equivalent'], $mixedPreview['sale_currency']) }}</strong></div>
                                            <div class="flex justify-between gap-2"><span>{{ __('Total de la venta') }}</span><strong>{{ $this->formatMoney($mixedPreview['sale_total'], $mixedPreview['sale_currency']) }}</strong></div>
                                            @if ($mixedPreview['difference'] === 0)
                                                <p class="mt-2 font-semibold text-emerald-700 dark:text-emerald-300">{{ __('Importes exactos: el pago coincide con el total.') }}</p>
                                            @elseif ($mixedPreview['difference'] > 0)
                                                <p class="mt-2 font-semibold text-red-700 dark:text-red-300">{{ __('El pago excede el total en') }} {{ $this->formatMoney($mixedPreview['difference'], $mixedPreview['sale_currency']) }}.</p>
                                            @else
                                                <p class="mt-2 font-semibold text-red-700 dark:text-red-300">{{ __('Falta por pagar') }} {{ $this->formatMoney(abs($mixedPreview['difference']), $mixedPreview['sale_currency']) }}.</p>
                                            @endif
                                        </div>
                                    @else
                                        <p class="text-xs font-semibold text-danger-600">{{ __('No hay una tasa vigente de elTOQUE. No se podrá confirmar el pago mixto.') }}</p>
                                    @endif
                                    @error('paymentDetails') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    <p class="text-xs text-gray-500">{{ __('El POS solo permitirá confirmar cuando la conversión redondeada a centavos coincida exactamente con el total. No se genera cambio entre monedas.') }}</p>
                                </div>
                            @elseif ($mixedPayment)
                                <div class="space-y-2 rounded-xl border border-amber-500/30 bg-amber-50/50 p-3 dark:bg-amber-500/5">
                                    <label class="block text-xs font-medium">{{ __('Parte en efectivo') }}<input type="number" min="0.01" step="0.01" wire:model="mixedCashAmount" class="fi-input mt-1 w-full"></label>
                                    <label class="block text-xs font-medium">{{ __('Parte en Zelle') }}<input type="number" min="0.01" step="0.01" wire:model="mixedZelleAmount" class="fi-input mt-1 w-full"></label>
                                    <label class="block text-xs font-medium">{{ __('Efectivo entregado (opcional)') }}<input type="number" min="0.01" step="0.01" wire:model.live.debounce.250ms="cashReceivedAmount" class="fi-input mt-1 w-full"></label>
                                    @if ($this->cashTenderShortfall() !== null)
                                        <p class="text-sm font-semibold text-red-700 dark:text-red-300">{{ __('Efectivo insuficiente para la parte en efectivo') }}: {{ $this->formatMoney($this->cashTenderShortfall(), $session->currency) }}</p>
                                    @elseif ($this->cashChangePreview() !== null)
                                        <p class="text-sm font-semibold text-emerald-700 dark:text-emerald-300">{{ __('Cambio a devolver') }}: {{ $this->formatMoney($this->cashChangePreview(), $session->currency) }}</p>
                                    @endif
                                    <input wire:model="zelleDescription" placeholder="{{ __('Descripción de la transferencia Zelle') }}" class="fi-input w-full">
                                    <input wire:model="zelleReference" placeholder="{{ __('Referencia Zelle') }}" class="fi-input w-full">
                                    <input type="date" wire:model="zelleTransferDate" class="fi-input w-full">
                                    <input type="file" wire:model="zelleProof" accept=".jpg,.jpeg,.png,.pdf" class="fi-input w-full">
                                    @foreach (['mixedCashAmount','mixedZelleAmount','cashReceivedAmount','zelleDescription','zelleReference','zelleTransferDate','zelleProof'] as $field)
                                        @error($field) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    @endforeach
                                    <p class="text-xs text-gray-500">{{ __('La parte Zelle queda pendiente. La mercancía no se entrega hasta su aprobación.') }}</p>
                                </div>
                            @elseif ($this->selectedPaymentMethod()?->driver === 'cash_on_delivery')
                                <label class="block text-xs font-medium text-gray-500">{{ __('Moneda en la que paga el cliente') }}
                                    <select wire:model.live="cashTenderCurrency" class="fi-input mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                        @foreach (['CUP' => 'CUP', 'USD' => 'USD'] as $currencyCode => $currencyName)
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
                                    <input wire:model="zelleDescription" placeholder="{{ __('Descripción de la transferencia Zelle') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <input wire:model="zelleReference" placeholder="{{ __('Referencia de transferencia') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <input type="date" wire:model="zelleTransferDate" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <input type="file" wire:model="zelleProof" accept=".jpg,.jpeg,.png,.pdf" class="fi-input w-full text-sm">
                                    @error('zelleDescription') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    @error('zelleReference') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    @error('zelleTransferDate') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    @error('zelleProof') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                    <p class="text-xs text-gray-500">{{ __('El inventario quedará reservado. No se considera pagado hasta su aprobación.') }}</p>
                                </div>
                            @endif
                            <button type="button" wire:click="completeSale" wire:confirm="{{ __('¿Confirmas el cobro y registro de esta venta?') }}" wire:loading.attr="disabled" @disabled(empty($cartItems) || $this->paymentMethods()->isEmpty()) class="fi-btn fi-btn-color-primary w-full justify-center py-3 text-base font-bold disabled:opacity-50">
                                <x-heroicon-o-banknotes class="h-5 w-5" /> {{ __('Cobrar :total', ['total' => ($buttonTotal = $this->cartDisplayAmount($this->cartTotal())) !== null ? $this->formatMoney($buttonTotal, $this->cartDisplayCurrency()) : __('Tasa USD no disponible')]) }}
                            </button>
                            @error('cart') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                        </div>
                    </section>

                    <section class="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
                        <h3 class="mb-3 text-sm font-semibold">{{ __('Operaciones de caja') }}</h3>
                        <div class="space-y-3">
                            <details
                                wire:ignore
                                id="pos-hardware"
                                data-printer="{{ $session->terminal->printer_name }}"
                                data-drawer-enabled="{{ $session->terminal->cash_drawer_enabled ? '1' : '0' }}"
                                data-drawer-pin="{{ $session->terminal->cash_drawer_pin }}"
                                class="rounded-xl border border-gray-200 dark:border-gray-700"
                            >
                                <summary class="flex cursor-pointer list-none items-center justify-between gap-2 rounded-xl px-3 py-3 text-sm font-semibold hover:bg-gray-50 dark:hover:bg-gray-800">
                                    <span class="flex items-center gap-2"><x-heroicon-o-printer class="h-4 w-4 text-gray-500" />{{ __('Configuración de impresoras y periféricos') }}</span>
                                    <span class="text-xs font-normal text-gray-500">{{ __('QZ Tray') }} <x-heroicon-o-chevron-down class="inline h-4 w-4" /></span>
                                </summary>
                                <div class="space-y-2 border-t border-gray-200 p-3 dark:border-gray-700">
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
                                </div>
                            </details>
                            <form wire:submit="recordCashMovement" class="space-y-2">
                                <select wire:model="cashMovementType" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                    <option value="cash_in">{{ __('Entrada de efectivo') }}</option>
                                    <option value="cash_out">{{ __('Salida de efectivo') }}</option>
                                </select>
                                <select wire:model="cashMovementCurrency" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950"><option value="CUP">CUP</option><option value="USD">USD</option></select>
                                <input type="number" min="0.01" step="0.01" wire:model="cashMovementAmount" placeholder="{{ __('Importe') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950" required>
                                <input wire:model="cashMovementNote" placeholder="{{ __('Motivo del movimiento') }}" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950" required>
                                <button type="submit" class="fi-btn fi-btn-color-gray w-full justify-center">{{ __('Registrar movimiento') }}</button>
                            </form>
                            <div class="border-t border-gray-200 pt-3 dark:border-gray-800">
                                <button type="button" onclick="document.getElementById('pos-cash-close-dialog').showModal()" class="fi-btn fi-btn-color-danger w-full justify-center">
                                    <x-heroicon-o-calculator class="h-4 w-4" />
                                    {{ __('Realizar arqueo y cerrar caja') }}
                                </button>
                            </div>

                            <dialog wire:ignore.self id="pos-cash-close-dialog" aria-labelledby="pos-cash-close-title" class="pos-cash-close-dialog m-auto w-[calc(100%-1rem)] max-w-3xl overflow-hidden rounded-2xl border-0 bg-transparent p-0 shadow-none backdrop:bg-gray-950/60 backdrop:backdrop-blur-sm">
                                <div class="flex max-h-[95dvh] w-full flex-col overflow-hidden rounded-2xl bg-white shadow-2xl dark:bg-gray-900">
                                    <div class="flex shrink-0 items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 dark:border-gray-700 sm:px-5">
                                        <div class="min-w-0">
                                            <h3 id="pos-cash-close-title" class="text-base font-bold">{{ __('Arqueo y cierre de caja') }}</h3>
                                            <p class="text-xs text-gray-500">{{ $session->terminal->name }} · {{ $session->shift_label ?: __('Turno sin nombre') }}</p>
                                        </div>
                                        <button type="button" onclick="document.getElementById('pos-cash-close-dialog').close()" aria-label="{{ __('Cerrar ventana') }}" class="rounded-lg p-2 text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-800">
                                            <x-heroicon-o-x-mark class="h-5 w-5" />
                                        </button>
                                    </div>

                                    <div class="flex min-h-0 flex-1 flex-col">
                                        <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-4 sm:p-5">
                                            @if ($errors->any())
                                                <div role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700 dark:border-danger-800 dark:bg-danger-950 dark:text-danger-200">
                                                    @foreach ($errors->all() as $error)
                                                        <p>{{ $error }}</p>
                                                    @endforeach
                                                </div>
                                            @endif
                                            <div class="rounded-xl bg-gray-50 p-3 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                                {{ __('Introduce la cantidad de billetes. Las monedas son opcionales y solo aparecerán si están configuradas como activas. Los totales se calculan automáticamente por moneda.') }}
                                            </div>
                                            <div class="grid gap-3 md:grid-cols-2">
                                                @foreach ($this->cashDenominations() as $currency => $groups)
                                                    <section class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                                                        <div class="mb-3 flex items-center justify-between gap-2">
                                                            <h4 class="text-sm font-bold">{{ $currency }}</h4>
                                                            <span class="text-sm font-bold text-primary-600">{{ $this->formatMoney($this->countedCashTotal($currency), $currency) }}</span>
                                                        </div>
                                                        @foreach ($groups as $type => $denominations)
                                                            @if ($denominations !== [])
                                                                <p class="mb-2 mt-3 text-xs font-semibold text-gray-500">{{ $type === 'bills' ? __('Billetes') : __('Monedas') }}</p>
                                                                <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                                                    @foreach ($denominations as $value => $label)
                                                                        <label class="text-xs">
                                                                            <span class="mb-1 block">{{ $label }} {{ $currency }}</span>
                                                                            <input type="number" min="0" step="1" inputmode="numeric"
                                                                                wire:model.live.debounce.150ms="cashDenominationCounts.{{ $currency }}.{{ $type }}.{{ $value }}"
                                                                                class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950"
                                                                                aria-label="{{ __('Cantidad de :type de :value :currency', ['type' => $type === 'bills' ? __('billetes') : __('monedas'), 'value' => $label, 'currency' => $currency]) }}">
                                                                        </label>
                                                                    @endforeach
                                                                </div>
                                                            @endif
                                                        @endforeach
                                                    </section>
                                                @endforeach
                                            </div>
                                            <label class="block text-sm font-medium">
                                                {{ __('Observaciones del cierre') }}
                                                <input wire:model="closingNote" class="fi-input mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                                            </label>
                                            @if ($session->terminal->supervised_closing)
                                                <p class="rounded-lg bg-amber-500/10 p-3 text-xs text-amber-700 dark:text-amber-300">{{ __('El efectivo contado se enviará a un supervisor. La caja permanecerá bloqueada hasta su aprobación.') }}</p>
                                            @endif
                                            @error('cashDenominationCounts') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                        </div>
                                        <div class="flex shrink-0 flex-col-reverse gap-2 border-t border-gray-200 p-3 dark:border-gray-700 sm:flex-row sm:justify-end sm:px-5">
                                            <button type="button" onclick="document.getElementById('pos-cash-close-dialog').close()" class="fi-btn fi-btn-color-gray justify-center">{{ __('Cancelar') }}</button>
                                            <button type="button" wire:click="closeCashSession" wire:loading.attr="disabled" wire:target="closeCashSession" class="fi-btn fi-btn-color-danger justify-center">
                                                <x-heroicon-o-lock-closed class="h-4 w-4" />
                                                {{ $session->terminal->supervised_closing ? __('Solicitar cierre supervisado') : __('Confirmar cierre de caja') }}
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </dialog>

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

            const bindCashCloseEvent = () => {
                if (!window.Livewire?.on) return false;
                window.Livewire.on('pos-cash-session-closed', () => {
                    const dialog = document.getElementById('pos-cash-close-dialog');
                    if (dialog?.open) dialog.close();
                });
                return true;
            };

            if (!bindCashCloseEvent()) {
                document.addEventListener('livewire:init', bindCashCloseEvent, { once: true });
            }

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
<style>
    /* POS: workspace adaptativo; evita scroll de página y mantiene scroll solo en paneles de datos extensos. */
    .pos-tablet { min-width: 0; }
    /* El diálogo ocupa el viewport disponible y reserva siempre espacio para las acciones. */
    .pos-cash-close-dialog[open] {
        position: fixed;
        inset: 0;
        box-sizing: border-box;
        display: flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        height: 100dvh;
        max-width: none;
        max-height: none;
        margin: 0;
        padding: max(.5rem, env(safe-area-inset-top)) .5rem max(.5rem, env(safe-area-inset-bottom));
        overflow: auto;
    }
    .pos-cash-close-dialog::backdrop { background: rgb(3 7 18 / .6); backdrop-filter: blur(4px); }
    .pos-cash-close-dialog > div {
        box-sizing: border-box;
        width: min(100%, 52rem);
        height: min(94dvh, 52rem);
        max-height: calc(100dvh - env(safe-area-inset-top) - env(safe-area-inset-bottom) - 1rem);
        min-height: 0;
        flex: 0 0 auto;
    }
    .pos-cash-close-dialog > div > div { min-height: 0; flex: 1 1 auto; overflow: hidden; }
    .pos-cash-close-dialog > div > div > div:first-child {
        min-height: 0;
        flex: 1 1 auto;
        overflow-x: hidden;
        overflow-y: auto;
        overscroll-behavior: contain;
        -webkit-overflow-scrolling: touch;
    }
    .pos-cash-close-dialog > div > div > div:last-child {
        position: relative;
        z-index: 1;
        flex: 0 0 auto;
        padding-bottom: max(.75rem, env(safe-area-inset-bottom));
        background: inherit;
    }
    @media (max-width: 639px) {
        .pos-cash-close-dialog[open] { align-items: flex-end; padding: 0; }
        .pos-cash-close-dialog > div {
            width: 100%;
            height: 94dvh;
            max-height: calc(100dvh - env(safe-area-inset-top));
            border-radius: 1rem 1rem 0 0;
        }
    }
    @media (min-width: 640px) and (max-height: 700px) {
        .pos-cash-close-dialog > div { height: calc(100dvh - 1rem); }
        .pos-cash-close-dialog > div > div > div:first-child { padding: .65rem 1rem; }
    }\n    .pos-tablet .pos-header { gap: .35rem; }\n    .pos-tablet .pos-cart-line { min-width: 0; }\n    .pos-tablet .pos-cart-line input { min-width: 0; }
    .pos-tablet select.pos-select { box-sizing: border-box; min-width: 0; max-width: 100%; min-height: 2.5rem; line-height: 1.25; font-weight: 500; padding-top: .55rem; padding-bottom: .55rem; text-overflow: ellipsis; }
    .pos-tablet select.pos-select option { max-width: 100%; white-space: normal; }
    .pos-tablet .pos-category-select { width: clamp(7.5rem, 24vw, 11rem); }
    @media (max-width: 420px) { .pos-tablet .pos-category-select { width: 8rem; font-size: .75rem; padding-left: .5rem; padding-right: 1.75rem; } }
    .pos-tablet .pos-workspace { min-height: 0; }
    .pos-tablet .pos-products { align-content: start; grid-auto-rows: 1fr; }
    .pos-tablet .pos-cart { min-width: 0; }
    .pos-tablet .pos-cart > section:first-child { min-height: 0; }
    .pos-tablet .pos-cart .pos-cart-items { min-height: 0; overflow: auto; }
    .pos-tablet .pos-info-header { min-width: 0; width: 100%; }
    .pos-tablet .pos-header-identity { min-width: 0; }
    .pos-tablet .pos-header-metrics { min-width: 0; }
    .pos-tablet .pos-header-rate,
    .pos-tablet .pos-header-cash { min-width: 0; }
    .pos-tablet .pos-header-cash span:last-child { text-align: right; }
    @media (min-width: 700px) {
        .pos-tablet .pos-info-header {
            grid-template-columns: minmax(0, 1fr) auto;
            grid-template-areas: "identity actions" "metrics metrics";
            align-items: center;
            gap: .45rem .75rem;
            padding: .55rem .7rem;
        }
        .pos-tablet .pos-header-identity { grid-area: identity; }
        .pos-tablet .pos-header-actions { grid-area: actions; align-self: center; }
        .pos-tablet .pos-header-metrics {
            grid-area: metrics;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(110px, .72fr);
            align-content: stretch;
            gap: .5rem;
        }
        .pos-tablet .pos-header-status { grid-column: auto; min-height: 100%; }
    }
    @media (min-width: 700px) and (max-width: 1050px) {
        .pos-tablet .pos-info-header { gap: .4rem .55rem; padding: .45rem .55rem; }
        .pos-tablet .pos-header-identity { gap: .45rem; }
        .pos-tablet .pos-header-identity > div:first-child { padding: .4rem; }
        .pos-tablet .pos-header-actions { gap: .35rem; }
        .pos-tablet .pos-header-actions button { min-height: 2rem; padding: .4rem .6rem; white-space: nowrap; }
        .pos-tablet .pos-header-metrics { gap: .4rem; }
        .pos-tablet .pos-header-rate,
        .pos-tablet .pos-header-cash { padding: .4rem .5rem; }
        .pos-tablet .pos-header-rate .text-lg { font-size: 1.05rem; }
        .pos-tablet .pos-header-cash .text-sm { font-size: .78rem; }
        .pos-tablet .pos-header-status { flex-direction: column; align-items: flex-start; justify-content: center; gap: .15rem; padding: .4rem .5rem; }
    }
    @media (min-width: 700px) {
        .pos-tablet { height: calc(100dvh - 10rem); max-height: calc(100dvh - 10rem); display: flex; flex-direction: column; }
        .pos-tablet .pos-workspace { flex: 1; min-height: 0; grid-template-columns: minmax(0, 1fr) clamp(290px, 27vw, 360px); overflow: hidden; }
        .pos-tablet .pos-catalog { min-height: 0; max-height: 100%; overflow-y: auto; overscroll-behavior: contain; }
        .pos-tablet .pos-cart { min-height: 0; max-height: 100%; overflow-y: auto; overscroll-behavior: contain; }
        .pos-tablet .pos-products { grid-template-columns: repeat(auto-fill, minmax(170px, 200px)); }
    }
    @media (min-width: 700px) and (max-width: 1050px) {
        .pos-tablet { font-size: 12px; height: calc(100dvh - 8.5rem); max-height: calc(100dvh - 8.5rem); }
        .pos-tablet .pos-workspace { grid-template-columns: minmax(0, 1fr) 280px; gap: .5rem; }
        .pos-tablet .pos-products { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .4rem; }
        .pos-tablet .pos-cart > section:first-child { max-height: none; display: flex; flex-direction: column; }
        .pos-tablet .pos-cart > section:first-child > div:nth-child(2) { min-height: 0; max-height: 24dvh; overflow-y: auto; }
        .pos-tablet .pos-cart > section:first-child > div:last-child { min-height: 0; overflow-y: auto; }
    }
    @media (min-width: 1051px) {
        .pos-tablet .pos-products { grid-template-columns: repeat(auto-fill, minmax(170px, 200px)); }
    }
    @media (max-width: 699px) {
        .pos-tablet { display: flex; flex-direction: column; gap: .4rem; }
        .pos-tablet > .pos-workspace { display: grid; grid-template-columns: minmax(0, 1fr); grid-template-rows: minmax(0, 1fr) auto; gap: .4rem; }
        .pos-tablet .pos-catalog { min-height: 0; max-height: 55dvh; overflow-y: auto; overscroll-behavior: contain; }
        .pos-tablet .pos-cart { position: sticky; bottom: 0; z-index: 20; max-height: 42dvh; overflow-y: auto; background: var(--fi-color-body, white); box-shadow: 0 -8px 20px rgb(0 0 0 / .08); }
        .pos-tablet .pos-cart > section:first-child { max-height: 42dvh; display: flex; flex-direction: column; }
        .pos-tablet .pos-cart > section:first-child > div:nth-child(2) { min-height: 0; max-height: 13dvh; overflow-y: auto; }
        .pos-tablet .pos-cart > section:first-child > div:last-child { min-height: 0; overflow-y: auto; }
        .pos-tablet .pos-products { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .4rem; }
        .pos-tablet .pos-products article { border-radius: .65rem; }
        .pos-tablet .pos-products article > div:first-child { aspect-ratio: 1 / 1; }
        .pos-tablet .pos-products article > div:last-child { padding: .45rem; }
        .pos-tablet .pos-products article h4 { min-height: 0; font-size: .7rem; }
        .pos-tablet .pos-products article button { min-height: 2rem; padding: .35rem; }
        .pos-tablet .pos-products article .text-base { font-size: .9rem; }
        .pos-tablet .pos-products article .text-xs { font-size: .65rem; }
        .pos-tablet .pos-products article .text-\[11px\] { font-size: .6rem; }
        .pos-tablet .pos-workspace { overflow: visible; }
        .pos-tablet .pos-cart .text-xl { font-size: 1.15rem; }
    }
    @media (max-height: 650px) {
        .pos-tablet { gap: .35rem; }
        .pos-tablet .pos-products article > div:first-child { aspect-ratio: 5 / 3; }
        .pos-tablet .pos-cart > section:first-child > div:nth-child(2) { max-height: 18dvh; }
    }
</style>
</x-filament-panels::page>
