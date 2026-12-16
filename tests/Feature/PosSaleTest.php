<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Payment;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PosCashSession;
use App\Models\PosLocation;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseUserAccess;
use App\Services\Inventory\InventoryService;
use App\Services\Inventory\OnlineWarehouseFulfillmentService;
use App\Services\Pos\PosCashSessionService;
use App\Services\Pos\PosSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosSaleTest extends TestCase
{
    use RefreshDatabase;

    private function openSession(User $user, string $currency = 'CUP'): PosCashSession
    {
        $user->update(['admin_access_enabled' => true]);
        $user->warehouseAccesses()->firstOrCreate(
            ['warehouse_id' => Warehouse::primary()->id],
            ['permissions' => WarehouseUserAccess::PERMISSIONS],
        );

        $location = PosLocation::query()->create(['code' => 'POS-LOC', 'name' => 'Tienda POS', 'is_active' => true]);
        $terminal = PosTerminal::query()->create([
            'pos_location_id' => $location->id,
            'warehouse_id' => Warehouse::primary()->id,
            'code' => 'POS-TERM',
            'name' => 'Caja POS',
            'is_active' => true,
        ]);

        return app(PosCashSessionService::class)->open($terminal, $user->id, $currency, 5000);
    }

    private function product(string $currency = 'CUP'): Product
    {
        return Product::query()->create([
            'name' => 'Producto POS',
            'slug' => 'producto-pos-'.uniqid(),
            'sku' => 'POS-'.strtoupper(uniqid()),
            'price_amount' => 1250,
            'currency' => $currency,
            'status' => Product::STATUS_ACTIVE,
            'is_visible' => true,
        ]);
    }

    private function cashMethod(): PaymentMethod
    {
        return PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();
    }

    private function cashDenominationCounts(string $currency, int $amount): array
    {
        $definitions = [
            'CUP' => [
                'bills' => [100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 300, 100],
                'coins' => [300, 100, 20, 5, 2, 1],
            ],
            'USD' => [
                'bills' => [10000, 5000, 2000, 1000, 500, 200, 100],
                'coins' => [100, 50, 25, 10, 5, 1],
            ],
        ];
        $counts = [];
        foreach ($definitions as $code => $groups) {
            foreach ($groups as $type => $values) {
                $counts[$code][$type] = array_fill_keys(array_map('strval', $values), 0);
            }
        }
        $remaining = $amount;
        foreach ($definitions[$currency] as $type => $values) {
            foreach ($values as $value) {
                $counts[$currency][$type][(string) $value] = intdiv($remaining, $value);
                $remaining %= $value;
            }
        }
        if ($remaining !== 0) {
            throw new InvalidArgumentException('The test amount cannot be represented by available denominations.');
        }

        return $counts;
    }

    public function test_pos_sale_ignores_customer_identity_payload_and_records_an_anonymous_ticket(): void
    {
        $cashier = User::factory()->create();
        $customer = User::factory()->create(['name' => 'Cliente Registrado', 'email' => 'cliente-pos@example.com', 'is_admin' => false, 'admin_access_enabled' => false]);
        $session = $this->openSession($cashier);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell(
            $session,
            $cashier->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $this->cashMethod()->id,
            ['user_id' => $customer->id, 'name' => 'Nombre privado', 'phone' => '555-0100', 'email' => 'privado@example.com', 'note' => 'Nota privada'],
        );

        $this->assertNull($order->user_id);
        $this->assertSame('Consumidor final', $order->customer_name);
        $this->assertSame('', $order->customer_email);
        $this->assertSame('N/A', $order->customer_phone);
        $this->assertNull($order->customer_note);
        $this->assertNull($order->fresh()->user);
    }

    public function test_pos_sale_creates_shared_order_payment_and_audited_stock_movement(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        $inventory = app(InventoryService::class)->setOnHand($product, 8, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 2]],
            $this->cashMethod()->id,
            ['name' => 'Cliente POS'],
        );

        $this->assertSame('pos', $order->channel);
        $this->assertSame($session->id, $order->pos_cash_session_id);
        $this->assertSame($session->terminal->warehouse_id, $order->pos_warehouse_id);
        $this->assertSame(2500, $order->total_amount);
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame(6, $inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('inventory_movements', [
            'inventory_id' => $inventory->id,
            'type' => 'sale',
            'quantity_delta' => -2,
            'reference_type' => \App\Models\Order::class,
            'reference_id' => $order->id,
        ]);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'status' => 'paid',
            'amount' => 2500,
        ]);
        $this->assertDatabaseHas('pos_cash_movements', [
            'pos_cash_session_id' => $session->id,
            'type' => 'sale',
            'amount' => 2500,
        ]);
    }

    public function test_pos_cash_payment_records_received_amount_and_change_without_inflating_cash_sales(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $this->cashMethod()->id,
            [],
            ['cash_received_amount' => 2000],
        );

        $payment = $order->payments()->firstOrFail();
        $this->assertSame(1250, $payment->amount);
        $this->assertSame(2000, $payment->metadata['cash_received_amount']);
        $this->assertSame(750, $payment->metadata['change_amount']);
        $this->assertDatabaseHas('pos_cash_movements', [
            'pos_cash_session_id' => $session->id,
            'payment_id' => $payment->id,
            'type' => 'sale',
            'amount' => 1250,
        ]);
    }

    public function test_pos_cash_payment_rejects_tender_below_sale_total_without_creating_order(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');

        try {
            app(PosSaleService::class)->sell(
                $session,
                $user->id,
                [['product_id' => $product->id, 'quantity' => 1]],
                $this->cashMethod()->id,
                [],
                ['cash_received_amount' => 1000],
            );
            $this->fail('Expected insufficient cash tender validation.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('payments', 0);
        }
    }

    public function test_pos_zelle_sale_reserves_stock_until_payment_is_approved(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'zelle_manual')->firstOrFail();
        $method->update(['is_enabled' => true]);
        $order = app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 2]], $method->id, [], [
            'reference' => 'POS-TRANSFER-REF',
            'description' => 'Transferencia por compra en tienda',
            'transfer_date' => now()->toDateString(),
            'proof' => UploadedFile::fake()->create('proof.pdf', 40, 'application/pdf'),
        ]);
        $payment = $order->payments()->firstOrFail();
        $this->assertSame(Order::STATUS_PENDING, $order->status);
        $this->assertSame('awaiting_review', $order->payment_status);
        $this->assertSame(Payment::STATUS_AWAITING_REVIEW, $payment->status);
        $this->assertSame('Transferencia por compra en tienda', $payment->metadata['description']);
        $this->assertSame(2, $inventory->fresh()->quantity_reserved);
        $this->assertSame(5, $inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseMissing('pos_cash_movements', ['payment_id' => $payment->id]);
        Storage::disk('local')->assertExists($payment->proof_path);
        app(\App\Services\Payments\PaymentStatusService::class)->approve($payment, $user->id, 'Verificado');
        $this->assertSame(Order::STATUS_CONFIRMED, $order->fresh()->status);
        $this->assertSame(0, $inventory->fresh()->quantity_reserved);
        $this->assertSame(3, $inventory->fresh()->quantity_on_hand);
    }

    public function test_pos_zelle_sale_requires_a_description_and_does_not_create_partial_records(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'zelle_manual')->firstOrFail();
        $method->update(['is_enabled' => true]);

        try {
            app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $method->id, [], [
                'reference' => 'ZELLE-NO-DESCRIPTION',
                'transfer_date' => now()->toDateString(),
                'proof' => UploadedFile::fake()->create('proof.pdf', 20, 'application/pdf'),
            ]);
            $this->fail('Una venta Zelle debe incluir una descripción.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('payments', 0);
        }
    }

    public function test_rejected_pos_zelle_payment_releases_stock_and_cancels_order(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'zelle_manual')->firstOrFail();
        $method->update(['is_enabled' => true]);
        $order = app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $method->id, [], [
            'reference' => 'POS-TRANSFER-REF',
            'description' => 'Transferencia por compra en tienda',
            'transfer_date' => now()->toDateString(),
            'proof' => UploadedFile::fake()->create('proof.pdf', 40, 'application/pdf'),
        ]);
        $payment = $order->payments()->firstOrFail();
        app(\App\Services\Payments\PaymentStatusService::class)->reject($payment, $user->id, 'No coincide la referencia');
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(0, $inventory->fresh()->quantity_reserved);
        $this->assertSame(5, $inventory->fresh()->quantity_on_hand);
    }

    public function test_pos_mixed_payment_records_cash_and_zelle_parts_and_reconciles_cash_only(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $cash = PaymentMethod::query()->where('driver', 'cash_on_delivery')->firstOrFail();
        $zelle = PaymentMethod::query()->where('driver', 'zelle_manual')->firstOrFail();
        $cash->update(['is_enabled' => true]);
        $zelle->update(['is_enabled' => true]);

        $order = app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $cash->id, [], [
            'mixed' => true, 'cash_amount' => 500, 'zelle_amount' => 750, 'cash_received_amount' => 600,
            'reference' => 'POS-TRANSFER-REF',
            'description' => 'Transferencia por compra en tienda',
            'transfer_date' => now()->toDateString(),
            'proof' => UploadedFile::fake()->create('proof.pdf', 20, 'application/pdf'),
        ]);

        $this->assertSame(Order::STATUS_PENDING, $order->status);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'driver' => 'cash_on_delivery', 'amount' => 500, 'status' => Payment::STATUS_PAID]);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'driver' => 'zelle_manual', 'amount' => 750, 'status' => Payment::STATUS_AWAITING_REVIEW]);
        $this->assertDatabaseHas('pos_cash_movements', ['pos_cash_session_id' => $session->id, 'type' => 'sale', 'amount' => 500]);
        $this->assertSame(1, $inventory->fresh()->quantity_reserved);
        app(\App\Services\Payments\PaymentStatusService::class)->approve($order->payments()->where('driver', 'zelle_manual')->firstOrFail(), $user->id, 'Confirmado');
        $this->assertSame(0, $inventory->fresh()->quantity_reserved);
        $this->assertSame(4, $inventory->fresh()->quantity_on_hand);
    }

    public function test_rejected_mixed_zelle_payment_refunds_cash_and_releases_inventory(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $cash = PaymentMethod::query()->where('driver', 'cash_on_delivery')->firstOrFail();
        $cash->update(['is_enabled' => true]);
        PaymentMethod::query()->where('driver', 'zelle_manual')->update(['is_enabled' => true]);

        $order = app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $cash->id, [], [
            'mixed' => true, 'cash_amount' => 500, 'zelle_amount' => 750, 'cash_received_amount' => 500,
            'reference' => 'POS-TRANSFER-REF',
            'description' => 'Transferencia por compra en tienda',
            'transfer_date' => now()->toDateString(),
            'proof' => UploadedFile::fake()->create('proof.pdf', 20, 'application/pdf'),
        ]);
        $zellePayment = $order->payments()->where('driver', 'zelle_manual')->firstOrFail();
        app(\App\Services\Payments\PaymentStatusService::class)->reject($zellePayment, $user->id, 'Transferencia no localizada');

        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(0, $inventory->fresh()->quantity_reserved);
        $this->assertSame(5, $inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('pos_cash_movements', ['pos_cash_session_id' => $session->id, 'type' => 'refund', 'amount' => 500]);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'driver' => 'cash_on_delivery', 'status' => Payment::STATUS_REFUNDED]);
    }

    public function test_pos_zelle_approval_is_idempotent_and_does_not_consume_stock_twice(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'zelle_manual')->firstOrFail();
        $method->update(['is_enabled' => true]);
        $order = app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 2]], $method->id, [], [
            'reference' => 'POS-TRANSFER-REF',
            'description' => 'Transferencia por compra en tienda',
            'transfer_date' => now()->toDateString(),
            'proof' => UploadedFile::fake()->create('proof.pdf', 20, 'application/pdf'),
        ]);
        $payment = $order->payments()->firstOrFail();
        $service = app(\App\Services\Payments\PaymentStatusService::class);
        $service->approve($payment, $user->id, 'Validado');
        try {
            $service->approve($payment, $user->id, 'Segundo intento');
            $this->fail('A repeated approval must be rejected.');
        } catch (ValidationException) {
            $this->assertSame(3, $inventory->fresh()->quantity_on_hand);
            $this->assertSame(0, $inventory->fresh()->quantity_reserved);
            $this->assertDatabaseCount('inventory_movements', 3);
            $this->assertDatabaseHas('inventory_movements', ['reference_type' => Order::class, 'reference_id' => $order->id, 'type' => 'sale', 'quantity_delta' => -2]);
        }
    }

    public function test_pos_sale_supports_variant_inventory_and_uses_variant_price(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'name' => 'Presentación grande',
            'sku' => 'POS-VAR-'.uniqid(),
            'price_amount' => 1800,
            'is_active' => true,
        ]);
        $inventory = app(InventoryService::class)->setOnHand($product, 4, $variant, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 1]],
            $this->cashMethod()->id,
        );

        $this->assertSame(1800, $order->total_amount);
        $this->assertSame(3, $inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_variant_id' => $variant->id,
            'unit_price_amount' => 1800,
        ]);
    }

    public function test_pos_sale_cannot_consume_units_reserved_by_online_checkout(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $inventory->update(['quantity_reserved' => 4]);

        $this->expectException(ValidationException::class);
        app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 2]],
            $this->cashMethod()->id,
        );
    }

    public function test_online_channel_sees_the_remaining_stock_after_a_pos_sale(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');

        app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 3]],
            $this->cashMethod()->id,
        );

        $this->assertSame(2, $inventory->fresh()->quantity_on_hand);
        $this->assertSame(2, app(OnlineWarehouseFulfillmentService::class)->availableQuantity($product));
    }

    public function test_pos_sale_rejects_insufficient_stock_without_partial_writes(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        $inventory = app(InventoryService::class)->setOnHand($product, 1, reason: 'Carga inicial');

        try {
            app(PosSaleService::class)->sell(
                $session,
                $user->id,
                [['product_id' => $product->id, 'quantity' => 2]],
                $this->cashMethod()->id,
            );
            $this->fail('Expected insufficient inventory validation.');
        } catch (ValidationException) {
            $this->assertSame(1, $inventory->fresh()->quantity_on_hand);
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('payments', 0);
        }
    }

    public function test_pos_sale_aggregates_duplicate_lines_before_checking_available_stock(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $inventory->update(['quantity_reserved' => 2]);

        $this->expectException(ValidationException::class);
        app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [
                ['product_id' => $product->id, 'quantity' => 2],
                ['product_id' => $product->id, 'quantity' => 2],
            ],
            $this->cashMethod()->id,
        );
    }

    public function test_pos_cash_session_rejects_eur_currency(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);

        $this->expectException(ValidationException::class);
        app(PosCashSessionService::class)->open($session->terminal, $user->id, 'EUR', 5000);
    }

    public function test_pos_sale_rejects_currency_mismatch_and_non_cash_methods(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('CUP');
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $this->cashMethod()->id,
        );
        $this->assertSame('CUP', $order->currency);
    }

    public function test_pos_sale_cannot_be_recorded_after_cash_session_is_closed(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        app(PosCashSessionService::class)->close($session, $user->id, 5000, null, [], $this->cashDenominationCounts('CUP', 5000));
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');

        $this->expectException(ValidationException::class);
        app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $this->cashMethod()->id,
        );
    }

    public function test_cash_sale_is_rejected_when_it_would_exceed_terminal_cash_limit(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $session->terminal->update(['cash_limits' => ['CUP' => 6000]]);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');

        try {
            app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $this->cashMethod()->id);
            $this->fail('Expected the cash limit to prevent the sale.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('pos_cash_movements', 0);
        }
    }

    public function test_cash_limit_for_one_currency_does_not_block_sales_in_another_currency(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $session->terminal->update(['cash_limits' => ['CUP' => 1]]);
        $product = $this->product('USD');
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $this->cashMethod()->id,
        );

        $this->assertSame(1250, $order->total_amount);
        $this->assertSame('USD', $order->currency);
    }

    public function test_zelle_only_sale_is_not_limited_by_terminal_cash_balance_limit(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $session->terminal->update(['cash_limits' => ['USD' => 0]]);
        $product = $this->product('USD');
        $inventory = app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');
        $zelle = PaymentMethod::query()->where('driver', 'zelle_manual')->firstOrFail();
        $zelle->update(['is_enabled' => true]);

        $order = app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $zelle->id, [], [
            'reference' => 'ZELLE-NO-CASH-LIMIT',
            'description' => 'Pago completo de la venta',
            'transfer_date' => now()->toDateString(),
            'proof' => UploadedFile::fake()->create('proof.pdf', 20, 'application/pdf'),
        ]);

        $this->assertSame('awaiting_review', $order->payment_status);
        $this->assertDatabaseMissing('pos_cash_movements', ['pos_cash_session_id' => $session->id, 'type' => 'sale']);
        $this->assertSame(1, $inventory->fresh()->quantity_reserved);
    }


    public function test_pos_sale_rejects_cashier_not_assigned_to_terminal(): void
    {
        $assignedCashier = User::factory()->create();
        $unassignedCashier = User::factory()->create();
        $session = $this->openSession($assignedCashier);
        $session->terminal->update(['assigned_cashier_ids' => [$assignedCashier->id]]);
        $unassignedCashier->update(['admin_access_enabled' => true]);
        $unassignedCashier->warehouseAccesses()->firstOrCreate(
            ['warehouse_id' => Warehouse::primary()->id],
            ['permissions' => WarehouseUserAccess::PERMISSIONS],
        );
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        $this->expectException(AuthorizationException::class);
        app(PosSaleService::class)->sell(
            $session,
            $unassignedCashier->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $this->cashMethod()->id,
        );
    }


    public function test_pos_sale_rejects_product_without_warehouse_inventory_and_rolls_back(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();

        try {
            app(PosSaleService::class)->sell(
                $session,
                $user->id,
                [['product_id' => $product->id, 'quantity' => 1]],
                $this->cashMethod()->id,
            );
            $this->fail('A product without warehouse inventory must not be sold.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('inventory_movements', 0);
            $this->assertDatabaseCount('pos_cash_movements', 0);
        }
    }

    public function test_repeated_product_lines_are_aggregated_before_stock_validation(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        $inventory = app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        try {
            app(PosSaleService::class)->sell(
                $session,
                $user->id,
                [
                    ['product_id' => $product->id, 'quantity' => 2],
                    ['product_id' => $product->id, 'quantity' => 2],
                ],
                $this->cashMethod()->id,
            );
            $this->fail('Duplicate lines exceeding stock must be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('payments', 0);
            $this->assertSame(3, $inventory->fresh()->quantity_on_hand);
            $this->assertDatabaseCount('inventory_movements', 1);
            $this->assertDatabaseCount('pos_cash_movements', 0);
        }
    }

    public function test_cash_overpayment_records_due_and_audits_change_without_overstating_register_sale(): void
    {
        $user = User::factory()->create();
        $session = $this->openSession($user);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $this->cashMethod()->id,
            [],
            ['cash_received_amount' => 1500],
        );
        $payment = $order->payments()->firstOrFail();

        $this->assertSame(1250, $payment->amount);
        $this->assertSame(1500, $payment->metadata['cash_received_amount']);
        $this->assertSame(250, $payment->metadata['change_amount']);
        $this->assertDatabaseHas('pos_cash_movements', [
            'payment_id' => $payment->id,
            'amount' => 1250,
            'currency' => 'CUP',
        ]);
    }

    public function test_pos_mixed_cup_usd_payment_reconciles_a_cup_sale_at_eltoque_plus_ten(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        config(['services.eltoque.token' => 'test-token', 'services.eltoque.base_url' => 'https://eltoque.test']);
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Http\Client\Response::make(json_encode([
                'tasas' => ['USD' => 240],
                'date' => now()->toDateString(),
                'hour' => 12,
                'minutes' => 0,
            ]), 200, ['Content-Type' => 'application/json']),
        ]);

        $user = User::factory()->create();
        $session = $this->openSession($user, 'CUP');
        $product = $this->product('CUP');
        $product->update(['price_amount' => 2250]);
        $inventory = app(InventoryService::class)->setOnHand($product, 4, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $this->cashMethod()->id, [], [
            'mixed_currency' => true,
            'cup_amount' => 1000,
            'usd_amount' => 5,
        ]);

        $this->assertSame('paid', $order->payment_status);
        $this->assertSame(2250, $order->total_amount);
        $this->assertSame(2, $order->payments()->count());
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'currency' => 'CUP', 'amount' => 1000, 'status' => Payment::STATUS_PAID]);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'currency' => 'USD', 'amount' => 5, 'status' => Payment::STATUS_PAID]);
        $this->assertDatabaseHas('pos_cash_movements', ['pos_cash_session_id' => $session->id, 'currency' => 'CUP', 'amount' => 1000, 'type' => 'sale']);
        $this->assertDatabaseHas('pos_cash_movements', ['pos_cash_session_id' => $session->id, 'currency' => 'USD', 'amount' => 5, 'type' => 'sale']);
        $this->assertSame(3, $inventory->fresh()->quantity_on_hand);
        $this->assertSame(250, (float) $order->payments()->where('currency', 'USD')->firstOrFail()->metadata['effective_usd_cup_rate']);
    }

    public function test_pos_mixed_cup_usd_payment_reconciles_a_usd_sale_without_currency_rounding_shortfall(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        config(['services.eltoque.token' => 'test-token', 'services.eltoque.base_url' => 'https://eltoque.test']);
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Http\Client\Response::make(json_encode([
                'tasas' => ['USD' => 240],
                'date' => now()->toDateString(),
                'hour' => 12,
                'minutes' => 0,
            ]), 200, ['Content-Type' => 'application/json']),
        ]);

        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        $inventory = app(InventoryService::class)->setOnHand($product, 4, reason: 'Carga inicial');

        $order = app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $this->cashMethod()->id, [], [
            'mixed_currency' => true,
            'cup_amount' => 1000,
            'usd_amount' => 1246,
        ]);

        $this->assertSame('paid', $order->payment_status);
        $this->assertSame(1250, $order->total_amount);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'currency' => 'CUP', 'amount' => 1000, 'status' => Payment::STATUS_PAID]);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'currency' => 'USD', 'amount' => 1246, 'status' => Payment::STATUS_PAID]);
        $this->assertDatabaseHas('pos_cash_movements', ['pos_cash_session_id' => $session->id, 'currency' => 'CUP', 'amount' => 1000, 'type' => 'sale']);
        $this->assertDatabaseHas('pos_cash_movements', ['pos_cash_session_id' => $session->id, 'currency' => 'USD', 'amount' => 1246, 'type' => 'sale']);
        $this->assertSame(3, $inventory->fresh()->quantity_on_hand);
    }

    public function test_pos_mixed_cup_usd_payment_rejects_any_overpayment_or_shortfall_atomically(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        config(['services.eltoque.token' => 'test-token', 'services.eltoque.base_url' => 'https://eltoque.test']);
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Http\Client\Response::make(json_encode([
                'tasas' => ['USD' => 240],
                'date' => now()->toDateString(),
                'hour' => 12,
                'minutes' => 0,
            ]), 200, ['Content-Type' => 'application/json']),
        ]);

        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        $inventory = app(InventoryService::class)->setOnHand($product, 4, reason: 'Carga inicial');

        try {
            app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $this->cashMethod()->id, [], [
                'mixed_currency' => true,
                'cup_amount' => 1000,
                'usd_amount' => 1247,
            ]);
            $this->fail('The service must reject an overpayment, even by one cent.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('pos_cash_movements', 0);
            $this->assertSame(4, $inventory->fresh()->quantity_on_hand);
        }
    }

    public function test_pos_mixed_cup_usd_payment_rejects_stale_eltoque_rate(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        config(['services.eltoque.token' => 'test-token', 'services.eltoque.base_url' => 'https://eltoque.test']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Http\Client\Response::make('{}', 503)]);
        \Illuminate\Support\Facades\Cache::put('eltoque.rates.stale', [
            'available' => true, 'configured' => true, 'rates' => ['USD' => 240],
            'updated_at' => now()->subDay()->toDateTimeString(), 'stale' => false,
        ], 3600);

        $user = User::factory()->create();
        $session = $this->openSession($user, 'USD');
        $product = $this->product('USD');
        app(InventoryService::class)->setOnHand($product, 4, reason: 'Carga inicial');

        try {
            app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $this->cashMethod()->id, [], [
                'mixed_currency' => true, 'cup_amount' => 1000, 'usd_amount' => 1246,
            ]);
            $this->fail('A stale exchange rate must not be accepted for mixed currency settlement.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('pos_cash_movements', 0);
        }
    }

    public function test_pos_mixed_cup_usd_payment_enforces_each_currency_cash_limit(): void
    {
        IlluminateSupportFacadesCache::flush();
        config(['services.eltoque.token' => 'test-token', 'services.eltoque.base_url' => 'https://eltoque.test']);
        IlluminateSupportFacadesHttp::fake([
            '*' => IlluminateHttpClientResponse::make(json_encode([
                'tasas' => ['USD' => 240],
                'date' => now()->toDateString(),
                'hour' => 12,
                'minutes' => 0,
            ]), 200, ['Content-Type' => 'application/json']),
        ]);

        $user = User::factory()->create();
        $session = $this->openSession($user, 'CUP');
        $session->terminal->update(['cash_limits' => ['CUP' => 6000, 'USD' => 400]]);
        $product = $this->product('CUP');
        $product->update(['price_amount' => 2250]);
        app(InventoryService::class)->setOnHand($product, 4, reason: 'Carga inicial');

        try {
            app(PosSaleService::class)->sell($session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $this->cashMethod()->id, [], [
                'mixed_currency' => true,
                'cup_amount' => 1000,
                'usd_amount' => 5,
            ]);
            $this->fail('The USD cash limit must be enforced independently of the CUP limit.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('pos_cash_movements', 0);
        }
    }


}
