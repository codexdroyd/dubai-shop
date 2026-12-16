<?php

namespace App\Services\Pos;

use App\Models\Inventory;
use App\Models\InventoryLocationBalance;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentMethod;
use App\Models\PosDiscountEvent;
use App\Services\Pos\PosPricingService;
use App\Models\PosCashMovement;
use App\Models\PosCashSession;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosSaleService
{
    public function sell(
        PosCashSession $session,
        int $cashierId,
        array $lines,
        int $paymentMethodId,
        array $customer = [],
        array $paymentDetails = [],
    ): Order {
        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'Agrega al menos un producto a la venta.']);
        }

        return DB::transaction(function () use ($session, $cashierId, $lines, $paymentMethodId, $paymentDetails): Order {
            $lockedSession = PosCashSession::query()->lockForUpdate()->with('terminal.warehouse', 'terminal.location')->findOrFail($session->id);

            if (! $lockedSession->isOpen()) {
                throw ValidationException::withMessages(['session' => 'La caja debe estar abierta para registrar ventas.']);
            }

            $terminal = $lockedSession->terminal;
            $warehouse = $terminal?->warehouse;

            $cashier = User::query()->findOrFail($cashierId);
            if (! $warehouse || ! $cashier->hasWarehousePermission($warehouse->id, 'pos.operate')) {
                throw new AuthorizationException('No tienes permiso para vender desde este almacén.');
            }

            $assignedCashierIds = array_map('intval', $terminal->assigned_cashier_ids ?? []);
            if ($assignedCashierIds !== [] && ! in_array($cashierId, $assignedCashierIds, true)) {
                throw new AuthorizationException('No estás asignado a este terminal POS.');
            }

            if (! $terminal?->is_active || ! $terminal->location?->is_active || ! $warehouse?->is_active) {
                throw ValidationException::withMessages(['terminal' => 'El terminal, establecimiento y almacén deben permanecer activos.']);
            }

            $isMixed = (bool) ($paymentDetails['mixed'] ?? false);
            $isMixedCurrency = (bool) ($paymentDetails['mixed_currency'] ?? false);
            if ($isMixed && $isMixedCurrency) {
                throw ValidationException::withMessages(['paymentDetails' => 'Selecciona un solo tipo de pago mixto.']);
            }
            $method = PaymentMethod::query()->whereKey($paymentMethodId)->where('is_enabled', true)->first();
            if (! $method || ! in_array($method->driver, ['cash_on_delivery', 'zelle_manual'], true)) {
                throw ValidationException::withMessages(['payment_method_id' => 'Selecciona un método de pago POS habilitado.']);
            }
            $requiresReview = $method->driver === 'zelle_manual' || $isMixed;
            if ($requiresReview) {
                if ($isMixed && $method->driver !== 'cash_on_delivery') {
                    throw ValidationException::withMessages(['payment_method_id' => 'Para un pago mixto selecciona efectivo como método base.']);
                }
                $proof = $paymentDetails['proof'] ?? null;
                $firstSaleProduct = Product::query()->whereKey((int) ($lines[0]['product_id'] ?? 0))->first();
                if ($firstSaleProduct?->currency !== 'USD') {
                    throw ValidationException::withMessages(['payment_method_id' => 'Zelle solo está disponible para ventas en USD.']);
                }
                if (! filled($paymentDetails['reference'] ?? null)
                    || ! filled($paymentDetails['description'] ?? null)
                    || mb_strlen(trim((string) ($paymentDetails['description'] ?? ''))) > 500
                    || ! filled($paymentDetails['transfer_date'] ?? null) || ! is_object($proof) || ! method_exists($proof, 'getRealPath')) {
                    throw ValidationException::withMessages(['paymentDetails' => 'Para registrar Zelle indica descripción, referencia, fecha y adjunta el comprobante.']);
                }
            }

            $cashReceived = (int) ($paymentDetails['cash_received_amount'] ?? 0);
            if ($method->driver === 'cash_on_delivery') {
                $cashReceived = $cashReceived > 0 ? $cashReceived : 0;
            }

            // POS tickets intentionally do not capture or link customer identity.
            $customerUser = null;

            $prepared = [];
            $requestedByInventory = [];
            $firstProduct = Product::query()->whereKey((int) ($lines[0]['product_id'] ?? 0))->first();
            $currency = $firstProduct?->currency;
            if (! in_array($currency, ['CUP', 'USD'], true)) {
                throw ValidationException::withMessages(['items' => 'La venta debe corresponder a CUP o USD.']);
            }
            $cashTenderCurrency = strtoupper(trim((string) ($paymentDetails['cash_tender_currency'] ?? $currency)));
            if (! in_array($currency, ['CUP', 'USD'], true) || ! in_array($cashTenderCurrency, ['CUP', 'USD'], true)) {
                throw ValidationException::withMessages(['cash_tender_currency' => 'Selecciona una moneda de cobro válida (CUP o USD).']);
            }
            if ($isMixedCurrency && $method->driver !== 'cash_on_delivery') {
                throw ValidationException::withMessages(['paymentDetails' => 'Los pagos mixtos CUP/USD solo admiten efectivo en ambas monedas.']);
            }
            if ($isMixed && $cashTenderCurrency !== 'USD') {
                throw ValidationException::withMessages(['paymentDetails' => 'Los pagos mixtos con Zelle solo se permiten cobrando efectivo en USD.']);
            }
            $ratesSnapshot = ['available' => false, 'rates' => [], 'updated_at' => null];
            $sessionRate = 1.0;
            $tenderRate = 1.0;
            if ($isMixedCurrency || (($method->driver === 'cash_on_delivery' || $isMixed) && $currency !== $cashTenderCurrency)) {
                $ratesSnapshot = app(\App\Services\ElToque\RatesService::class)->latest();
                $rateFor = static function (string $code) use ($ratesSnapshot): float {
                    if ($code === 'CUP') {
                        return 1.0;
                    }
                    $rate = $ratesSnapshot['rates'][$code] ?? null;
                    if (! ($ratesSnapshot['available'] ?? false) || ($ratesSnapshot['stale'] ?? false) || ! is_numeric($rate) || (float) $rate <= 0) {
                        throw ValidationException::withMessages(['cash_tender_currency' => 'No hay una tasa vigente y válida de elTOQUE para '.$code.'.']);
                    }

                    // POS retail pricing uses the elTOQUE USD rate + 10 CUP per USD.
                    // Tender conversion must use the same effective rate, or a sale
                    // priced in CUP can reconcile short when a USD session is paid in CUP.
                    return $code === 'USD' ? (float) $rate + 10.0 : (float) $rate;
                };
                $sessionRate = $rateFor($currency);
                $tenderRate = $rateFor($cashTenderCurrency);
            }
            $subtotal = 0;
            $netSubtotal = 0;
            $itemDiscountTotal = 0;

            foreach ($lines as $index => $line) {
                $productId = (int) ($line['product_id'] ?? 0);
                $variantId = filled($line['product_variant_id'] ?? null) ? (int) $line['product_variant_id'] : null;
                $quantity = (int) ($line['quantity'] ?? 0);

                if ($productId < 1 || $quantity < 1) {
                    throw ValidationException::withMessages(["items.{$index}" => 'Cada línea debe tener un producto y una cantidad positiva.']);
                }

                $product = Product::query()->whereKey($productId)->where('status', Product::STATUS_ACTIVE)->lockForUpdate()->first();
                if (! $product) {
                    throw ValidationException::withMessages(["items.{$index}.product_id" => 'El producto no existe o no está activo.']);
                }

                $variant = null;
                if ($variantId === null && $product->variants()->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(["items.{$index}.product_variant_id" => 'Selecciona una variante para este producto.']);
                }

                if ($variantId !== null) {
                    $variant = ProductVariant::query()->whereKey($variantId)->where('product_id', $product->id)->where('is_active', true)->lockForUpdate()->first();
                    if (! $variant) {
                        throw ValidationException::withMessages(["items.{$index}.product_variant_id" => 'La variante no pertenece al producto o está inactiva.']);
                    }
                }

                if ($product->currency !== $currency) {
                    throw ValidationException::withMessages(["items.{$index}.product_id" => 'No se pueden mezclar monedas distintas en una misma sesión de caja.']);
                }

                $basePrice = (int) ($variant?->price_amount ?? $product->price_amount);
                $stockKey = $variant ? 'variant:'.$variant->id : 'product:'.$product->id;

                $inventory = Inventory::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->where('stock_key', $stockKey)
                    ->lockForUpdate()
                    ->first();

                if (! $inventory) {
                    throw ValidationException::withMessages(["items.{$index}.quantity" => 'No existe un registro de inventario para este producto en el almacén del terminal. No se puede vender sin control de existencias.']);
                }

                if ($inventory) {
                    $requestedByInventory[$inventory->id] = ($requestedByInventory[$inventory->id] ?? 0) + $quantity;

                    if ($inventory->available_quantity < $requestedByInventory[$inventory->id]) {
                        throw ValidationException::withMessages(["items.{$index}.quantity" => "Existencias insuficientes en el almacén {$warehouse->name}."]);
                    }
                    $balances = InventoryLocationBalance::query()
                        ->where('inventory_id', $inventory->id)
                        ->lockForUpdate()
                        ->orderBy('warehouse_location_id')
                        ->get();

                    if ($balances->sum('quantity_on_hand') < $requestedByInventory[$inventory->id]) {
                        throw ValidationException::withMessages(["items.{$index}.quantity" => 'Los saldos por ubicación no coinciden con el inventario agregado. Concilia el almacén antes de vender.']);
                    }
                }

                $pricing = app(PosPricingService::class)->priceLine($product, $variant, $inventory, $customerUser, $cashier, $warehouse->id, $currency);
                $price = $pricing['unit_price_amount'];
                $lineTotal = $price * $quantity;
                $originalLineTotal = $basePrice * $quantity;
                $lineDiscount = $pricing['discount_amount'] * $quantity;
                $subtotal += $originalLineTotal;
                $netSubtotal += $lineTotal;
                $itemDiscountTotal += $lineDiscount;
                $prepared[] = [
                    'product' => $product, 'variant' => $variant, 'inventory' => $inventory, 'quantity' => $quantity,
                    'price' => $price, 'originalPrice' => $basePrice, 'lineTotal' => $lineTotal,
                    'discountAmount' => $lineDiscount, 'unitCost' => $inventory?->acquisition_cost_amount,
                    'rule' => $pricing['rule'], 'approvedBy' => $pricing['approved_by'],
                ];
            }

            $orderPricing = app(PosPricingService::class)->priceOrderDiscount($netSubtotal, $prepared, $customerUser, $cashier, $warehouse->id, $currency);
            $orderDiscountAmount = $orderPricing['discount_amount'];
            $eligibleSubtotal = max(0, $netSubtotal - $orderDiscountAmount);
            $total = $eligibleSubtotal;
            $cashDueInTenderCurrency = (int) round($total * $sessionRate / $tenderRate);
            $discountTotal = $itemDiscountTotal + $orderDiscountAmount;
            if ($total <= 0) {
                throw ValidationException::withMessages(['discounts' => 'El total de la venta debe ser mayor que cero.']);
            }

            $cashAmount = $isMixed ? (int) ($paymentDetails['cash_amount'] ?? 0) : $cashDueInTenderCurrency;
            $mixedCupAmount = (int) ($paymentDetails['cup_amount'] ?? 0);
            $mixedUsdAmount = (int) ($paymentDetails['usd_amount'] ?? 0);
            $mixedRateScaled = null;
            $mixedCupEquivalent = null;
            $mixedUsdEquivalent = null;
            if ($isMixedCurrency) {
                $usdRate = $ratesSnapshot['rates']['USD'] ?? null;
                if (! ($ratesSnapshot['available'] ?? false) || ($ratesSnapshot['stale'] ?? false) || ! is_numeric($usdRate) || (float) $usdRate <= 0) {
                    throw ValidationException::withMessages(['paymentDetails' => 'No se puede aceptar el pago mixto sin una tasa vigente de elTOQUE.']);
                }
                $mixedRateScaled = (int) round(((float) $usdRate + 10.0) * 10000);
                if ($mixedRateScaled <= 0 || $mixedCupAmount <= 0 || $mixedUsdAmount <= 0 || $mixedCupAmount > 999999999 || $mixedUsdAmount > 999999999) {
                    throw ValidationException::withMessages(['paymentDetails' => 'Los importes CUP y USD deben ser positivos y la tasa debe ser válida.']);
                }
                $mixedCupEquivalent = $currency === 'CUP'
                    ? $mixedCupAmount
                    : intdiv(($mixedCupAmount * 10000) + intdiv($mixedRateScaled, 2), $mixedRateScaled);
                $mixedUsdEquivalent = $currency === 'USD'
                    ? $mixedUsdAmount
                    : intdiv(($mixedUsdAmount * $mixedRateScaled) + 5000, 10000);
                if (($mixedCupEquivalent + $mixedUsdEquivalent) !== $total) {
                    throw ValidationException::withMessages(['paymentDetails' => 'La suma convertida de CUP y USD no coincide exactamente con el total. Ajusta los importes; no se permite cobrar de más ni dejar saldo pendiente.']);
                }
            }
            $zelleAmount = $isMixed ? (int) ($paymentDetails['zelle_amount'] ?? 0) : 0;
            if ($isMixed) {
                if ($currency !== 'USD') {
                    throw ValidationException::withMessages(['paymentDetails' => 'Los pagos mixtos con Zelle solo están disponibles en USD.']);
                }
                if ($cashAmount <= 0 || $zelleAmount <= 0 || $cashAmount + $zelleAmount !== $total) {
                    throw ValidationException::withMessages(['paymentDetails' => 'Los importes de efectivo y Zelle deben ser positivos y sumar exactamente el total de la venta.']);
                }
                if ($cashReceived === 0) {
                    $cashReceived = $cashAmount;
                }
                if ($cashReceived < $cashAmount) {
                    throw ValidationException::withMessages(['cash_received_amount' => 'El efectivo recibido no puede ser inferior a la parte asignada al efectivo.']);
                }
            } else {
                if ($method->driver === 'cash_on_delivery' && $cashReceived > 0 && $cashReceived < $cashDueInTenderCurrency) {
                    throw ValidationException::withMessages(['cash_received_amount' => 'El efectivo recibido no puede ser inferior al total de la venta.']);
                }
                if ($method->driver === 'cash_on_delivery' && $cashReceived === 0) {
                    $cashReceived = $cashDueInTenderCurrency;
                }
            }
            $cashCollectedAmount = ($method->driver === 'cash_on_delivery' && ! $isMixedCurrency) ? $cashAmount : 0;
            if ($isMixedCurrency) {
                foreach (['CUP' => $mixedCupAmount, 'USD' => $mixedUsdAmount] as $tenderCurrency => $tenderAmount) {
                    $cashLimit = $terminal->cashLimitFor($tenderCurrency);
                    if ($cashLimit === null) continue;
                    $cashTotals = $lockedSession->movements()->where('currency', $tenderCurrency)
                        ->selectRaw('COALESCE(SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END), 0) as cash_in', [PosCashMovement::TYPE_CASH_IN, PosCashMovement::TYPE_SALE])
                        ->selectRaw('COALESCE(SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END), 0) as cash_out', [PosCashMovement::TYPE_CASH_OUT, PosCashMovement::TYPE_REFUND])
                        ->first();
                    $availableCash = ($tenderCurrency === $lockedSession->currency ? (int) $lockedSession->opening_cash_amount : 0)
                        + (int) $cashTotals->cash_in - (int) $cashTotals->cash_out;
                    if ($availableCash + $tenderAmount > $cashLimit) {
                        throw ValidationException::withMessages(['paymentDetails' => 'El pago mixto supera el límite de efectivo configurado para '.$tenderCurrency.'.']);
                    }
                }
            }
            $cashLimit = $terminal->cashLimitFor($cashTenderCurrency);
            if ($cashCollectedAmount > 0 && $cashLimit !== null) {
                $cashTotals = $lockedSession->movements()
                    ->selectRaw("COALESCE(SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END), 0) as cash_in", [
                        PosCashMovement::TYPE_CASH_IN, PosCashMovement::TYPE_SALE,
                    ])
                    ->selectRaw("COALESCE(SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END), 0) as cash_out", [
                        PosCashMovement::TYPE_CASH_OUT, PosCashMovement::TYPE_REFUND,
                    ])->first();
                $cashTotals = $lockedSession->movements()->where('currency', $cashTenderCurrency)->selectRaw("COALESCE(SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END), 0) as cash_in", [PosCashMovement::TYPE_CASH_IN, PosCashMovement::TYPE_SALE])->selectRaw("COALESCE(SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END), 0) as cash_out", [PosCashMovement::TYPE_CASH_OUT, PosCashMovement::TYPE_REFUND])->first();
                $availableCash = ($cashTenderCurrency === $currency ? (int) $lockedSession->opening_cash_amount : 0) + (int) $cashTotals->cash_in - (int) $cashTotals->cash_out;

                if ($availableCash + $cashCollectedAmount > $cashLimit) {
                    throw ValidationException::withMessages(['paymentDetails' => 'La venta supera el límite de efectivo configurado para este terminal. Registra una salida de efectivo autorizada antes de continuar.']);
                }
            }

            $zelleMethod = $isMixed
                ? PaymentMethod::query()->where('driver', 'zelle_manual')->where('is_enabled', true)->first()
                : null;
            if ($isMixed && ! $zelleMethod) {
                throw ValidationException::withMessages(['paymentDetails' => 'El método Zelle manual no está habilitado.']);
            }

            $order = Order::withoutEvents(fn () => Order::query()->create([
                'number' => 'POS-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
                'channel' => 'pos',
                'pos_terminal_id' => $terminal->id,
                'pos_warehouse_id' => $warehouse->id,
                'pos_cash_session_id' => $lockedSession->id,
                'cashier_id' => $cashierId,
                'public_token_hash' => hash('sha256', Str::random(64)),
                'user_id' => null,
                'customer_name' => 'Consumidor final',
                'customer_email' => '',
                'customer_phone' => 'N/A',
                'shipping_address' => 'Venta en establecimiento',
                'shipping_city' => $terminal->location->name,
                'shipping_country' => 'CU',
                'customer_note' => null,
                'currency' => $currency,
                'subtotal_amount' => $subtotal,
                'discount_amount' => $discountTotal,
                'shipping_amount' => 0,
                'tax_amount' => 0,
                'total_amount' => $total,
                'status' => $requiresReview ? Order::STATUS_PENDING : Order::STATUS_CONFIRMED,
                'payment_status' => $requiresReview ? 'awaiting_review' : 'paid',
                'placed_at' => now(),
                'confirmed_at' => $requiresReview ? null : now(),
                'inventory_processed_at' => $requiresReview ? null : now(),
            ]));

            if ($orderDiscountAmount > 0 && $orderPricing['rule']) {
                PosDiscountEvent::query()->create([
                    'order_id' => $order->id, 'pos_price_rule_id' => $orderPricing['rule']->id,
                    'applied_by' => $cashierId, 'approved_by' => $orderPricing['approved_by'],
                    'scope' => 'order', 'discount_amount' => $orderDiscountAmount,
                    'rule_snapshot' => ['name' => $orderPricing['rule']->name, 'rule_type' => $orderPricing['rule']->rule_type, 'value_amount' => $orderPricing['rule']->value_amount, 'currency' => $orderPricing['rule']->currency, 'warehouse_id' => $orderPricing['rule']->warehouse_id, 'customer_id' => $orderPricing['rule']->customer_id],
                ]);
            }

            foreach ($prepared as $line) {
                $product = $line['product'];
                $variant = $line['variant'];
                $inventory = $line['inventory'];
                $quantity = $line['quantity'];

                $orderItem = OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'inventory_id' => $inventory?->id,
                    'product_variant_id' => $variant?->id,
                    'product_name' => $product->name,
                    'variant_name' => $variant?->name,
                    'sku' => $variant?->sku ?: $product->sku,
                    'quantity' => $quantity,
                    'unit_price_amount' => $line['price'],
                    'original_unit_price_amount' => $line['originalPrice'],
                    'line_total_amount' => $line['lineTotal'],
                    'discount_amount' => $line['discountAmount'],
                    'unit_cost_amount' => $line['unitCost'],
                    'pos_price_rule_id' => $line['rule']?->id,
                    'currency' => $currency,
                ]);

                if ($line['discountAmount'] > 0 && $line['rule']) {
                    PosDiscountEvent::query()->create([
                        'order_id' => $order->id, 'order_item_id' => $orderItem->id,
                        'pos_price_rule_id' => $line['rule']->id, 'applied_by' => $cashierId,
                        'approved_by' => $line['approvedBy'], 'scope' => $line['rule']->scope,
                        'discount_amount' => $line['discountAmount'],
                        'rule_snapshot' => ['name' => $line['rule']->name, 'rule_type' => $line['rule']->rule_type, 'value_amount' => $line['rule']->value_amount, 'currency' => $line['rule']->currency, 'warehouse_id' => $line['rule']->warehouse_id, 'customer_id' => $line['rule']->customer_id],
                    ]);
                }

                if (! $inventory) {
                    continue;
                }

                if ($requiresReview) {
                    $inventory->increment('quantity_reserved', $quantity);
                    InventoryMovement::query()->create([
                        'inventory_id' => $inventory->id,
                        'user_id' => $cashierId,
                        'type' => 'reservation',
                        'quantity_delta' => -$quantity,
                        'reason' => 'Reserva POS pendiente de validar Zelle '.$order->number,
                        'reference_type' => Order::class,
                        'reference_id' => $order->id,
                        'metadata' => ['channel' => 'pos', 'terminal_id' => $terminal->id, 'order_item_id' => $orderItem->id],
                    ]);
                } else {
                $remaining = $quantity;
                $allocations = [];
                foreach ($inventory->locationBalances as $balance) {
                    if ($remaining <= 0) {
                        break;
                    }

                    $take = min($remaining, (int) $balance->quantity_on_hand);
                    if ($take <= 0) {
                        continue;
                    }

                    $balance->decrement('quantity_on_hand', $take);
                    $allocations[] = ['location_id' => $balance->warehouse_location_id, 'quantity' => $take];
                    $remaining -= $take;
                }

                if ($remaining > 0) {
                    throw ValidationException::withMessages(['inventory' => 'No fue posible asignar las unidades a ubicaciones físicas.']);
                }

                $inventory->decrement('quantity_on_hand', $quantity);
                InventoryMovement::query()->create([
                    'inventory_id' => $inventory->id,
                    'user_id' => $cashierId,
                    'type' => 'sale',
                    'quantity_delta' => -$quantity,
                    'from_location_id' => count($allocations) === 1 ? $allocations[0]['location_id'] : null,
                    'reason' => 'Venta POS '.$order->number,
                    'reference_type' => Order::class,
                    'reference_id' => $order->id,
                    'metadata' => ['channel' => 'pos', 'terminal_id' => $terminal->id, 'order_item_id' => $orderItem->id, 'location_allocations' => $allocations],
                ]);
                }
            }

            $proofPath = $requiresReview ? Storage::disk('local')->putFile('payment-proofs/pos', $paymentDetails['proof']) : null;

            if ($isMixedCurrency) {
                $conversionMetadata = [
                    'channel' => 'pos', 'terminal_id' => $terminal->id, 'cash_session_id' => $lockedSession->id,
                    'mixed_currency_payment' => true, 'sale_currency' => $currency, 'sale_total_amount' => $total,
                    'cup_amount' => $mixedCupAmount, 'usd_amount' => $mixedUsdAmount,
                    'cup_equivalent_in_sale_currency' => $mixedCupEquivalent,
                    'usd_equivalent_in_sale_currency' => $mixedUsdEquivalent,
                    'eltoque_usd_rate' => (float) $ratesSnapshot['rates']['USD'],
                    'effective_usd_cup_rate' => $mixedRateScaled / 10000,
                    'rates_updated_at' => $ratesSnapshot['updated_at'] ?? null,
                ];
                foreach ([['currency' => 'CUP', 'amount' => $mixedCupAmount], ['currency' => 'USD', 'amount' => $mixedUsdAmount]] as $part) {
                    $payment = Payment::query()->create([
                        'order_id' => $order->id, 'payment_method_id' => $method->id, 'driver' => 'cash_on_delivery',
                        'status' => Payment::STATUS_PAID, 'amount' => $part['amount'], 'currency' => $part['currency'],
                        'reviewed_by' => $cashierId, 'reviewed_at' => now(),
                        'review_note' => 'Componente en efectivo de pago mixto CUP/USD POS.',
                        'metadata' => array_merge($conversionMetadata, ['tender_currency' => $part['currency'], 'tender_amount' => $part['amount']]),
                    ]);
                    $payment->events()->create([
                        'from_status' => null, 'to_status' => Payment::STATUS_PAID, 'actor_id' => $cashierId,
                        'note' => 'Componente en efectivo '.$part['currency'].' de pago mixto POS.',
                        'metadata' => ['mixed_currency_payment' => true, 'currency' => $part['currency']],
                    ]);
                    $lockedSession->movements()->create([
                        'payment_id' => $payment->id, 'user_id' => $cashierId, 'type' => PosCashMovement::TYPE_SALE,
                        'amount' => $part['amount'], 'currency' => $part['currency'], 'reference' => $order->number,
                        'note' => 'Componente en efectivo de pago mixto CUP/USD POS.',
                        'metadata' => ['mixed_currency_payment' => true, 'sale_currency' => $currency, 'effective_usd_cup_rate' => $mixedRateScaled / 10000],
                    ]);
                }
            } elseif ($isMixed) {
                $cashPayment = Payment::query()->create([
                    'order_id' => $order->id,
                    'payment_method_id' => $method->id,
                    'driver' => 'cash_on_delivery',
                    'status' => Payment::STATUS_PAID,
                    'amount' => $cashAmount,
                    'currency' => $currency,
                    'reviewed_by' => $cashierId,
                    'reviewed_at' => now(),
                    'review_note' => 'Componente en efectivo de un pago mixto POS.',
                    'metadata' => [
                        'channel' => 'pos', 'terminal_id' => $terminal->id, 'cash_session_id' => $lockedSession->id,
                        'cash_received_amount' => $cashReceived, 'change_amount' => max(0, $cashReceived - $cashAmount),
                        'cash_tender_currency' => $cashTenderCurrency, 'cash_due_tender_amount' => $cashAmount,
                        'session_currency' => $currency, 'session_total_amount' => $total,
                        'session_rate_cup' => $sessionRate, 'tender_rate_cup' => $tenderRate,
                        'conversion_rate' => $sessionRate / $tenderRate, 'rates_updated_at' => $ratesSnapshot['updated_at'] ?? null,
                        'mixed_payment' => true,
                    ],
                ]);
                $cashPayment->events()->create([
                    'from_status' => null, 'to_status' => Payment::STATUS_PAID, 'actor_id' => $cashierId,
                    'note' => 'Componente en efectivo registrado en POS.', 'metadata' => ['mixed_payment' => true],
                ]);

                $zellePayment = Payment::query()->create([
                    'order_id' => $order->id,
                    'payment_method_id' => $zelleMethod->id,
                    'driver' => 'zelle_manual',
                    'status' => Payment::STATUS_AWAITING_REVIEW,
                    'amount' => $zelleAmount,
                    'currency' => $currency,
                    'reference' => trim((string) $paymentDetails['reference']),
                    'proof_path' => $proofPath,
                    'metadata' => [
                        'channel' => 'pos', 'terminal_id' => $terminal->id, 'cash_session_id' => $lockedSession->id,
                        'transfer_date' => $paymentDetails['transfer_date'], 'description' => trim((string) $paymentDetails['description']), 'mixed_payment' => true,
                    ],
                ]);
                $zellePayment->events()->create([
                    'from_status' => null, 'to_status' => Payment::STATUS_AWAITING_REVIEW, 'actor_id' => $cashierId,
                    'note' => 'Componente Zelle pendiente de validación en pago mixto POS.',
                    'metadata' => ['mixed_payment' => true, 'cash_payment_id' => $cashPayment->id],
                ]);
                $lockedSession->movements()->create([
                    'payment_id' => $cashPayment->id, 'user_id' => $cashierId, 'type' => PosCashMovement::TYPE_SALE,
                    'amount' => $cashAmount, 'currency' => $cashTenderCurrency, 'reference' => $order->number,
                    'note' => 'Componente en efectivo de pago mixto POS.',
                    'metadata' => ['mixed_payment' => true, 'zelle_pending_amount' => $zelleAmount],
                ]);
            } else {
                $payment = Payment::query()->create([
                    'order_id' => $order->id, 'payment_method_id' => $method->id, 'driver' => $method->driver,
                    'status' => $requiresReview ? Payment::STATUS_AWAITING_REVIEW : Payment::STATUS_PAID,
                    'amount' => $total, 'currency' => $currency,
                    'reference' => $requiresReview ? trim((string) $paymentDetails['reference']) : null,
                    'proof_path' => $proofPath,
                    'reviewed_by' => $requiresReview ? null : $cashierId,
                    'reviewed_at' => $requiresReview ? null : now(),
                    'review_note' => $requiresReview ? null : 'Cobro registrado en terminal POS.',
                    'metadata' => [
                        'channel' => 'pos', 'terminal_id' => $terminal->id, 'cash_session_id' => $lockedSession->id,
                        'transfer_date' => $requiresReview ? $paymentDetails['transfer_date'] : null,
                        'description' => $requiresReview ? trim((string) $paymentDetails['description']) : null,
                        'cash_received_amount' => $requiresReview ? null : $cashReceived,
                        'change_amount' => $requiresReview ? null : max(0, $cashReceived - $cashDueInTenderCurrency),
                        'cash_tender_currency' => $cashTenderCurrency, 'cash_due_tender_amount' => $cashDueInTenderCurrency,
                        'session_currency' => $currency, 'session_total_amount' => $total,
                        'session_rate_cup' => $sessionRate, 'tender_rate_cup' => $tenderRate,
                        'conversion_rate' => $sessionRate / $tenderRate, 'rates_updated_at' => $ratesSnapshot['updated_at'] ?? null,
                    ],
                ]);
                $payment->events()->create([
                    'from_status' => null,
                    'to_status' => $requiresReview ? Payment::STATUS_AWAITING_REVIEW : Payment::STATUS_PAID,
                    'actor_id' => $cashierId,
                    'note' => $requiresReview ? 'Pago Zelle POS pendiente de validación.' : 'Cobro de venta POS.',
                    'metadata' => ['channel' => 'pos', 'cash_session_id' => $lockedSession->id],
                ]);
                if (! $requiresReview) {
                    $lockedSession->movements()->create([
                        'payment_id' => $payment->id, 'user_id' => $cashierId, 'type' => PosCashMovement::TYPE_SALE,
                        'amount' => $cashDueInTenderCurrency, 'currency' => $cashTenderCurrency, 'reference' => $order->number,
                        'note' => 'Cobro de venta POS.',
                    ]);
                }
            }

            if (! $requiresReview) {
            }

            return $order->load(['items', 'payments.method', 'posTerminal', 'posCashSession']);
        });
    }
}
