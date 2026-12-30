<?php

namespace App\Services\Pos;

use App\Models\Order;
use App\Models\InventoryMovement;
use App\Models\Inventory;
use App\Models\PosCashMovement;
use App\Models\WarehouseTransfer;
use App\Models\Payment;
use App\Models\PosCashSession;
use App\Models\PosRefund;
use App\Models\PosTerminal;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PosReportService
{
    public function build(User $user, array $filters): array
    {
        $warehouseIds = $user->warehouseIdsWithPermission('reports.view');
        if ($warehouseIds === []) {
            abort(403);
        }

        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        $terminalId = $filters['terminal_id'] ?? null;
        $cashierId = $filters['cashier_id'] ?? null;
        $currency = $filters['currency'] ?? null;
        $warehouseId = $filters['warehouse_id'] ?? null;

        $orders = fn (Carbon $start, Carbon $end): Builder => Order::query()
            ->where('channel', 'pos')
            ->whereIn('pos_warehouse_id', $warehouseIds)
            ->whereBetween('placed_at', [$start, $end])
            ->whereIn('payment_status', ['paid', 'partially_refunded', 'refunded'])
            ->when($warehouseId, fn (Builder $query) => $query->where('pos_warehouse_id', $warehouseId))
            ->when($terminalId, fn (Builder $query) => $query->where('pos_terminal_id', $terminalId))
            ->when($cashierId, fn (Builder $query) => $query->where('cashier_id', $cashierId))
            ->when($currency, fn (Builder $query) => $query->where('currency', $currency));

        $sales = $orders($from, $to)
            ->selectRaw('currency, COUNT(*) as orders_count, SUM(subtotal_amount) as subtotal_amount, SUM(discount_amount) as discounts_amount, SUM(total_amount) as total_amount')
            ->groupBy('currency')->orderBy('currency')->get();

        $salesByWarehouse = $orders($from, $to)
            ->selectRaw('pos_warehouse_id, currency, COUNT(*) as orders_count, SUM(total_amount) as total_amount, SUM(discount_amount) as discounts_amount')
            ->groupBy('pos_warehouse_id', 'currency')->with('posWarehouse:id,name')->orderBy('pos_warehouse_id')->get();

        $salesByTerminal = $orders($from, $to)
            ->selectRaw('pos_terminal_id, pos_warehouse_id, currency, COUNT(*) as orders_count, SUM(total_amount) as total_amount')
            ->groupBy('pos_terminal_id', 'pos_warehouse_id', 'currency')
            ->with(['posTerminal:id,name,code', 'posWarehouse:id,name'])
            ->orderBy('pos_warehouse_id')->orderBy('pos_terminal_id')->get();

        $salesByCashier = $orders($from, $to)
            ->selectRaw('cashier_id, currency, COUNT(*) as orders_count, SUM(total_amount) as total_amount')
            ->groupBy('cashier_id', 'currency')->with('cashier:id,name')->orderBy('cashier_id')->get();

        $itemBase = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->where('orders.channel', 'pos')
            ->whereIn('orders.pos_warehouse_id', $warehouseIds)
            ->whereBetween('orders.placed_at', [$from, $to])
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded', 'refunded'])
            ->when($warehouseId, fn ($query) => $query->where('orders.pos_warehouse_id', $warehouseId))
            ->when($terminalId, fn ($query) => $query->where('orders.pos_terminal_id', $terminalId))
            ->when($cashierId, fn ($query) => $query->where('orders.cashier_id', $cashierId))
            ->when($currency, fn ($query) => $query->where('orders.currency', $currency));

        $salesByProduct = (clone $itemBase)
            ->selectRaw('order_items.product_name, order_items.variant_name, order_items.sku, order_items.currency, SUM(order_items.quantity) as quantity_sold, SUM(order_items.line_total_amount) as sales_amount')
            ->groupBy('order_items.product_name', 'order_items.variant_name', 'order_items.sku', 'order_items.currency')
            ->orderBy('order_items.currency')->orderByDesc('sales_amount')->get();

        // Each order item stores an immutable price snapshot. Group by both
        // the catalog price at checkout and the effective unit price after
        // line discounts so later product edits cannot rewrite past sales.
        $salesByPrice = (clone $itemBase)
            ->selectRaw('order_items.product_name, order_items.variant_name, order_items.sku, order_items.original_unit_price_amount as catalog_price_amount, order_items.unit_price_amount as sold_unit_price_amount, order_items.currency, SUM(order_items.quantity) as quantity_sold, SUM(order_items.line_total_amount) as sales_amount, SUM(order_items.discount_amount) as line_discounts_amount')
            ->groupBy('order_items.product_name', 'order_items.variant_name', 'order_items.sku', 'order_items.original_unit_price_amount', 'order_items.unit_price_amount', 'order_items.currency')
            ->orderBy('order_items.product_name')->orderBy('order_items.currency')->orderBy('catalog_price_amount')->get();

        $salesByCategory = (clone $itemBase)
            ->selectRaw("COALESCE(categories.name, 'Sin categoría') as category_name, order_items.currency, SUM(order_items.quantity) as quantity_sold, SUM(order_items.line_total_amount) as sales_amount")
            ->groupBy('categories.name', 'order_items.currency')->orderBy('order_items.currency')->orderByDesc('sales_amount')->get();

        $salesByBrand = (clone $itemBase)
            ->selectRaw("COALESCE(brands.name, 'Sin marca') as brand_name, order_items.currency, SUM(order_items.quantity) as quantity_sold, SUM(order_items.line_total_amount) as sales_amount")
            ->groupBy('brands.name', 'order_items.currency')->orderBy('order_items.currency')->orderByDesc('sales_amount')->get();

        // Report payment events by the currency actually received or refunded.
        // Cash movements are the source of truth for cash; refund allocations are
        // the source of truth for non-cash tenders. Do not mix order currency with tender currency.
        $cashCollections = DB::table('pos_cash_movements')
            ->join('payments', 'payments.id', '=', 'pos_cash_movements.payment_id')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->whereIn('pos_cash_movements.type', [PosCashMovement::TYPE_SALE, PosCashMovement::TYPE_REFUND])
            ->whereBetween('pos_cash_movements.created_at', [$from, $to])
            ->where('orders.channel', 'pos')
            ->whereIn('orders.pos_warehouse_id', $warehouseIds)
            ->when($warehouseId, fn ($query) => $query->where('orders.pos_warehouse_id', $warehouseId))
            ->when($terminalId, fn ($query) => $query->where('orders.pos_terminal_id', $terminalId))
            ->when($cashierId, fn ($query) => $query->where('pos_cash_movements.user_id', $cashierId))
            ->selectRaw("COALESCE(payment_methods.name, payments.driver) as method_name, payments.driver, pos_cash_movements.currency, COUNT(*) as payments_count, SUM(CASE WHEN pos_cash_movements.type = 'sale' THEN pos_cash_movements.amount ELSE -pos_cash_movements.amount END) as amount")
            ->groupBy('payment_methods.name', 'payments.driver', 'pos_cash_movements.currency')
            ->get();

        // Non-cash receipts and their refunds are separate dated events, so a refund
        // in this period reduces this period's net collections (not the original sale period).
        $nonCashCollections = Payment::query()
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->where('orders.channel', 'pos')
            ->whereIn('orders.pos_warehouse_id', $warehouseIds)
            ->whereBetween('payments.created_at', [$from, $to])
            ->where('payments.driver', '!=', 'cash_on_delivery')
            ->whereIn('payments.status', [Payment::STATUS_PAID, Payment::STATUS_PARTIALLY_REFUNDED, Payment::STATUS_REFUNDED])
            ->when($warehouseId, fn (Builder $query) => $query->where('orders.pos_warehouse_id', $warehouseId))
            ->when($terminalId, fn (Builder $query) => $query->where('orders.pos_terminal_id', $terminalId))
            ->when($cashierId, fn (Builder $query) => $query->where('orders.cashier_id', $cashierId))
            ->selectRaw("COALESCE(payment_methods.name, payments.driver) as method_name, payments.driver, payments.currency, COUNT(payments.id) as payments_count, SUM(payments.amount) as amount")
            ->groupBy('payment_methods.name', 'payments.driver', 'payments.currency')
            ->get();

        $nonCashRefundCollections = DB::table('pos_refund_payments')
            ->join('pos_refunds', 'pos_refunds.id', '=', 'pos_refund_payments.pos_refund_id')
            ->join('payments', 'payments.id', '=', 'pos_refund_payments.payment_id')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->where('pos_refunds.status', 'completed')
            ->where('payments.driver', '!=', 'cash_on_delivery')
            ->whereBetween('pos_refunds.refunded_at', [$from, $to])
            ->where('orders.channel', 'pos')
            ->whereIn('orders.pos_warehouse_id', $warehouseIds)
            ->when($warehouseId, fn ($query) => $query->where('orders.pos_warehouse_id', $warehouseId))
            ->when($terminalId, fn ($query) => $query->where('orders.pos_terminal_id', $terminalId))
            ->when($cashierId, fn ($query) => $query->where('pos_refunds.processed_by', $cashierId))
            ->selectRaw("COALESCE(payment_methods.name, payments.driver) as method_name, payments.driver, pos_refund_payments.currency, COUNT(pos_refund_payments.id) as payments_count, -SUM(pos_refund_payments.amount) as amount")
            ->groupBy('payment_methods.name', 'payments.driver', 'pos_refund_payments.currency')
            ->get();

        $payments = $cashCollections->concat($nonCashCollections)->concat($nonCashRefundCollections)
            ->groupBy(fn ($row) => $row->method_name.'|'.$row->currency)
            ->map(fn ($rows) => (object) [
                'method_name' => $rows->first()->method_name,
                'driver' => $rows->first()->driver,
                'currency' => $rows->first()->currency,
                'payments_count' => $rows->sum('payments_count'),
                'amount' => $rows->sum('amount'),
            ])->sortBy(fn ($row) => $row->currency.'|'.$row->method_name)->values();

        $refunds = PosRefund::query()
            ->join('orders', 'orders.id', '=', 'pos_refunds.order_id')
            ->where('pos_refunds.status', 'completed')
            ->where('orders.channel', 'pos')
            ->whereIn('orders.pos_warehouse_id', $warehouseIds)
            ->whereBetween('pos_refunds.refunded_at', [$from, $to])
            ->when($warehouseId, fn (Builder $query) => $query->where('orders.pos_warehouse_id', $warehouseId))
            ->when($terminalId, fn (Builder $query) => $query->where('orders.pos_terminal_id', $terminalId))
            ->when($cashierId, fn (Builder $query) => $query->where('orders.cashier_id', $cashierId))
            ->when($currency, fn (Builder $query) => $query->where('pos_refunds.currency', $currency))
            ->selectRaw('pos_refunds.currency, COUNT(pos_refunds.id) as refunds_count, SUM(pos_refunds.amount) as amount')
            ->groupBy('pos_refunds.currency')->orderBy('pos_refunds.currency')->get();

        $refundsByWarehouse = DB::table('pos_refunds')
            ->join('orders', 'orders.id', '=', 'pos_refunds.order_id')
            ->join('warehouses', 'warehouses.id', '=', 'orders.pos_warehouse_id')
            ->where('pos_refunds.status', 'completed')
            ->where('orders.channel', 'pos')
            ->whereIn('orders.pos_warehouse_id', $warehouseIds)
            ->whereBetween('pos_refunds.refunded_at', [$from, $to])
            ->when($warehouseId, fn ($query) => $query->where('orders.pos_warehouse_id', $warehouseId))
            ->when($terminalId, fn ($query) => $query->where('orders.pos_terminal_id', $terminalId))
            ->when($cashierId, fn ($query) => $query->where('orders.cashier_id', $cashierId))
            ->when($currency, fn ($query) => $query->where('pos_refunds.currency', $currency))
            ->selectRaw('warehouses.name as warehouse_name, pos_refunds.currency, COUNT(pos_refunds.id) as refunds_count, SUM(pos_refunds.amount) as amount')
            ->groupBy('warehouses.name', 'pos_refunds.currency')->orderBy('warehouses.name')->get();

        $sessions = PosCashSession::query()
            ->whereHas('terminal', fn (Builder $query) => $query->whereIn('warehouse_id', $warehouseIds))
            ->where(fn (Builder $query) => $query->whereBetween('opened_at', [$from, $to])->orWhereBetween('closed_at', [$from, $to]))
            ->when($warehouseId, fn (Builder $query) => $query->whereHas('terminal', fn (Builder $terminal) => $terminal->where('warehouse_id', $warehouseId)))
            ->when($terminalId, fn (Builder $query) => $query->where('pos_terminal_id', $terminalId))
            ->when($cashierId, fn (Builder $query) => $query->where('opened_by', $cashierId))
            ->with(['terminal.warehouse:id,name', 'opener:id,name', 'closer:id,name', 'closeRequester:id,name', 'closeApprover:id,name'])
            ->orderByDesc('opened_at')->get();

        $cashDiscrepancies = collect(['CUP', 'USD'])->map(function (string $code) use ($sessions) {
            $rows = $sessions->filter(fn ($session) => $session->closed_at !== null
                && array_key_exists($code, $session->difference_by_currency ?? []));
            return (object) [
                'currency' => $code,
                'sessions_count' => $rows->count(),
                'difference_amount' => $rows->sum(fn ($session) => (int) ($session->difference_by_currency[$code] ?? 0)),
                'absolute_difference_amount' => $rows->sum(fn ($session) => abs((int) ($session->difference_by_currency[$code] ?? 0))),
            ];
        })->filter(fn ($row) => $row->sessions_count > 0)->values();

        $itemDiscounts = DB::table('order_items')
            ->selectRaw('order_id, SUM(discount_amount) as item_discounts')
            ->groupBy('order_id');

        $globalDiscounts = DB::table('orders')
            ->leftJoinSub($itemDiscounts, 'item_discounts', 'item_discounts.order_id', '=', 'orders.id')
            ->where('orders.channel', 'pos')
            ->whereIn('orders.pos_warehouse_id', $warehouseIds)
            ->whereBetween('orders.placed_at', [$from, $to])
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded', 'refunded'])
            ->when($warehouseId, fn ($query) => $query->where('orders.pos_warehouse_id', $warehouseId))
            ->when($terminalId, fn ($query) => $query->where('orders.pos_terminal_id', $terminalId))
            ->when($cashierId, fn ($query) => $query->where('orders.cashier_id', $cashierId))
            ->when($currency, fn ($query) => $query->where('orders.currency', $currency))
            ->selectRaw('orders.currency, SUM(CASE WHEN orders.discount_amount > COALESCE(item_discounts.item_discounts, 0) THEN orders.discount_amount - COALESCE(item_discounts.item_discounts, 0) ELSE 0 END) as amount')
            ->groupBy('orders.currency')->get()->keyBy('currency');

        $marginRows = (clone $itemBase)
            ->selectRaw('order_items.currency, SUM(order_items.line_total_amount) as item_revenue, SUM(CASE WHEN order_items.unit_cost_amount IS NULL THEN 1 ELSE 0 END) as missing_cost_lines, SUM(COALESCE(order_items.unit_cost_amount, 0) * order_items.quantity) as cost_amount')
            ->groupBy('order_items.currency')->get()->keyBy('currency');

        $grossMargin = $marginRows->map(function ($row, $code) use ($globalDiscounts) {
            $globalDiscount = (int) ($globalDiscounts->get($code)?->amount ?? 0);
            $missingCosts = (int) $row->missing_cost_lines;

            return (object) [
                'currency' => $code,
                'item_revenue' => (int) $row->item_revenue,
                'cost_amount' => (int) $row->cost_amount,
                'order_discount_amount' => $globalDiscount,
                'missing_cost_lines' => $missingCosts,
                'margin_amount' => $missingCosts > 0 ? null : (int) $row->item_revenue - (int) $row->cost_amount - $globalDiscount,
            ];
        })->values();

        $inventoryMovements = InventoryMovement::query()
            ->whereHas('inventory', fn (Builder $query) => $query->whereIn('warehouse_id', $warehouseId ? [$warehouseId] : $warehouseIds))
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('inventory_id, type, SUM(quantity_delta) as quantity_delta, COUNT(*) as movements_count')
            ->groupBy('inventory_id', 'type')
            ->with('inventory.warehouse:id,name', 'inventory.product:id,name', 'inventory.variant:id,name')
            ->orderBy('type')->get();

        // Reconstruct the stock balance at the beginning of the selected period
        // from the current balance and the complete movement ledger since that date.
        $stockBalances = Inventory::query()
            ->whereIn('warehouse_id', $warehouseId ? [$warehouseId] : $warehouseIds)
            ->with(['warehouse:id,name', 'product:id,name,sku', 'variant:id,name,sku', 'movements' => fn ($query) => $query->where('created_at', '>=', $from)->whereNotIn('type', ['reservation', 'reservation_release'])])
            ->orderBy('product_id')->get()
            ->map(function (Inventory $inventory) use ($from, $to) {
                $stockMovements = $inventory->movements;

                $opening = (int) $inventory->quantity_on_hand - (int) $stockMovements->sum('quantity_delta');
                $periodMovements = $stockMovements->filter(fn ($movement) => $movement->created_at->betweenIncluded($from, $to));
                $entries = (int) $periodMovements->where('quantity_delta', '>', 0)->sum('quantity_delta');
                $saleMovements = $periodMovements->filter(fn ($movement) => $movement->type === 'sale' && $movement->quantity_delta < 0);
                // Sales are sales regardless of channel (POS or outside POS).
                $sold = (int) abs($saleMovements->sum('quantity_delta'));
                // Non-sale stock outflows are reported separately from sales and wastage.
                $posOut = (int) abs($periodMovements
                    ->filter(fn ($movement) => $movement->quantity_delta < 0
                        && ! in_array($movement->type, ['sale', 'merma', 'reservation', 'reservation_release'], true))
                    ->sum('quantity_delta'));
                $wastage = (int) abs($periodMovements->where('type', 'merma')->where('quantity_delta', '<', 0)->sum('quantity_delta'));
                $closing = $opening + (int) $periodMovements->sum('quantity_delta');

                return (object) [
                    'warehouse' => $inventory->warehouse?->name ?? '—',
                    'product' => $inventory->variant?->name ?? $inventory->product?->name ?? '—',
                    'sku' => $inventory->variant?->sku ?? $inventory->product?->sku ?? '—',
                    'opening' => $opening,
                    'entries' => $entries,
                    'sold' => $sold,
                    'pos_out' => $posOut,
                    'wastage' => $wastage,
                    'closing' => $closing,
                ];
            })->values();

        $transfers = WarehouseTransfer::query()
            ->whereIn('source_warehouse_id', $warehouseId ? [$warehouseId] : $warehouseIds)
            ->whereIn('destination_warehouse_id', $warehouseId ? [$warehouseId] : $warehouseIds)
            ->whereBetween('requested_at', [$from, $to])
            ->selectRaw('status, COUNT(*) as transfers_count')
            ->groupBy('status')->orderBy('status')->get();

        $periodDays = max(1, $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
        $previousTo = $from->copy()->subSecond()->endOfDay();
        $previousFrom = $previousTo->copy()->subDays($periodDays - 1)->startOfDay();
        $previousSales = $orders($previousFrom, $previousTo)
            ->selectRaw('currency, SUM(total_amount) as total_amount, COUNT(*) as orders_count')
            ->groupBy('currency')->get();

        return [
            'sales' => $sales,
            'salesByWarehouse' => $salesByWarehouse,
            'salesByTerminal' => $salesByTerminal,
            'salesByCashier' => $salesByCashier,
            'salesByProduct' => $salesByProduct,
            'salesByPrice' => $salesByPrice,
            'salesByCategory' => $salesByCategory,
            'salesByBrand' => $salesByBrand,
            'payments' => $payments,
            'refunds' => $refunds,
            'refundsByWarehouse' => $refundsByWarehouse,
            'sessions' => $sessions,
            'cashDiscrepancies' => $cashDiscrepancies,
            'grossMargin' => $grossMargin,
            'previousSales' => $previousSales,
            'inventoryMovements' => $inventoryMovements,
            'stockBalances' => $stockBalances,
            'transfers' => $transfers,
            'previousFrom' => $previousFrom,
            'previousTo' => $previousTo,
        ];
    }

    public function exportRows(User $user, array $filters): Builder
    {
        $warehouseIds = $user->warehouseIdsWithPermission('reports.view');
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();

        return Order::query()
            ->where('channel', 'pos')
            ->whereIn('pos_warehouse_id', $warehouseIds)
            ->whereBetween('placed_at', [$from, $to])
            ->whereIn('payment_status', ['paid', 'partially_refunded', 'refunded'])
            ->when($filters['warehouse_id'] ?? null, fn (Builder $query, $id) => $query->where('pos_warehouse_id', $id))
            ->when($filters['terminal_id'] ?? null, fn (Builder $query, $id) => $query->where('pos_terminal_id', $id))
            ->when($filters['cashier_id'] ?? null, fn (Builder $query, $id) => $query->where('cashier_id', $id))
            ->when($filters['currency'] ?? null, fn (Builder $query, $code) => $query->where('currency', $code))
            ->orderBy('id');
    }
}
