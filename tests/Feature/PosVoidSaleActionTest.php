<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\AdminRole;
use App\Models\PaymentMethod;
use App\Models\PosLocation;
use App\Models\PosTerminal;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseUserAccess;
use App\Models\Product;
use App\Services\Inventory\InventoryService;
use App\Services\Pos\PosCashSessionService;
use App\Services\Pos\PosSaleService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PosVoidSaleActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_table_void_action_submits_modal_data_and_executes_the_full_reversal(): void
    {
        $cashier = User::factory()->create(['admin_access_enabled' => true]);
        $cashierRole = AdminRole::query()->create([
            'name' => 'Operador y anulador POS',
            'slug' => 'pos-void-operator-'.uniqid(),
            'permissions' => ['panel.access', 'orders.view', 'pos_refunds.process'],
        ]);
        $cashier->roles()->attach($cashierRole);
        $cashier->warehouseAccesses()->firstOrCreate(
            ['warehouse_id' => Warehouse::primary()->id],
            ['permissions' => WarehouseUserAccess::PERMISSIONS],
        );

        $approver = User::factory()->create(['admin_access_enabled' => true]);
        $approverRole = AdminRole::query()->create([
            'name' => 'Autorizador POS',
            'slug' => 'pos-void-approver-'.uniqid(),
            'permissions' => ['pos_refunds.approve'],
        ]);
        $approver->roles()->attach($approverRole);

        $location = PosLocation::query()->create([
            'code' => 'VOID-ACTION-LOC',
            'name' => 'Tienda prueba anulación',
            'is_active' => true,
        ]);
        $terminal = PosTerminal::query()->create([
            'pos_location_id' => $location->id,
            'warehouse_id' => Warehouse::primary()->id,
            'code' => 'VOID-ACTION-POS',
            'name' => 'Caja prueba anulación',
            'is_active' => true,
        ]);
        $session = app(PosCashSessionService::class)->open($terminal, $cashier->id, 'CUP', 10000);

        $product = Product::query()->create([
            'name' => 'Producto para anulación desde interfaz',
            'slug' => 'producto-void-action-'.uniqid(),
            'sku' => 'VOID-ACTION-'.strtoupper(uniqid()),
            'price_amount' => 1250,
            'currency' => 'USD',
            'status' => Product::STATUS_ACTIVE,
            'is_visible' => true,
        ]);
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial de prueba');
        $cashMethod = PaymentMethod::query()
            ->where('driver', 'cash_on_delivery')
            ->where('is_enabled', true)
            ->firstOrFail();

        $order = app(PosSaleService::class)->sell(
            $session,
            $cashier->id,
            [['product_id' => $product->id, 'quantity' => 2]],
            $cashMethod->id,
        );

        $this->actingAs($cashier);

        Livewire::test(ListOrders::class)
            ->callAction(
                TestAction::make('voidPosSale')->table($order),
                data: [
                    'approved_by' => $approver->id,
                    'reason' => 'Prueba automatizada del envío del modal',
                ],
            )
            ->assertHasNoFormErrors();

        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertSame(5, $inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('pos_refunds', [
            'order_id' => $order->id,
            'pos_cash_session_id' => $session->id,
            'processed_by' => $cashier->id,
            'approved_by' => $approver->id,
            'status' => 'completed',
            'currency' => 'USD',
            'reason' => 'Prueba automatizada del envío del modal',
        ]);
        $this->assertDatabaseHas('pos_cash_movements', [
            'pos_cash_session_id' => $session->id,
            'type' => 'refund',
            'amount' => 2500,
            'currency' => 'USD',
        ]);
    }
}
