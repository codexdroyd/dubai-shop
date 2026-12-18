<?php

namespace App\Filament\Pages;

use App\Models\Category;
use App\Models\Inventory;
use App\Models\PaymentMethod;
use App\Models\PosCashMovement;
use App\Models\PosCashDenomination;
use App\Models\PosCashSession;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Pos\PosCashSessionService;
use App\Services\Pos\PosSaleService;
use App\Services\Pos\PosPricingService;
use App\Services\ElToque\RatesService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;

class PosSales extends Page
{
    use WithFileUploads;
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-shopping-cart';
    protected static ?int $navigationSort = 4;
    protected string $view = 'filament.pages.pos-sales';

    public string $search = '';
    public string $bulkQuantity = '1';
    public ?int $categoryId = null;
    public ?int $cashSessionId = null;
    public ?int $terminalId = null;
    public array $cart = [];
    public array $variantSelections = [];
    public ?int $paymentMethodId = null;
    public string $cashReceivedAmount = '';
    public string $cashTenderCurrency = 'CUP';
    public bool $mixedPayment = false;
    public bool $mixedCurrencyPayment = false;
    public string $mixedCupAmount = '';
    public string $mixedUsdAmount = '';
    public string $mixedCashAmount = '';
    public string $mixedZelleAmount = '';
    public string $zelleReference = '';
    public string $zelleDescription = '';
    public string $zelleTransferDate = '';
    public $zelleProof = null;
    public string $openingAmount = '0.00';
    public string $openingAmountCUP = '0.00';
    public string $openingAmountUSD = '0.00';
    public string $shiftLabel = '';
    public string $cashMovementType = PosCashMovement::TYPE_CASH_IN;
    public string $cashMovementAmount = '';
    public string $cashMovementNote = '';
    public string $cashMovementCurrency = 'CUP';
    public string $countedCashAmount = '';
    public string $countedCashCUP = '0.00';
    public string $countedCashUSD = '0.00';
    public array $cashDenominationCounts = [];
    public string $closingNote = '';
    public ?string $lastOrderNumber = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null
            && $user->hasAdminPermission('pos_cash_sessions.view')
            && $user->warehouseIdsWithPermission('pos.operate') !== [];
    }

    public static function getNavigationGroup(): string | \UnitEnum | null
    {
        return __('Punto de venta');
    }

    public static function getNavigationLabel(): string
    {
        return __('Terminal de ventas');
    }

    public function getTitle(): string
    {
        return __('Terminal de ventas');
    }

    public function mount(): void
    {
        $session = $this->openSessions()->first();

        if ($session) {
            $this->cashSessionId = $session->id;
        }

        $this->paymentMethodId = $this->cashPaymentMethods()->first()?->id;
        $this->cashDenominationCounts = $this->emptyCashDenominationCounts();
        $this->restoreCartForCurrentSession();
    }

    public function updatedCashSessionId(mixed $value): void
    {
        $session = $this->openSessions()->firstWhere('id', (int) $value);

        if (! $session) {
            $this->cashSessionId = $this->openSessions()->first()?->id;
            $this->restoreCartForCurrentSession();

            return;
        }

        $this->restoreCartForCurrentSession();
        $this->paymentMethodId = $this->cashPaymentMethods()->first()?->id;
    }

    public function updatedMixedPayment(bool $value): void
    {
        if ($value) {
            $this->mixedCurrencyPayment = false;
            $this->mixedCupAmount = '';
            $this->mixedUsdAmount = '';
        }
    }

    public function updatedMixedCurrencyPayment(bool $value): void
    {
        if ($value) {
            $this->mixedPayment = false;
            $this->mixedCashAmount = '';
            $this->mixedZelleAmount = '';
            $this->zelleReference = '';
            $this->zelleDescription = '';
            $this->zelleTransferDate = '';
            $this->zelleProof = null;
            $this->cashReceivedAmount = '';
        }
    }

    public function openSessions(): Collection
    {
        $warehouseIds = auth()->user()?->warehouseIdsWithPermission('pos.operate') ?? [];

        if ($warehouseIds === []) {
            return collect();
        }

        return PosCashSession::query()
            ->where('status', PosCashSession::STATUS_OPEN)
            ->whereNull('closed_at')
            ->whereNull('close_requested_at')
            ->whereHas('terminal', fn (Builder $query) => $query
                ->whereIn('warehouse_id', $warehouseIds)
                ->where('is_active', true)
                ->whereHas('location', fn (Builder $location) => $location->where('is_active', true))
                ->whereHas('warehouse', fn (Builder $warehouse) => $warehouse->where('is_active', true)))
            ->with(['terminal.location', 'terminal.warehouse'])
            ->orderByDesc('opened_at')
            ->get()
            ->filter(fn (PosCashSession $session): bool => empty($session->terminal->assigned_cashier_ids)
                || in_array((int) auth()->id(), array_map('intval', $session->terminal->assigned_cashier_ids), true))
            ->values();
    }

    public function availableTerminals(): Collection
    {
        $warehouseIds = auth()->user()?->warehouseIdsWithPermission('pos.operate') ?? [];

        return PosTerminal::query()
            ->where('is_active', true)
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereDoesntHave('cashSessions', fn (Builder $query) => $query->where('status', PosCashSession::STATUS_OPEN)->whereNull('closed_at'))
            ->whereHas('location', fn (Builder $query) => $query->where('is_active', true))
            ->whereHas('warehouse', fn (Builder $query) => $query->where('is_active', true))
            ->with(['location', 'warehouse'])
            ->orderBy('name')
            ->get()
            ->filter(fn (PosTerminal $terminal): bool => empty($terminal->assigned_cashier_ids)
                || in_array((int) auth()->id(), array_map('intval', $terminal->assigned_cashier_ids), true))
            ->values();
    }

    public function cashPaymentMethods(): Collection
    {
        return PaymentMethod::query()->where('is_enabled', true)->where('driver', 'cash_on_delivery')->orderBy('sort_order')->get();
    }

    public function paymentMethods(): Collection
    {
        $currency = $this->cartItems()[0]['product']->currency ?? $this->currentSession()?->currency;
        return PaymentMethod::query()->where('is_enabled', true)
            ->whereIn('driver', ['cash_on_delivery', 'zelle_manual'])
            ->when($currency !== 'USD', fn (Builder $query) => $query->where('driver', '!=', 'zelle_manual'))
            ->orderBy('sort_order')->get();
    }

    public function selectedPaymentMethod(): ?PaymentMethod
    {
        return $this->paymentMethods()->firstWhere('id', $this->paymentMethodId);
    }

    public function categories(): Collection
    {
        return Category::query()
            ->where('is_active', true)
            ->whereHas('products', fn (Builder $query) => $query->where('status', Product::STATUS_ACTIVE))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public function products(): Collection
    {
        $session = $this->currentSession();

        if (! $session) {
            return collect();
        }

        $warehouseId = $session->terminal->warehouse_id;

        return Product::query()
            ->where('status', Product::STATUS_ACTIVE)
            // Only list products with sellable stock in the warehouse assigned to this cash session.
            // For products with variants, at least one active variant must have available units.
            ->where(function (Builder $stock) use ($warehouseId): void {
                $stock->whereHas('inventories', fn (Builder $inventory) => $inventory
                    ->where('warehouse_id', $warehouseId)
                    ->whereNull('product_variant_id')
                    ->whereRaw('quantity_on_hand > quantity_reserved + quantity_blocked'))
                    ->orWhereHas('variants', fn (Builder $variants) => $variants
                        ->where('is_active', true)
                        ->whereHas('inventories', fn (Builder $inventory) => $inventory
                            ->where('warehouse_id', $warehouseId)
                            ->whereRaw('quantity_on_hand > quantity_reserved + quantity_blocked')));
            })
            ->when(trim($this->search) !== '', fn (Builder $query) => $query->where(fn (Builder $search) => $search
                ->where('name', 'like', '%'.trim($this->search).'%')
                ->orWhere('sku', 'like', '%'.trim($this->search).'%')
                ->orWhere('barcode', 'like', '%'.trim($this->search).'%')
                ->orWhereHas('variants', fn (Builder $variants) => $variants->where('sku', 'like', '%'.trim($this->search).'%')->orWhere('barcode', 'like', '%'.trim($this->search).'%'))))
            ->when($this->categoryId, fn (Builder $query) => $query->where('category_id', $this->categoryId))
            ->with([
                'category:id,name',
                'images:id,product_id,path,alt_text,is_primary,sort_order',
                'inventories' => fn (Relation $query) => $query->where('warehouse_id', $warehouseId)->whereNull('product_variant_id'),
                'variants' => fn (Relation $query) => $query->where('is_active', true)->with([
                    'inventories' => fn (Relation $inventory) => $inventory->where('warehouse_id', $warehouseId),
                ]),
            ])
            ->orderBy('name')
            ->limit(60)
            ->get();
    }

    public function currentSession(): ?PosCashSession
    {
        if (! $this->cashSessionId) {
            return null;
        }

        return $this->openSessions()->firstWhere('id', $this->cashSessionId);
    }

    public function productImage(Product $product): ?string
    {
        $path = trim((string) ($product->images->first()?->path ?? ''));

        if ($path === '') {
            return null;
        }

        // Older/imported catalog records may already contain a full URL.
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }

        // FileUpload stores paths relative to the public disk. Normalize legacy
        // values that were saved with the public storage prefix to avoid
        // generating /storage/storage/products/... URLs.
        $path = ltrim($path, '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        return Storage::disk('public')->url($path);
    }

    public function availableStock(Product $product, ?ProductVariant $variant = null): ?int
    {
        $inventory = $variant ? $variant->inventories->first() : $product->inventories->first();

        return $inventory?->available_quantity;
    }

    public function addProduct(int $productId, ?int $variantId = null, int $quantityToAdd = 1): void
    {
        $session = $this->currentSession();

        if (! $session) {
            Notification::make()->warning()->title(__('Abre una caja para comenzar a vender.'))->send();

            return;
        }

        $product = Product::query()
            ->whereKey($productId)
            ->where('status', Product::STATUS_ACTIVE)
            ->with(['variants' => fn (Relation $query) => $query->where('is_active', true)])
            ->firstOrFail();

        if ($product->variants->isNotEmpty() && $variantId === null) {
            throw ValidationException::withMessages(['variantSelections.'.$product->id => __('Selecciona una variante antes de agregar el producto.')]);
        }

        $variant = null;

        if ($variantId !== null) {
            $variant = $product->variants->firstWhere('id', $variantId);

            if (! $variant) {
                throw ValidationException::withMessages(['cart' => __('La variante seleccionada no está disponible.')]);
            }
        }

        $cartCurrency = $this->cartItems()[0]['product']->currency ?? null;
        if ($cartCurrency !== null && $cartCurrency !== $product->currency) {
            Notification::make()->warning()->title(__('Una venta solo puede contener productos de una moneda.'))->body(__('Vacía el carrito antes de cambiar entre CUP y USD.'))->send();
            return;
        }

        $key = $product->id.':'.($variant?->id ?? 0);
        $quantityToAdd = max(1, min(1000000, $quantityToAdd));
        $quantity = min(1000000, (int) ($this->cart[$key]['quantity'] ?? 0) + $quantityToAdd);
        $stock = $this->stockFor($product, $variant, $session->terminal->warehouse_id);

        if ($stock !== null && $quantity > $stock) {
            Notification::make()->warning()->title(__('Existencias insuficientes'))->body(__('No hay unidades suficientes en el almacén asignado a esta caja.'))->send();

            return;
        }

        $this->cart[$key] = [
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'quantity' => $quantity,
        ];
        $this->persistCart();
    }

    public function elToqueRates(): array
    {
        return app(RatesService::class)->latest();
    }

    public function cashTenderRate(string $currency): ?float
    {
        if ($currency === 'CUP') return 1.0;
        $rates = $this->elToqueRates();
        $rate = $rates['rates'][$currency] ?? null;
        if (! ($rates['available'] ?? false) || ! is_numeric($rate) || (float) $rate <= 0) {
            return null;
        }

        // Keep tender preview aligned with the retail CUP price rule (USD rate + 10).
        return $currency === 'USD' ? (float) $rate + 10.0 : (float) $rate;
    }

    /**
     * Convert a minor-unit amount using the same elTOQUE + 10 CUP/USD rate
     * used by cash settlement. A missing/stale USD rate is never guessed.
     */
    public function convertCartAmount(int $amount, string $fromCurrency, string $toCurrency): ?int
    {
        if ($fromCurrency === $toCurrency) {
            return $amount;
        }

        $rate = $this->usdToCupRate();
        if ($rate === null || ! in_array($fromCurrency, ['CUP', 'USD'], true) || ! in_array($toCurrency, ['CUP', 'USD'], true)) {
            return null;
        }

        return $fromCurrency === 'USD'
            ? (int) round($amount * $rate)
            : (int) round($amount / $rate);
    }

    public function cartDisplayCurrency(): string
    {
        $saleCurrency = $this->cartItems()[0]['product']->currency ?? $this->currentSession()?->currency ?? 'CUP';

        return $this->selectedPaymentMethod()?->driver === 'cash_on_delivery' && ! $this->mixedCurrencyPayment
            ? $this->cashTenderCurrency
            : $saleCurrency;
    }

    public function cartDisplayAmount(int $amount): ?int
    {
        $saleCurrency = $this->cartItems()[0]['product']->currency ?? $this->currentSession()?->currency ?? 'CUP';

        return $this->convertCartAmount($amount, $saleCurrency, $this->cartDisplayCurrency());
    }

    public function cartDisplayLineAmount(array $item, bool $unit = false): ?int
    {
        $amount = $unit ? (int) $item['price'] : (int) $item['total'];

        return $this->convertCartAmount(
            $amount,
            $item['product']->currency,
            $this->cartDisplayCurrency(),
        );
    }

    public function cashDueInTenderCurrency(): int
    {
        return $this->convertCartAmount(
            $this->cartTotal(),
            $this->cartItems()[0]['product']->currency ?? $this->currentSession()?->currency ?? 'CUP',
            $this->cashTenderCurrency,
        ) ?? $this->cartTotal();
    }

    public function usdToCupRate(): ?float
    {
        $rates = $this->elToqueRates();
        $usdRate = $rates['rates']['USD'] ?? null;

        if (! $rates['available'] || ($rates['stale'] ?? false) || ! is_numeric($usdRate) || (float) $usdRate <= 0) {
            return null;
        }

        return (float) $usdRate + 10;
    }

    public function mixedCurrencySettlementPreview(): ?array
    {
        $rate = $this->usdToCupRate();
        if ($rate === null || ($this->cartItems()[0]['product']->currency ?? null) === null) {
            return null;
        }

        $cup = is_numeric(str_replace(',', '.', trim($this->mixedCupAmount))) ? (int) round((float) str_replace(',', '.', trim($this->mixedCupAmount)) * 100) : 0;
        $usd = is_numeric(str_replace(',', '.', trim($this->mixedUsdAmount))) ? (int) round((float) str_replace(',', '.', trim($this->mixedUsdAmount)) * 100) : 0;
        $rateScaled = (int) round($rate * 10000);
        $saleCurrency = $this->cartItems()[0]['product']->currency;
        $cupEquivalent = $saleCurrency === 'CUP' ? $cup : intdiv(($cup * 10000) + intdiv($rateScaled, 2), $rateScaled);
        $usdEquivalent = $saleCurrency === 'USD' ? $usd : intdiv(($usd * $rateScaled) + 5000, 10000);
        $totalEquivalent = $cupEquivalent + $usdEquivalent;

        return [
            'rate' => $rate,
            'cup_equivalent' => $cupEquivalent,
            'usd_equivalent' => $usdEquivalent,
            'total_equivalent' => $totalEquivalent,
            'sale_total' => $this->cartTotal(),
            'difference' => $totalEquivalent - $this->cartTotal(),
            'sale_currency' => $saleCurrency,
        ];
    }

    public function usdPriceInCup(int $amount): ?int
    {
        $rate = $this->usdToCupRate();

        return $rate === null ? null : (int) round($amount * $rate);
    }

    public function cartTotalInCup(): ?int
    {
        return $this->usdPriceInCup($this->cartTotal());
    }

    public function scanBarcode(): void
    {
        $code = trim($this->search);
        $session = $this->currentSession();
        if ($code === '' || ! $session) return;

        $variant = ProductVariant::query()
            ->where(fn (Builder $query) => $query->where('barcode', $code)->orWhere('sku', $code))
            ->where('is_active', true)
            ->whereHas('product', fn (Builder $query) => $query->where('status', Product::STATUS_ACTIVE))
            ->first();
        if ($variant) {
            $this->addProduct($variant->product_id, $variant->id);
            $this->search = '';
            return;
        }

        $product = Product::query()
            ->where(fn (Builder $query) => $query->where('barcode', $code)->orWhere('sku', $code))
            ->where('status', Product::STATUS_ACTIVE)
            ->first();
        if (! $product) {
            Notification::make()->warning()->title(__('Código no encontrado'))->body(__('No hay un producto o variante activa con ese código en esta moneda.'))->send();
            return;
        }
        if ($product->variants()->where('is_active', true)->exists()) {
            Notification::make()->warning()->title(__('Selecciona una variante'))->body(__('Este producto tiene variantes; escanea el código de la variante.'))->send();
            return;
        }
        $this->addProduct($product->id);
        $this->search = '';
    }
    public function updateQuantity(string $key, mixed $quantity): void
    {
        if (! isset($this->cart[$key])) {
            return;
        }

        $quantity = max(1, min(1000000, (int) $quantity));
        $session = $this->currentSession();

        if (! $session) {
            return;
        }

        $line = $this->cart[$key];
        $product = Product::query()->findOrFail($line['product_id']);
        $variant = $line['variant_id'] ? ProductVariant::query()->findOrFail($line['variant_id']) : null;
        $stock = $this->stockFor($product, $variant, $session->terminal->warehouse_id);

        if ($stock !== null && $quantity > $stock) {
            Notification::make()->warning()->title(__('Existencias insuficientes'))->body(__('Disponible: :quantity', ['quantity' => $stock]))->send();
            $quantity = max(1, $stock);
        }

        $this->cart[$key]['quantity'] = $quantity;
        $this->persistCart();
    }

    public function removeProduct(string $key): void
    {
        unset($this->cart[$key]);
        $this->persistCart();
    }

    public function clearCart(): void
    {
        $this->cart = [];
        $this->persistCart();
    }

    /**
     * Keep the unfinished cart in the authenticated browser session, isolated
     * by cashier and open cash session. Only product IDs and quantities are stored.
     */
    private function cartStorageKey(): ?string
    {
        if (! auth()->check() || ! $this->cashSessionId) {
            return null;
        }

        return 'pos.cart.'.auth()->id().'.'.$this->cashSessionId;
    }

    private function persistCart(): void
    {
        $key = $this->cartStorageKey();

        if ($key === null) {
            return;
        }

        session()->put($key, [
            'saved_at' => now()->timestamp,
            'items' => $this->cart,
        ]);
    }

    private function restoreCartForCurrentSession(): void
    {
        $this->cart = [];
        $key = $this->cartStorageKey();
        $session = $this->currentSession();

        if ($key === null || ! $session) {
            return;
        }

        $saved = session()->get($key);
        if (! is_array($saved) || ! is_array($saved['items'] ?? null)
            || (int) ($saved['saved_at'] ?? 0) < now()->subHours(24)->timestamp) {
            session()->forget($key);

            return;
        }

        $currency = null;
        foreach ($saved['items'] as $line) {
            if (! is_array($line)) {
                continue;
            }

            $productId = filter_var($line['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT);
            $variantId = isset($line['variant_id']) ? filter_var($line['variant_id'], FILTER_VALIDATE_INT) : null;

            if (! $productId || ! $quantity || $quantity < 1 || $quantity > 1000000) {
                continue;
            }

            $product = Product::query()->whereKey($productId)
                ->where('status', Product::STATUS_ACTIVE)
                ->with(['variants' => fn (Relation $query) => $query->where('is_active', true)])
                ->first();

            if (! $product || ($product->variants->isNotEmpty() && ! $variantId)) {
                continue;
            }

            $variant = $variantId ? $product->variants->firstWhere('id', $variantId) : null;
            if ($variantId && ! $variant) {
                continue;
            }

            if ($currency !== null && $currency !== $product->currency) {
                continue;
            }

            $stock = $this->stockFor($product, $variant, $session->terminal->warehouse_id);
            if ($stock !== null) {
                if ($stock < 1) {
                    continue;
                }
                $quantity = min($quantity, $stock);
            }

            $currency = $product->currency;
            $cartKey = $product->id.':'.($variant?->id ?? 0);
            $this->cart[$cartKey] = [
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'quantity' => $quantity,
            ];
        }

        // Rewrite sanitized data so removed products and unavailable stock do not reappear.
        $this->persistCart();
    }

    public function cartItems(): array
    {
        $items = [];

        foreach ($this->cart as $key => $line) {
            $product = Product::query()
                ->with(['images', 'variants' => fn (Relation $query) => $query->where('is_active', true)])
                ->find($line['product_id']);

            if (! $product || $product->status !== Product::STATUS_ACTIVE) {
                continue;
            }

            $variant = $line['variant_id'] ? $product->variants->firstWhere('id', $line['variant_id']) : null;
            $session = $this->currentSession();
            $warehouseId = $session?->terminal->warehouse_id;
            $inventory = $warehouseId ? Inventory::query()->where('warehouse_id', $warehouseId)->where('stock_key', $variant ? 'variant:'.$variant->id : 'product:'.$product->id)->first() : null;
            $pricing = $warehouseId && $session
                ? app(PosPricingService::class)->previewLine($product, $variant, $inventory, null, $warehouseId, $product->currency, auth()->user())
                : ['original_unit_price_amount' => (int) ($variant?->price_amount ?? $product->price_amount), 'unit_price_amount' => (int) ($variant?->price_amount ?? $product->price_amount), 'discount_amount' => 0, 'rule' => null];
            $price = $pricing['unit_price_amount'];
            $items[] = [
                'key' => $key,
                'product' => $product,
                'variant' => $variant,
                'quantity' => (int) $line['quantity'],
                'price' => $price,
                'original_price' => $pricing['original_unit_price_amount'],
                'discount_amount' => $pricing['discount_amount'] * (int) $line['quantity'],
                'rule_name' => $pricing['rule']?->name,
                'blocked_reason' => $pricing['blocked_reason'] ?? null,
                'inventory' => $inventory,
                'total' => $price * (int) $line['quantity'],
            ];
        }

        return $items;
    }

    public function cartSubtotal(): int
    {
        return collect($this->cartItems())->sum('total');
    }

    public function cartOriginalSubtotal(): int
    {
        return collect($this->cartItems())->sum(fn (array $item): int => $item['original_price'] * $item['quantity']);
    }

    public function cartOrderDiscount(): int
    {
        $session = $this->currentSession();
        if (! $session) return 0;
        $prepared = collect($this->cartItems())->map(fn (array $item): array => ['inventory' => $item['inventory'], 'quantity' => $item['quantity']])->all();
        return app(PosPricingService::class)->previewOrderDiscount($this->cartSubtotal(), null, $session->terminal->warehouse_id, ($this->cartItems()[0]['product']->currency ?? $session->currency), $prepared, auth()->user())['discount_amount'];
    }

    public function cartDiscountTotal(): int
    {
        return collect($this->cartItems())->sum('discount_amount') + $this->cartOrderDiscount();
    }

    public function cartPricingWarnings(): array
    {
        $warnings = collect($this->cartItems())->pluck('blocked_reason')->filter()->unique()->values()->all();
        $session = $this->currentSession();
        if ($session) {
            $items = $this->cartItems();
            $prepared = collect($items)->map(fn (array $item): array => ['inventory' => $item['inventory'], 'quantity' => $item['quantity']])->all();
            $orderPreview = app(PosPricingService::class)->previewOrderDiscount($this->cartSubtotal(), null, $session->terminal->warehouse_id, ($items[0]['product']->currency ?? $session->currency), $prepared, auth()->user());
            if ($orderPreview['blocked_reason'] ?? null) $warnings[] = $orderPreview['blocked_reason'];
        }
        return array_values(array_unique($warnings));
    }


    public function cartTotal(): int
    {
        return max(0, $this->cartSubtotal() - $this->cartOrderDiscount());
    }

    public function formatMoney(int $amount, string $currency): string
    {
        return number_format($amount / 100, 2, '.', ',').' '.$currency;
    }

    public function openCashSession(): void
    {
        $this->authorizeCashierPermission('pos_cash_sessions.create');

        $terminal = $this->terminalId ? $this->availableTerminals()->firstWhere('id', $this->terminalId) : null;

        if (! $terminal) {
            throw ValidationException::withMessages(['terminalId' => __('Selecciona un terminal autorizado y activo.')]);
        }

        $amountCUP = $this->parseAmount($this->openingAmountCUP, 'openingAmountCUP', allowZero: true);
        $amountUSD = $this->parseAmount($this->openingAmountUSD, 'openingAmountUSD', allowZero: true);
        $session = app(PosCashSessionService::class)->open(
            $terminal,
            auth()->id(),
            'CUP',
            $amountCUP,
            null,
            $this->shiftLabel,
            $amountUSD,
        );

        $this->cashSessionId = $session->id;
        $this->cart = [];
        $this->shiftLabel = '';
        $this->openingAmountCUP = '0.00';
        $this->openingAmountUSD = '0.00';
        $this->paymentMethodId = $this->cashPaymentMethods()->first()?->id;

        Notification::make()->success()->title(__('Caja abierta'))->body(__('El terminal está listo para vender.'))->send();
    }

    public function recordCashMovement(): void
    {
        $this->authorizeCashierPermission('pos_cash_sessions.update');

        $session = $this->currentSession();

        if (! $session) {
            throw ValidationException::withMessages(['cashSessionId' => __('No hay una caja abierta seleccionada.')]);
        }

        $amount = $this->parseAmount($this->cashMovementAmount, 'cashMovementAmount');

        app(PosCashSessionService::class)->recordCashMovement(
            $session,
            auth()->id(),
            $this->cashMovementType,
            $amount,
            $this->cashMovementNote,
            null,
            $this->cashMovementCurrency,
        );

        $this->cashMovementAmount = '';
        $this->cashMovementNote = '';

        Notification::make()->success()->title(__('Movimiento de caja registrado.'))->send();
    }

    public function cashDenominations(): array
    {
        return PosCashDenomination::activeGroupedInMinorUnits();
    }

    private function emptyCashDenominationCounts(): array
    {
        $counts = [];
        foreach ($this->cashDenominations() as $currency => $groups) {
            foreach ($groups as $type => $denominations) {
                foreach ($denominations as $value => $_label) {
                    $counts[$currency][$type][(string) $value] = '';
                }
            }
        }

        return $counts;
    }

    public function countedCashTotal(string $currency): int
    {
        $total = 0;
        foreach ($this->cashDenominations()[$currency] ?? [] as $type => $denominations) {
            foreach ($denominations as $value => $_label) {
                $count = $this->cashDenominationCounts[$currency][$type][(string) $value] ?? 0;
                if (is_numeric($count) && (int) $count > 0) {
                    $total += (int) $value * (int) $count;
                }
            }
        }

        return $total;
    }

    public function closeCashSession(): void
    {
        $this->authorizeCashierPermission('pos_cash_sessions.update');

        $session = $this->currentSession();

        if (! $session) {
            throw ValidationException::withMessages(['cashSessionId' => __('No hay una caja abierta seleccionada.')]);
        }

        // Empty denomination fields represent zero bills/coins and must not block closing.
        foreach ($this->cashDenominations() as $currency => $groups) {
            foreach ($groups as $type => $denominations) {
                foreach ($denominations as $value => $_label) {
                    $rawCount = $this->cashDenominationCounts[$currency][$type][(string) $value]
                        ?? $this->cashDenominationCounts[$currency][$type][$value]
                        ?? null;

                    if ($rawCount === null || trim((string) $rawCount) === '') {
                        $this->cashDenominationCounts[$currency][$type][(string) $value] = '0';
                        continue;
                    }

                    if (! is_numeric($rawCount) || (int) $rawCount < 0 || (string) (int) $rawCount !== (string) $rawCount) {
                        throw ValidationException::withMessages([
                            "cashDenominationCounts.{$currency}.{$type}.{$value}" => __('Introduce un número entero igual o superior a cero.'),
                        ]);
                    }

                    $this->cashDenominationCounts[$currency][$type][(string) $value] = (string) (int) $rawCount;
                }
            }
        }

        $countedByCurrency = [
            'CUP' => $this->countedCashTotal('CUP'),
            'USD' => $this->countedCashTotal('USD'),
        ];
        $closed = app(PosCashSessionService::class)->close(
            $session,
            auth()->id(),
            $countedByCurrency[$session->currency],
            $this->closingNote,
            $countedByCurrency,
            $this->cashDenominationCounts,
        );

        $this->dispatch('pos-cash-session-closed');

        $this->cashSessionId = $this->openSessions()->first()?->id;
        $this->cart = [];
        $this->countedCashAmount = '';
        $this->countedCashCUP = '0.00';
        $this->countedCashUSD = '0.00';
        $this->cashDenominationCounts = $this->emptyCashDenominationCounts();
        $this->closingNote = '';

        if ($closed->close_requested_at !== null && $closed->closed_at === null) {
            Notification::make()->warning()->title(__('Cierre enviado a aprobación'))->body(__('Un supervisor distinto debe revisar y aprobar el arqueo.'))->send();

            return;
        }

        Notification::make()->success()->title(__('Caja cerrada y arqueada.'))->send();
    }

    public function cashChangePreview(): ?int
    {
        if ($this->cashReceivedAmount === '' || ! is_numeric(str_replace(',', '.', trim($this->cashReceivedAmount)))) {
            return null;
        }

        try {
            $received = $this->parseAmount($this->cashReceivedAmount, 'cashReceivedAmount', true);
        } catch (ValidationException) {
            return null;
        }

        $cashDue = $this->mixedPayment
            ? max(0, $this->parseAmount($this->mixedCashAmount, 'mixedCashAmount', true))
            : $this->cashDueInTenderCurrency();

        return $received >= $cashDue ? $received - $cashDue : null;
    }

    public function cashTenderShortfall(): ?int
    {
        if ($this->cashReceivedAmount === '' || ! is_numeric(str_replace(',', '.', trim($this->cashReceivedAmount)))) {
            return null;
        }

        try {
            $received = $this->parseAmount($this->cashReceivedAmount, 'cashReceivedAmount', true);
        } catch (ValidationException) {
            return null;
        }

        $cashDue = $this->mixedPayment
            ? max(0, $this->parseAmount($this->mixedCashAmount, 'mixedCashAmount', true))
            : $this->cashDueInTenderCurrency();
        $shortfall = $cashDue - $received;

        return $shortfall > 0 ? $shortfall : null;
    }

    public function completeSale(): void
    {
        $this->authorizeCashierPermission('pos_cash_sessions.update');

        $session = $this->currentSession();

        if (! $session) {
            throw ValidationException::withMessages(['cashSessionId' => __('Abre o selecciona una caja antes de cobrar.')]);
        }

        if ($this->cart === []) {
            throw ValidationException::withMessages(['cart' => __('Agrega al menos un producto a la venta.')]);
        }

        $method = $this->selectedPaymentMethod();
        if (! $method) {
            throw ValidationException::withMessages(['paymentMethodId' => __('Selecciona un método de pago habilitado.')]);
        }

        $paymentDetails = ['cash_tender_currency' => $this->cashTenderCurrency];
        if ($this->mixedCurrencyPayment) {
            if ($method->driver !== 'cash_on_delivery') {
                throw ValidationException::withMessages(['paymentMethodId' => __('El pago mixto CUP/USD requiere efectivo como método de cobro.')]);
            }
            $this->validate([
                'mixedCupAmount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999.99'],
                'mixedUsdAmount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999.99'],
            ]);
            $paymentDetails = [
                'mixed_currency' => true,
                'cup_amount' => $this->parseAmount($this->mixedCupAmount, 'mixedCupAmount'),
                'usd_amount' => $this->parseAmount($this->mixedUsdAmount, 'mixedUsdAmount'),
            ];
        } elseif ($this->mixedPayment) {
            $this->validate([
                'mixedCashAmount' => ['required', 'numeric', 'gt:0'],
                'mixedZelleAmount' => ['required', 'numeric', 'gt:0'],
                'zelleReference' => ['required', 'string', 'max:120'],
                'zelleDescription' => ['required', 'string', 'max:500'],
                'zelleTransferDate' => ['required', 'date'],
                'zelleProof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            ]);
            $paymentDetails = [
                'mixed' => true,
                'cash_amount' => $this->parseAmount($this->mixedCashAmount, 'mixedCashAmount'),
                'zelle_amount' => $this->parseAmount($this->mixedZelleAmount, 'mixedZelleAmount'),
                'cash_received_amount' => $this->cashReceivedAmount === ''
                    ? $this->parseAmount($this->mixedCashAmount, 'mixedCashAmount')
                    : $this->parseAmount($this->cashReceivedAmount, 'cashReceivedAmount'),
                'reference' => $this->zelleReference,
                'description' => trim($this->zelleDescription),
                'transfer_date' => $this->zelleTransferDate,
                'proof' => $this->zelleProof,
            ];
        } elseif ($method->driver === 'cash_on_delivery') {
            $paymentDetails['cash_received_amount'] = $this->cashReceivedAmount === ''
                ? $this->cashDueInTenderCurrency()
                : $this->parseAmount($this->cashReceivedAmount, 'cashReceivedAmount');
        } else {
            $this->validate([
                'zelleDescription' => ['required', 'string', 'max:500'],
                'zelleReference' => ['required', 'string', 'max:120'],
                'zelleTransferDate' => ['required', 'date'],
                'zelleProof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            ]);
            $paymentDetails = [
                'reference' => $this->zelleReference,
                'description' => trim($this->zelleDescription),
                'transfer_date' => $this->zelleTransferDate,
                'proof' => $this->zelleProof,
            ];
        }

        $wasMixedPayment = $this->mixedPayment;
        $wasMixedCurrencyPayment = $this->mixedCurrencyPayment;
        $wasZellePayment = $method->driver === 'zelle_manual';
        $order = app(PosSaleService::class)->sell(
            $session,
            auth()->id(),
            array_values(array_map(fn (array $line): array => [
                'product_id' => (int) $line['product_id'],
                'product_variant_id' => $line['variant_id'] ? (int) $line['variant_id'] : null,
                'quantity' => (int) $line['quantity'],
            ], $this->cart)),
            $this->paymentMethodId,
            [],
            $paymentDetails,
        );

        $this->lastOrderNumber = $order->number;

        $cashCollectedAmount = $wasMixedPayment
            ? (int) ($paymentDetails['cash_amount'] ?? 0)
            : ($wasMixedCurrencyPayment
                ? ((int) ($paymentDetails['cup_amount'] ?? 0) + (int) ($paymentDetails['usd_amount'] ?? 0))
                : ($wasZellePayment ? 0 : (int) $order->total_amount));

        if ($cashCollectedAmount > 0
            && $session->terminal->cash_drawer_enabled
            && filled($session->terminal->printer_name)) {
            $this->dispatch(
                'pos-cash-drawer-open',
                printer: $session->terminal->printer_name,
                pin: (int) $session->terminal->cash_drawer_pin,
            );
        }

        $this->cashReceivedAmount = '';
        $this->cashTenderCurrency = 'CUP';
        $this->mixedPayment = false;
        $this->mixedCurrencyPayment = false;
        $this->mixedCupAmount = '';
        $this->mixedUsdAmount = '';
        $this->mixedCashAmount = '';
        $this->mixedZelleAmount = '';
        $this->zelleReference = '';
        $this->zelleDescription = '';
        $this->zelleTransferDate = '';
        $this->zelleProof = null;
        $this->clearCart();

        Notification::make()
            ->success()
            ->title(($wasZellePayment || $wasMixedPayment) ? __('Venta registrada · pago pendiente de validación') : __('Venta registrada correctamente'))
            ->body(__('Pedido :number · :total', [
                'number' => $order->number,
                'total' => $this->formatMoney((int) $order->total_amount, $order->currency),
            ]))
            ->send();
    }

    public function cashBalanceByCurrency(PosCashSession $session): array
    {
        $authorizedSession = $this->openSessions()->firstWhere('id', $session->id);

        if (! $authorizedSession) {
            abort(403);
        }

        $balances = ['CUP' => 0, 'USD' => 0];
        $balances[$session->currency] = (int) $session->opening_cash_amount;

        foreach ($authorizedSession->movements()->get(['type', 'amount', 'currency']) as $movement) {
            $currency = strtoupper((string) $movement->currency);
            if (! array_key_exists($currency, $balances)) {
                continue;
            }

            if (in_array($movement->type, [PosCashMovement::TYPE_CASH_IN, PosCashMovement::TYPE_SALE], true)) {
                $balances[$currency] += (int) $movement->amount;
            } elseif (in_array($movement->type, [PosCashMovement::TYPE_CASH_OUT, PosCashMovement::TYPE_REFUND], true)) {
                $balances[$currency] -= (int) $movement->amount;
            }
        }

        return $balances;
    }

    public function cashBalance(PosCashSession $session): int
    {
        return $this->cashBalanceByCurrency($session)[$session->currency] ?? 0;
    }

    private function authorizeCashierPermission(string $permission): void
    {
        abort_unless(auth()->user()?->hasAdminPermission($permission) ?? false, 403);
    }

    private function stockFor(Product $product, ?ProductVariant $variant, int $warehouseId): ?int
    {
        $inventory = Inventory::query()
            ->where('warehouse_id', $warehouseId)
            ->where('stock_key', $variant ? 'variant:'.$variant->id : 'product:'.$product->id)
            ->first();

        return $inventory?->available_quantity;
    }

    private function parseAmount(string $amount, string $field, bool $allowZero = false): int
    {
        $normalized = str_replace(',', '.', trim($amount));

        if (! is_numeric($normalized) || (float) $normalized < 0 || (! $allowZero && (float) $normalized <= 0)) {
            throw ValidationException::withMessages([$field => __('Introduce un importe válido.')]);
        }

        return (int) round((float) $normalized * 100);
    }
}
