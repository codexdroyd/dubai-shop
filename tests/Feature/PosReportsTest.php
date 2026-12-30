<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\PaymentMethod;
use App\Models\PosCashMovement;
use App\Models\PosRefund;
use App\Models\PosLocation;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Models\Inventory;
use App\Models\WarehouseUserAccess;
use App\Services\Inventory\InventoryService;
use App\Services\Inventory\InventoryLocationService;
use App\Services\Pos\PosCashSessionService;
use App\Services\Pos\PosReportService;
use App\Services\Pos\PosSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PosReportsTest extends TestCase
{
    use RefreshDatabase;

    private function reportingCashier(): User
    {
        $user = User::factory()->create(['admin_access_enabled' => true]);
        $role = AdminRole::query()->create([
            'name' => 'POS reporting',
            'slug' => 'pos-reporting-'.uniqid(),
            'permissions' => ['panel.access', 'pos_reports.view'],
        ]);
        $user->roles()->attach($role);
        $user->warehouseAccesses()->create([
            'warehouse_id' => Warehouse::primary()->id,
            'permissions' => ['view', 'pos.operate', 'reports.view'],
        ]);

        return $user;
    }

    private function saleFor(User $user): array
    {
        $location = PosLocation::query()->create([
            'code' => 'REPORT-LOC-'.uniqid(),
            'name' => 'Tienda reportes',
            'is_active' => true,
        ]);
        $terminal = PosTerminal::query()->create([
            'pos_location_id' => $location->id,
            'warehouse_id' => Warehouse::primary()->id,
            'code' => 'REPORT-POS-'.uniqid(),
            'name' => 'Caja reportes',
            'is_active' => true,
        ]);
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);
        $product = Product::query()->create([
            'name' => 'Producto de informe',
            'slug' => 'producto-informe-'.uniqid(),
            'sku' => 'REPORT-'.strtoupper(uniqid()),
            'price_amount' => 1250,
            'currency' => 'CUP',
            'status' => Product::STATUS_ACTIVE,
            'is_visible' => true,
        ]);
        $inventory = app(InventoryService::class)->setOnHand($product, 5, reason: 'Carga inicial');
        $inventory->update(['acquisition_cost_amount' => 500]);
        $method = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();
        $order = app(PosSaleService::class)->sell(
            $session,
            $user->id,
            [['product_id' => $product->id, 'quantity' => 1]],
            $method->id,
        );

        return [$session, $order, $product];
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

    public function test_product_price_changes_preserve_past_sales_and_report_units_by_each_price(): void
    {
        $user = $this->reportingCashier();
        $this->actingAs($user);

        $location = PosLocation::query()->create([
            'code' => 'PRICE-LOC-'.uniqid(),
            'name' => 'Tienda historial de precios',
            'is_active' => true,
        ]);
        $terminal = PosTerminal::query()->create([
            'pos_location_id' => $location->id,
            'warehouse_id' => Warehouse::primary()->id,
            'code' => 'PRICE-POS-'.uniqid(),
            'name' => 'Caja historial de precios',
            'is_active' => true,
        ]);
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'USD', 0);
        $product = Product::query()->create([
            'name' => 'Cerveza Cristal',
            'slug' => 'cerveza-cristal-'.uniqid(),
            'sku' => 'CRISTAL-'.strtoupper(uniqid()),
            'price_amount' => 1800,
            'currency' => 'USD',
            'status' => Product::STATUS_ACTIVE,
            'is_visible' => true,
        ]);
        app(InventoryService::class)->setOnHand($product, 10, reason: 'Carga inicial');
        $method = PaymentMethod::query()->where('driver', 'cash_on_delivery')->where('is_enabled', true)->firstOrFail();

        $orders = [];
        foreach ([1800, 1900, 2000] as $index => $price) {
            if ($index > 0) {
                $product->update(['price_amount' => $price]);
            }

            $orders[] = app(PosSaleService::class)->sell(
                $session,
                $user->id,
                [['product_id' => $product->id, 'quantity' => 1]],
                $method->id,
            );
        }

        $this->assertSame([1800, 1900, 2000], array_map(
            fn ($order) => (int) $order->items()->firstOrFail()->unit_price_amount,
            $orders,
        ));
        $this->assertSame([1800, 1900, 2000], array_map(
            fn ($order) => (int) $order->items()->firstOrFail()->original_unit_price_amount,
            $orders,
        ));

        $report = app(PosReportService::class)->build($user, [
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'warehouse_id' => Warehouse::primary()->id,
            'terminal_id' => $terminal->id,
            'cashier_id' => $user->id,
            'currency' => 'USD',
        ]);

        $priceRows = $report['salesByPrice']->values();
        $this->assertCount(3, $priceRows);
        $this->assertSame([1800, 1900, 2000], $priceRows->pluck('catalog_price_amount')->map(fn ($value) => (int) $value)->all());
        $this->assertSame([1, 1, 1], $priceRows->pluck('quantity_sold')->map(fn ($value) => (int) $value)->all());
        $this->assertSame([1800, 1900, 2000], $priceRows->pluck('sales_amount')->map(fn ($value) => (int) $value)->all());

        $history = $product->priceHistories()->get();
        $this->assertCount(3, $history);
        $this->assertSame([1800, 1900, 2000], $history->pluck('new_price_amount')->map(fn ($value) => (int) $value)->sort()->values()->all());
        $this->assertSame($user->id, $history->last()->changed_by);
    }

    public function test_reports_calculate_sales_gross_margin_tender_and_cash_difference_by_currency(): void
    {
        $user = $this->reportingCashier();
        [$session, $order, $product] = $this->saleFor($user);
        app(PosCashSessionService::class)->close($session, $user->id, 6200, null, [], $this->cashDenominationCounts('CUP', 6200));

        $report = app(PosReportService::class)->build($user, [
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'warehouse_id' => Warehouse::primary()->id,
            'terminal_id' => null,
            'cashier_id' => null,
            'currency' => 'CUP',
        ]);

        $this->assertSame(1, (int) $report['sales']->first()->orders_count);
        $this->assertSame(1250, (int) $report['sales']->first()->total_amount);
        $this->assertSame(750, (int) $report['grossMargin']->first()->margin_amount);
        $this->assertSame(1250, (int) $report['payments']->first()->amount);
        $this->assertSame('CUP', $report['payments']->first()->currency);
        $this->assertSame(-50, (int) $report['cashDiscrepancies']->first()->difference_amount);
        $this->assertSame('Producto de informe', $report['salesByProduct']->first()->product_name);
        $this->assertSame(0, (int) $report['stockBalances']->first()->opening);
        $this->assertSame(5, (int) $report['stockBalances']->first()->entries);
        $this->assertSame(1, (int) $report['stockBalances']->first()->sold);
        $this->assertSame(0, (int) $report['stockBalances']->first()->pos_out);
        $this->assertSame(0, (int) $report['stockBalances']->first()->wastage);
        $this->assertSame(4, (int) $report['stockBalances']->first()->closing);
        $this->assertSame($order->id, $order->fresh()->id);
    }


    public function test_stock_balance_separates_pos_sales_and_wastage(): void
    {
        $user = $this->reportingCashier();
        [$session, $order, $product] = $this->saleFor($user);
        $inventory = Inventory::query()->where('product_id', $product->id)->firstOrFail();
        $warehouse = Warehouse::query()->findOrFail($inventory->warehouse_id);
        $unassigned = $warehouse->locations()->where('type', WarehouseLocation::TYPE_UNASSIGNED)->firstOrFail();
        $bin = WarehouseLocation::query()->create([
            'warehouse_id' => $warehouse->id,
            'code' => 'REPORT-WASTE-'.uniqid(),
            'name' => 'Ubicación para merma',
            'type' => WarehouseLocation::TYPE_BIN,
            'is_active' => true,
        ]);
        app(InventoryLocationService::class)->transfer($inventory, $unassigned, $bin, 2, null, 'Ubicación para prueba');
        app(InventoryLocationService::class)->adjust($inventory, $bin, 1, null, 'Salida de inventario no asociada a una venta');
        app(InventoryLocationService::class)->registerWastage($inventory, $bin, 1, null, 'expired', 'Vencido');

        $report = app(PosReportService::class)->build($user, [
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'warehouse_id' => Warehouse::primary()->id,
            'terminal_id' => null,
            'cashier_id' => null,
            'currency' => 'CUP',
        ]);

        $balance = $report['stockBalances']->first();
        $this->assertSame(1, (int) $balance->sold);
        $this->assertSame(0, (int) $balance->pos_out);
        $this->assertSame(1, (int) $balance->wastage);
        $this->assertSame(2, (int) $balance->closing);
        $this->assertSame($order->id, $order->fresh()->id);
    }

    public function test_report_net_collections_use_actual_tender_currency_and_subtract_cash_refunds(): void
    {
        $user = $this->reportingCashier();
        [$session, $order] = $this->saleFor($user);
        $payment = $order->payments()->firstOrFail();
        $saleMovement = PosCashMovement::query()->where('payment_id', $payment->id)->where('type', PosCashMovement::TYPE_SALE)->firstOrFail();

        // A CUP-priced order was physically paid in USD; a later cash refund is paid in CUP.
        $saleMovement->update(['currency' => 'USD', 'amount' => 1250]);
        $refund = PosRefund::query()->create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'pos_cash_session_id' => $session->id,
            'processed_by' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'amount' => 250,
            'currency' => 'CUP',
            'status' => 'completed',
            'reason' => 'Prueba de informe',
            'refunded_at' => now(),
        ]);
        $session->movements()->create([
            'payment_id' => $payment->id,
            'user_id' => $user->id,
            'type' => PosCashMovement::TYPE_REFUND,
            'amount' => 250,
            'currency' => 'CUP',
            'reference' => (string) $refund->id,
            'note' => 'Reembolso de prueba',
        ]);

        $report = app(PosReportService::class)->build($user, [
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'warehouse_id' => Warehouse::primary()->id,
            'terminal_id' => null,
            'cashier_id' => null,
            'currency' => 'CUP',
        ]);

        $collections = $report['payments']->keyBy('currency');
        $this->assertCount(2, $collections);
        $this->assertSame(1250, (int) $collections->get('USD')->amount);
        $this->assertSame(-250, (int) $collections->get('CUP')->amount);
        $this->assertSame(250, (int) $report['refunds']->first()->amount);
    }

    public function test_report_page_exports_filtered_sales_as_csv(): void
    {
        $user = $this->reportingCashier();
        $this->saleFor($user);

        Livewire::actingAs($user)
            ->test(\App\Filament\Pages\PosReports::class)
            ->call('exportCsv', now()->toDateString(), now()->toDateString(), Warehouse::primary()->id, null, null, 'CUP')
            ->assertFileDownloaded();
    }
}
