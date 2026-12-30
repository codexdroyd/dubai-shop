<?php

namespace Tests\Feature;

use App\Filament\Pages\PosSales;
use App\Models\AdminRole;
use App\Models\PaymentMethod;
use App\Models\PosLocation;
use App\Models\PosCashSession;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseUserAccess;
use App\Services\Inventory\InventoryService;
use App\Services\Pos\PosCashSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PosSalesInterfaceTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        $user = User::factory()->create();
        $user->update(['admin_access_enabled' => true]);
        $user->roles()->attach(AdminRole::query()->where('slug', 'pos-cashier')->firstOrFail());
        $user->warehouseAccesses()->create([
            'warehouse_id' => Warehouse::primary()->id,
            'permissions' => WarehouseUserAccess::PERMISSIONS,
        ]);

        return $user;
    }

    private function terminal(): PosTerminal
    {
        $location = PosLocation::query()->create(['code' => 'POS-UI', 'name' => 'Tienda POS', 'is_active' => true]);

        return PosTerminal::query()->create([
            'pos_location_id' => $location->id,
            'warehouse_id' => Warehouse::primary()->id,
            'code' => 'POS-UI-01',
            'name' => 'Caja POS',
            'is_active' => true,
        ]);
    }

    private function product(): Product
    {
        return Product::query()->create([
            'name' => 'Producto interfaz POS',
            'slug' => 'producto-interfaz-pos',
            'sku' => 'POS-UI-001',
            'price_amount' => 1250,
            'currency' => 'CUP',
            'status' => Product::STATUS_ACTIVE,
            'is_visible' => true,
        ]);
    }

    public function test_cashier_can_open_the_pos_interface_and_load_their_session_products(): void
    {
        $this->withoutVite();
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 6, reason: 'Carga inicial');

        $this->actingAs($user)->get('/admin/pos-sales')->assertOk();

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->assertSee('Terminal de ventas')
            ->assertSee('Producto interfaz POS')
            ->assertSee('Caja POS')
            ->assertSee('Realizar arqueo y cerrar caja')
            ->assertSee('Arqueo y cierre de caja')
            ->assertDontSee('Arqueo físico obligatorio por denominación')
            ->assertDontSee('Buscar cliente por nombre o correo')
            ->assertDontSee('Nombre del cliente ocasional')
            ->assertDontSee('Teléfono para esta venta')
            ->assertDontSee('Crear y vincular cliente')
            ->assertDontSee('Puntos disponibles')
            ->assertDontSee('Últimas compras');
    }

    public function test_pos_product_catalog_hides_products_without_sellable_stock_in_the_session_warehouse(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);

        $available = $this->product();
        $available->update(['sku' => 'POS-UI-101', 'slug' => 'producto-interfaz-pos-con-existencia']);
        app(InventoryService::class)->setOnHand($available, 5, reason: 'Carga inicial');

        $zeroStock = $this->product();
        $zeroStock->update(['name' => 'Producto sin existencia', 'slug' => 'producto-sin-existencia', 'sku' => 'POS-UI-102']);
        app(InventoryService::class)->setOnHand($zeroStock, 0, reason: 'Sin existencia');

        $missingInventory = $this->product();
        $missingInventory->update(['name' => 'Producto sin registro de almacén', 'slug' => 'producto-sin-registro-almacen', 'sku' => 'POS-UI-103']);

        $reservedStock = $this->product();
        $reservedStock->update(['name' => 'Producto totalmente reservado', 'slug' => 'producto-totalmente-reservado', 'sku' => 'POS-UI-104']);
        $inventory = app(InventoryService::class)->setOnHand($reservedStock, 2, reason: 'Carga inicial');
        $inventory->update(['quantity_reserved' => 2]);

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->assertSee('Producto interfaz POS')
            ->assertDontSee('Producto sin existencia')
            ->assertDontSee('Producto sin registro de almacén')
            ->assertDontSee('Producto totalmente reservado');
    }

    public function test_user_with_only_view_permission_cannot_open_a_cash_session_from_the_sales_interface(): void
    {
        $role = AdminRole::query()->create([
            'name' => 'POS solo consulta',
            'slug' => 'pos-view-only',
            'permissions' => ['panel.access', 'pos_cash_sessions.view'],
        ]);
        $user = User::factory()->create(['admin_access_enabled' => true]);
        $user->roles()->attach($role);
        $user->warehouseAccesses()->create([
            'warehouse_id' => Warehouse::primary()->id,
            'permissions' => WarehouseUserAccess::PERMISSIONS,
        ]);
        $terminal = $this->terminal();

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->set('terminalId', $terminal->id)
            ->call('openCashSession')
            ->assertForbidden();
    }

    public function test_cashier_can_open_a_cash_session_using_the_selected_terminal_property(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->set('terminalId', $terminal->id)
            ->set('openingAmountCUP', '500.00')
            ->set('openingAmountUSD', '20.00')
            ->call('openCashSession')
            ->assertSet('cashSessionId', fn ($id) => $id !== null)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('pos_cash_sessions', [
            'pos_terminal_id' => $terminal->id,
            'opened_by' => $user->id,
            'status' => 'open',
            'currency' => 'CUP',
            'opening_cash_amount' => 50000,
            'opening_cash_by_currency' => json_encode(['CUP' => 50000, 'USD' => 2000]),
        ]);
    }

    public function test_live_pos_cash_balance_includes_opening_funds_in_both_currencies(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 50000, null, null, 2000);

        $session->movements()->create([
            'user_id' => $user->id,
            'type' => 'cash_out',
            'amount' => 5000,
            'currency' => 'CUP',
            'note' => 'Salida en CUP',
        ]);
        $session->movements()->create([
            'user_id' => $user->id,
            'type' => 'sale',
            'amount' => 350,
            'currency' => 'USD',
            'note' => 'Venta en USD',
        ]);

        $this->assertSame(
            ['CUP' => 45000, 'USD' => 2350],
            app(PosSales::class)->cashBalanceByCurrency($session->fresh()),
        );
    }

    public function test_cashier_can_scan_a_product_barcode_into_the_cart(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        $product->update(['barcode' => '7501234567890']);
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->set('search', '7501234567890')
            ->call('scanBarcode')
            ->assertSet('cart.'.$product->id.':0.quantity', 1)
            ->assertSet('search', '');
    }
    public function test_cashier_can_register_a_sale_through_the_professional_interface_using_existing_services(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        $inventory = app(InventoryService::class)->setOnHand($product, 6, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->call('addProduct', $product->id)
            ->assertSet('cart.'.$product->id.':0.quantity', 1)
            ->set('paymentMethodId', $method->id)
            ->call('completeSale')
            ->assertSet('cart', [])
            ->assertSet('lastOrderNumber', fn ($number) => str_starts_with($number, 'POS-'));

        $this->assertSame(5, $inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('orders', [
            'channel' => 'pos',
            'pos_cash_session_id' => $session->id,
            'total_amount' => 1250,
            'payment_status' => 'paid',
            'user_id' => null,
            'customer_name' => 'Consumidor final',
            'customer_email' => '',
            'customer_phone' => 'N/A',
            'customer_note' => null,
        ]);
    }

    public function test_cashier_interface_exposes_configured_qz_tray_hardware_controls(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        $terminal->update([
            'printer_name' => 'EPSON TM-T20III',
            'cash_drawer_enabled' => true,
            'cash_drawer_pin' => 0,
        ]);
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->assertSee('QZ Tray')
            ->assertSee('EPSON TM-T20III')
            ->assertSee('Conectar y probar impresora')
            ->assertSee('Abrir gaveta (prueba autorizada)');
    }


    public function test_successful_cash_sale_dispatches_drawer_open_event_when_terminal_has_drawer_enabled(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        $terminal->update([
            'printer_name' => 'EPSON TM-T20III',
            'cash_drawer_enabled' => true,
            'cash_drawer_pin' => 0,
        ]);
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->call('addProduct', $product->id)
            ->set('paymentMethodId', $method->id)
            ->call('completeSale')
            ->assertDispatched('pos-cash-drawer-open');
    }

    public function test_usd_product_cards_and_cart_show_cup_equivalent_using_eltoque_rate_plus_ten(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'USD', 5000);
        $product = $this->product();
        $product->update(['currency' => 'USD', 'price_amount' => 1250]);
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        $this->mock(\App\Services\ElToque\RatesService::class, function ($mock): void {
            $mock->shouldReceive('latest')->andReturn([
                'available' => true,
                'configured' => true,
                'rates' => ['USD' => 400.00],
                'updated_at' => '2026-12-11 12:00',
            ]);
        });

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->assertSee('12.50 USD')
            ->assertSee('5,125.00 CUP')
            ->call('addProduct', $product->id)
            ->assertSee('5,125.00 CUP')
            ->assertHasNoErrors();
    }

    public function test_cashier_can_preview_change_for_a_cash_sale(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->call('addProduct', $product->id)
            ->set('cashReceivedAmount', '20.00')
            ->assertSee('Cambio a devolver')
            ->assertSee('7.50');
    }

    public function test_cashier_sees_insufficient_cash_instead_of_zero_change(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->call('addProduct', $product->id)
            ->set('cashReceivedAmount', '10.00')
            ->assertSee('Efectivo insuficiente')
            ->assertSee('2.50')
            ->assertDontSee('Cambio a devolver');
    }

    public function test_cashier_can_preview_change_on_cash_portion_of_mixed_payment(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'USD', 5000);
        $product = $this->product();
        $product->update(['currency' => 'USD']);
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        $cashMethod = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->call('addProduct', $product->id)
            ->set('paymentMethodId', $cashMethod->id)
            ->assertSet('paymentMethodId', $cashMethod->id)
            ->set('mixedPayment', true)
            ->set('mixedCashAmount', '7.00')
            ->set('mixedZelleAmount', '5.50')
            ->set('cashReceivedAmount', '10.00')
            ->assertSee('Cambio a devolver')
            ->assertSee('3.00')
            ->assertHasNoErrors();
    }

    public function test_cashier_can_add_a_large_quantity_to_the_wholesale_cart_in_one_action(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 500, reason: 'Carga mayorista');

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->set('bulkQuantity', '250')
            ->call('addProduct', $product->id, null, 250)
            ->assertSet('cart.'.$product->id.':0.quantity', 250)
            ->assertHasNoErrors();
    }

    public function test_sale_can_be_paid_in_usd_from_a_cup_cash_session_using_eltoque_rate(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();

        $this->mock(\App\Services\ElToque\RatesService::class, function ($mock): void {
            $mock->shouldReceive('latest')->andReturn([
                'available' => true, 'configured' => true, 'rates' => ['USD' => 400.00],
                'updated_at' => '2026-12-11 12:00',
            ]);
        });

        $order = app(\App\Services\Pos\PosSaleService::class)->sell(
            $session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $method->id, [],
            ['cash_received_amount' => 10, 'cash_tender_currency' => 'USD'],
        );

        $this->assertSame(1250, $order->total_amount);
        $payment = $order->payments()->firstOrFail();
        $this->assertSame('CUP', $payment->currency);
        $this->assertSame('USD', $payment->metadata['cash_tender_currency']);
        $this->assertSame(3, $payment->metadata['cash_due_tender_amount']);
        $this->assertSame(7, $payment->metadata['change_amount']);
        $this->assertDatabaseHas('pos_cash_movements', [
            'pos_cash_session_id' => $session->id, 'currency' => 'USD', 'amount' => 3,
        ]);
    }

    public function test_cup_tender_conversion_uses_eltoque_usd_rate_plus_ten_like_pos_retail_pricing(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'USD', 5000);
        $product = $this->product();
        $product->update(['currency' => 'USD', 'price_amount' => 1800]);
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();

        $this->mock(\App\Services\ElToque\RatesService::class, function ($mock): void {
            $mock->shouldReceive('latest')->andReturn([
                'available' => true, 'configured' => true, 'rates' => ['USD' => 970.00],
                'updated_at' => '2026-12-14 12:00',
            ]);
        });

        $order = app(\App\Services\Pos\PosSaleService::class)->sell(
            $session, $user->id, [['product_id' => $product->id, 'quantity' => 1]], $method->id, [],
            ['cash_received_amount' => 1764000, 'cash_tender_currency' => 'CUP'],
        );

        $this->assertSame(1800, $order->total_amount);
        $payment = $order->payments()->firstOrFail();
        $this->assertSame('CUP', $payment->metadata['cash_tender_currency']);
        $this->assertSame(1764000, $payment->metadata['cash_due_tender_amount']);
        $this->assertDatabaseHas('pos_cash_movements', [
            'pos_cash_session_id' => $session->id, 'currency' => 'CUP', 'amount' => 1764000,
        ]);
    }

    public function test_sale_service_rejects_unknown_cash_tender_currency(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();

        try {
            app(\App\Services\Pos\PosSaleService::class)->sell(
                $session,
                $user->id,
                [['product_id' => $product->id, 'quantity' => 1]],
                $method->id,
                [],
                ['cash_received_amount' => 1250, 'cash_tender_currency' => 'EUR'],
            );
            $this->fail('An unsupported cash tender currency should be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('cash_tender_currency', $exception->errors());
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('inventories', ['product_id' => $product->id, 'quantity_on_hand' => 3]);
    }

    public function test_cashier_sees_shortfall_in_selected_tender_currency(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 3, reason: 'Carga inicial');

        $this->mock(\App\Services\ElToque\RatesService::class, function ($mock): void {
            $mock->shouldReceive('latest')->andReturn([
                'available' => true, 'configured' => true, 'rates' => ['USD' => 400.00],
                'updated_at' => '2026-12-11 12:00',
            ]);
        });

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->call('addProduct', $product->id)
            ->set('cashTenderCurrency', 'USD')
            ->set('cashReceivedAmount', '0.02')
            ->assertSee('Efectivo insuficiente')
            ->assertSee('0.01')
            ->assertDontSee('12.48');
    }

    public function test_exchange_widget_displays_usd_rate_only(): void
    {
        Cache::forget('eltoque.rates.latest');
        Cache::forget('eltoque.rates.stale');
        Cache::forget('eltoque.rates.last_request_at');
        Cache::forget('eltoque.rates.last_failure');
        config(['services.eltoque.token' => 'test-token', 'services.eltoque.base_url' => 'https://tasas.eltoque.com']);
        Http::fake(['tasas.eltoque.com/v1/trmi' => Http::response([
            'date' => '2026-12-12', 'hour' => 10, 'minutes' => 0,
            'tasas' => ['USD' => 450.25, 'CUP' => 1.00, 'EUR' => 490.00, 'MLC' => 400.00],
        ])]);

        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->assertSee('USD')
            ->assertSee('450.25')
            ->assertDontSee('EUR')
            ->assertDontSee('MLC');
    }


    public function test_cashier_can_close_cash_session_from_the_pos_and_dispatches_dialog_close_event(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);

        $counts = [];
        foreach (\App\Models\PosCashDenomination::activeGroupedInMinorUnits() as $currency => $groups) {
            foreach ($groups as $type => $denominations) {
                foreach ($denominations as $value => $_label) {
                    $counts[$currency][$type][(string) $value] = '0';
                }
            }
        }

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->set('cashDenominationCounts', $counts)
            ->call('closeCashSession')
            ->assertHasNoErrors()
            ->assertDispatched('pos-cash-session-closed');

        $this->assertSame(PosCashSession::STATUS_CLOSED, $session->fresh()->status);
        $this->assertNotNull($session->fresh()->closed_at);
    }


    public function test_cashier_cart_is_restored_after_a_full_page_reload(): void
    {
        $user = $this->cashier();
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 8, reason: 'Carga inicial');

        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->call('addProduct', $product->id, null, 3)
            ->assertSet('cart.'.$product->id.':0.quantity', 3);

        // A new Livewire component instance simulates loading the POS page again.
        Livewire::actingAs($user)
            ->test(PosSales::class)
            ->assertSet('cart.'.$product->id.':0.quantity', 3)
            ->assertSee($product->name)
            ->assertHasNoErrors();
    }


}
