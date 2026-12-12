<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Models\PosCashSession;
use App\Models\PosLocation;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseUserAccess;
use App\Services\Inventory\InventoryService;
use App\Services\Pos\PosCashSessionService;
use App\Services\Pos\PosSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosLoyaltyTest extends TestCase
{
    use RefreshDatabase;

    private function openSession(User $cashier, string $currency = 'CUP'): PosCashSession
    {
        $cashier->update(['admin_access_enabled' => true]);
        $warehouse = Warehouse::primary();
        $cashier->warehouseAccesses()->firstOrCreate(
            ['warehouse_id' => $warehouse->id],
            ['permissions' => WarehouseUserAccess::PERMISSIONS],
        );

        $location = PosLocation::query()->create(['code' => 'LOY-'.strtoupper(uniqid()), 'name' => 'Tienda', 'is_active' => true]);
        $terminal = PosTerminal::query()->create([
            'pos_location_id' => $location->id,
            'warehouse_id' => $warehouse->id,
            'code' => 'LOY-'.strtoupper(uniqid()),
            'name' => 'Caja',
            'is_active' => true,
        ]);

        return app(PosCashSessionService::class)->open($terminal, $cashier->id, $currency, 5000);
    }

    private function product(string $currency = 'CUP'): Product
    {
        return Product::query()->create([
            'name' => 'Producto',
            'slug' => 'producto-loyalty-'.uniqid(),
            'sku' => 'LOY-'.strtoupper(uniqid()),
            'price_amount' => $currency === 'CUP' ? 125000 : 1250,
            'currency' => $currency,
            'status' => Product::STATUS_ACTIVE,
            'is_visible' => true,
        ]);
    }

    public function test_pos_sales_are_anonymous_and_do_not_award_customer_loyalty_points(): void
    {
        $cashier = User::factory()->create();
        $customer = User::factory()->create(['name' => 'Cliente privado', 'is_admin' => false, 'admin_access_enabled' => false]);
        $session = $this->openSession($cashier);
        $product = $this->product();
        app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $cash = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();

        $order = app(PosSaleService::class)->sell(
            $session,
            $cashier->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $cash->id,
            ['user_id' => $customer->id, 'name' => 'Nombre privado', 'email' => 'privado@example.com', 'phone' => '555-0100'],
        );

        $this->assertNull($order->user_id);
        $this->assertSame('Consumidor final', $order->customer_name);
        $this->assertSame('', $order->customer_email);
        $this->assertSame('N/A', $order->customer_phone);
        $this->assertDatabaseCount('pos_loyalty_entries', 0);
        $this->assertDatabaseCount('pos_loyalty_wallets', 0);
    }
}
