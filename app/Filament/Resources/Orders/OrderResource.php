<?php

namespace App\Filament\Resources\Orders;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use App\Models\User;
use App\Models\PosRefund;
use App\Models\PosCashSession;
use App\Services\Orders\OrderInventoryService;
use App\Services\Shipping\ShipmentService;
use App\Services\Pos\PosRefundService;
use App\Services\Pos\PosExchangeService;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\DatePicker;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;
    public static function getNavigationGroup(): string|\UnitEnum|null { return __('Ventas'); }
    public static function getNavigationLabel(): string { return __('Pedidos'); }
    public static function getModelLabel(): string { return __('pedido'); }
    public static function getPluralModelLabel(): string { return __('pedidos'); }
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-shopping-bag';
    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->accessibleTo(auth()->user());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('number')->label(__('Pedido'))->searchable()->sortable(),
            TextColumn::make('channel')->label(__('Canal'))->badge(),
            TextColumn::make('posTerminal.code')->label(__('Terminal'))->placeholder('—'),
            TextColumn::make('posWarehouse.name')->label(__('Almacén POS'))->placeholder('—'),
            TextColumn::make('customer_name')->label(__('Cliente'))->searchable(),
            TextColumn::make('customer_email')->label(__('Correo'))->searchable(),
            TextColumn::make('customer_phone')->label(__('Teléfono'))->searchable(),
            TextColumn::make('subtotal_amount')->label(__('Subtotal'))->formatStateUsing(fn ($state, Order $record) => number_format($state / 100, 2).' '.$record->currency),
            TextColumn::make('discount_amount')->label(__('Descuentos'))->formatStateUsing(fn ($state, Order $record) => number_format($state / 100, 2).' '.$record->currency),
            TextColumn::make('total_amount')->label(__('Total del pedido'))->formatStateUsing(fn ($state, Order $record) => number_format($state / 100, 2).' '.$record->currency),
            TextColumn::make('status')->label(__('Estado'))->badge(),
            TextColumn::make('payment_status')->label(__('Pago'))->badge(),
            TextColumn::make('placed_at')->label(__('Fecha'))->dateTime()->sortable(),
            TextColumn::make('delivery_due_at')->label(__('Entrega límite'))->dateTime()->sortable(),
        ])->filters([
            SelectFilter::make('status')->options([
                Order::STATUS_PENDING => __('Pendiente'),
                Order::STATUS_CONFIRMED => __('Confirmado'),
                Order::STATUS_PROCESSING => __('En preparación'),
                Order::STATUS_SHIPPED => __('Enviado'),
                Order::STATUS_DELIVERED => __('Entregado'),
                Order::STATUS_CANCELLED => __('Cancelado'),
            ]),
            SelectFilter::make('payment_status')->label(__('Estado del pago'))->options([
                'paid' => __('Pagado'),
                'awaiting_review' => __('Pendiente de revisión'),
                'partially_refunded' => __('Parcialmente reembolsado'),
                'refunded' => __('Reembolsado'),
            ]),
            SelectFilter::make('pos_terminal_id')->label(__('Terminal'))->relationship('posTerminal', 'code'),
            SelectFilter::make('pos_warehouse_id')->label(__('Almacén POS'))->relationship('posWarehouse', 'name'),
            Filter::make('placed_at')->label(__('Rango de fechas'))->form([
                DatePicker::make('from')->label(__('Desde')),
                DatePicker::make('until')->label(__('Hasta')),
            ])->query(fn (Builder $query, array $data): Builder => $query
                ->when($data['from'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('placed_at', '>=', $date))
                ->when($data['until'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('placed_at', '<=', $date))),
        ])->defaultSort('placed_at', 'desc')->recordActions([
            Action::make('voidPosSale')->label(__('Anular venta completa'))->icon('heroicon-o-no-symbol')->color('danger')
                ->visible(fn (Order $record): bool => $record->channel === 'pos'
                    && in_array($record->payment_status, ['paid', 'partially_refunded'], true)
                    && auth()->user()?->hasAdminPermission('pos_refunds.process'))
                ->modalHeading(__('Anular venta POS'))
                ->modalSubmitActionLabel(__('Confirmar anulación'))
                ->modalDescription(__('Se devolverán todos los artículos que aún no hayan sido devueltos. La venta original se conservará en el historial y se registrarán los ajustes de caja e inventario.'))
                ->schema([
                    Select::make('approved_by')->label(__('Autorizado por'))
                        ->options(fn (): array => User::query()->get()
                            ->filter(fn (User $user): bool => $user->id !== auth()->id() && $user->hasAdminPermission('pos_refunds.approve'))
                            ->pluck('name', 'id')->all())
                        ->searchable()->required(),
                    Textarea::make('reason')->label(__('Motivo de la anulación'))->required()->maxLength(1000),
                ])
                ->action(function (Order $record, array $data): void {
                    try {
                        $session = PosCashSession::query()
                            ->where('pos_terminal_id', $record->pos_terminal_id)
                            ->where('currency', $record->currency)
                            ->where('status', PosCashSession::STATUS_OPEN)
                            ->whereNull('closed_at')
                            ->latest('opened_at')
                            ->first();

                        if (! $session) {
                            throw ValidationException::withMessages([
                                'reason' => __('No hay una caja abierta para el mismo terminal y moneda de esta venta. Abre la caja correspondiente antes de anularla.'),
                            ]);
                        }

                        app(PosRefundService::class)->voidSale(
                            $record, $session, auth()->id(), $data['reason'], (int) $data['approved_by'],
                        );

                        Notification::make()
                            ->title(__('Venta anulada correctamente'))
                            ->success()
                            ->send();
                    } catch (ValidationException $exception) {
                        report($exception);
                        $messages = collect($exception->errors())->flatten()->filter()->unique()->implode(' ');
                        Notification::make()
                            ->title(__('No se pudo anular la venta'))
                            ->body($messages ?: __('Revisa los datos e inténtalo nuevamente.'))
                            ->danger()
                            ->persistent()
                            ->send();
                    } catch (\\Illuminate\\Auth\\Access\\AuthorizationException $exception) {
                        report($exception);
                        Notification::make()
                            ->title(__('Anulación no autorizada'))
                            ->body($exception->getMessage())
                            ->danger()
                            ->persistent()
                            ->send();
                    } catch (\\Throwable $exception) {
                        report($exception);
                        Notification::make()
                            ->title(__('Error al anular la venta'))
                            ->body(__('Ocurrió un error inesperado. El detalle quedó registrado en el log de Laravel.'))
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),
            Action::make('refund')->label(__('Devolver productos'))->icon('heroicon-o-arrow-uturn-left')->color('warning')->requiresConfirmation()
                ->authorize('update')
                ->visible(fn (Order $record): bool => $record->channel === 'pos'
                    && in_array($record->payment_status, ['paid', 'partially_refunded'], true)
                    && PosCashSession::query()->where('pos_terminal_id', $record->pos_terminal_id)
                        ->where('currency', $record->currency)->where('status', PosCashSession::STATUS_OPEN)->whereNull('closed_at')->exists())
                ->form(fn (Order $record): array => [
                    Repeater::make('items')->label(__('Artículos a devolver'))->schema([
                        Select::make('order_item_id')->label(__('Artículo'))
                            ->options($record->items()->get()->mapWithKeys(fn ($item) => [
                                $item->id => $item->product_name.($item->variant_name ? ' — '.$item->variant_name : ''),
                            ]))
                            ->searchable()->required(),
                        TextInput::make('quantity')->label(__('Cantidad'))->numeric()->integer()->minValue(1)->required(),
                        Select::make('disposition')->label(__('Estado al recibir'))->options([
                            'resellable' => __('Apto para volver a la venta'),
                            'quarantine' => __('Cuarentena / no vendible'),
                            'discarded' => __('Desechar / baja'),
                        ])->default('resellable')->required(),
                        Textarea::make('condition_note')->label(__('Observaciones del estado'))->rows(2)->maxLength(1000),
                    ])->columns(2)->minItems(1)->required(),
                    Select::make('approved_by')->label(__('Autorizado por'))
                        ->options(User::query()->get()->filter(fn (User $user): bool => $user->id !== auth()->id() && $user->hasAdminPermission('pos_refunds.approve'))->pluck('name', 'id')->all())
                        ->searchable()->required(),
                    Textarea::make('reason')->label(__('Motivo de la devolución'))->required()->maxLength(1000),
                ])
                ->action(function (Order $record, array $data): void {
                    $session = PosCashSession::query()
                        ->where('pos_terminal_id', $record->pos_terminal_id)
                        ->where('currency', $record->currency)
                        ->where('status', PosCashSession::STATUS_OPEN)
                        ->whereNull('closed_at')
                        ->latest('opened_at')
                        ->firstOrFail();

                    app(PosRefundService::class)->refund(
                        $record, $session, auth()->id(), $data['items'], $data['reason'], (int) $data['approved_by'],
                    );
                }),
            Action::make('registerExchange')->label(__('Vincular como cambio'))->icon('heroicon-o-arrows-right-left')->color('info')
                ->authorize('update')
                ->visible(fn (Order $record): bool => $record->channel === 'pos' && $record->payment_status === 'paid' && ! $record->posExchangeAsReplacement()->exists())
                ->form([
                    Select::make('original_order_id')->label(__('Venta original'))->options(fn (Order $record) => Order::query()
                        ->where('channel', 'pos')->whereIn('payment_status', ['partially_refunded', 'refunded'])
                        ->where('id', '!=', $record->id)->where('pos_warehouse_id', $record->pos_warehouse_id)
                        ->where('currency', $record->currency)->latest('placed_at')->limit(100)->pluck('number', 'id'))
                        ->searchable()->required()->live(),
                    Select::make('pos_refund_id')->label(__('Devolución vinculada'))
                        ->options(fn (Get $get): array => PosRefund::query()->where('order_id', $get('original_order_id'))
                            ->where('status', 'completed')->orderByDesc('refunded_at')->get()
                            ->mapWithKeys(fn (PosRefund $refund) => [$refund->id => 'Devolución #'.$refund->id.' — '.number_format($refund->amount / 100, 2).' '.$refund->currency])->all())
                        ->disabled(fn (Get $get): bool => blank($get('original_order_id')))->required()->searchable(),
                    Textarea::make('reason')->label(__('Motivo / detalle del cambio'))->required()->maxLength(1000),
                ])
                ->action(function (Order $record, array $data): void {
                    app(PosExchangeService::class)->link(
                        Order::query()->findOrFail((int) $data['original_order_id']),
                        $record,
                        PosRefund::query()->findOrFail((int) $data['pos_refund_id']),
                        auth()->id(),
                        $data['reason'],
                    );
                }),
                        Action::make('printReceipt')->label(__('Recibo POS'))->icon('heroicon-o-printer')
                ->authorize('view')
                ->visible(fn (Order $record): bool => $record->channel === 'pos')
                ->modalHeading(fn (Order $record): string => __('Recibo').' '.$record->number)
                ->modalContent(fn (Order $record) => view('filament.pos.receipt', [
                    'order' => $record->load(['items', 'payments.method', 'posTerminal.location', 'cashier']),
                ]))
                ->modalSubmitAction(false)->modalCancelActionLabel(__('Cerrar')),
            Action::make('details')->label(__('Ver pedido'))->icon('heroicon-o-eye')
                ->authorize('view')
                ->modalHeading(fn (Order $record): string => __('Pedido').' '.$record->number)
                ->modalContent(fn (Order $record) => view('filament.orders.details', ['order' => $record->load(['items', 'payments.method', 'payments.events.actor', 'shipment.events', 'shipment.attempts', 'posRefunds.items.orderItem', 'posRefunds.processor', 'posExchangeAsReplacement.originalOrder', 'posExchangeAsReplacement.refund', 'posExchangesAsOriginal.replacementOrder'])]))
                ->modalSubmitAction(false)->modalCancelActionLabel(__('Cerrar')),
            Action::make('confirm')->label(__('Confirmar pedido'))->color('success')->requiresConfirmation()
                ->authorize('update')
                ->visible(fn (Order $record): bool => $record->status === Order::STATUS_PENDING && in_array($record->payment_status, ['pending_collection', 'paid'], true))
                ->action(fn (Order $record) => $record->update(['status' => Order::STATUS_CONFIRMED, 'confirmed_at' => now()])),
            Action::make('processing')->label(__('Preparar'))->visible(fn (Order $record): bool => $record->channel !== 'pos' && $record->status === Order::STATUS_CONFIRMED)
                ->authorize('update')
                ->action(fn (Order $record) => $record->update(['status' => Order::STATUS_PROCESSING])),
            Action::make('assignCourier')->label(__('Asignar repartidor'))->icon('heroicon-o-user')
                ->authorize('update')
                ->visible(fn (Order $record): bool => $record->channel !== 'pos' && in_array($record->status, [Order::STATUS_PROCESSING, Order::STATUS_SHIPPED], true))
                ->form([
                    TextInput::make('courier_name')->label(__('Nombre del repartidor'))->required()->maxLength(160),
                    TextInput::make('courier_phone')->label(__('Teléfono de contacto'))->tel()->maxLength(40),
                ])
                ->fillForm(fn (Order $record): array => [
                    'courier_name' => $record->shipment?->courier_name,
                    'courier_phone' => $record->shipment?->courier_phone,
                ])
                ->action(fn (Order $record, array $data) => app(ShipmentService::class)->assignCourier(
                    $record, $data['courier_name'], $data['courier_phone'] ?? null, auth()->id(),
                )),
            Action::make('dispatch')->label(__('Despachar pedido'))->icon('heroicon-o-truck')->color('info')->requiresConfirmation()
                ->authorize('update')
                ->visible(fn (Order $record): bool => in_array($record->status, [Order::STATUS_PROCESSING, Order::STATUS_SHIPPED], true)
                    && filled($record->shipment?->courier_name)
                    && in_array($record->shipment?->status, ['assigned', 'delivery_failed'], true))
                ->action(fn (Order $record) => app(ShipmentService::class)->dispatch($record, auth()->id())),
            Action::make('deliveryAttempt')->label(__('Registrar intento de entrega'))->icon('heroicon-o-clipboard-document-check')
                ->authorize('update')
                ->visible(fn (Order $record): bool => $record->channel !== 'pos' && $record->status === Order::STATUS_SHIPPED && $record->shipment?->status === 'dispatched')
                ->form([
                    Select::make('result')->label(__('Resultado'))->options(['delivered' => __('Entregado'), 'failed' => __('No se pudo entregar')])->required(),
                    TextInput::make('recipient_name')->label(__('Persona que recibe'))->maxLength(160),
                    Textarea::make('note')->label(__('Observaciones / incidencia'))->rows(3)->maxLength(2000),
                ])
                ->action(fn (Order $record, array $data) => app(ShipmentService::class)->recordAttempt(
                    $record->shipment, $data['result'], $data['recipient_name'] ?? null, $data['note'] ?? null, auth()->id(),
                )),
            Action::make('cancel')->label(__('Cancelar pedido'))->color('danger')->requiresConfirmation()
                ->authorize('update')
                ->visible(fn (Order $record): bool => $record->channel !== 'pos' && in_array($record->status, [Order::STATUS_PENDING, Order::STATUS_CONFIRMED, Order::STATUS_PROCESSING], true) && $record->payment_status !== 'paid')
                ->action(function (Order $record): void {
                    DB::transaction(function () use ($record): void {
                        app(OrderInventoryService::class)->release($record);
                        $record->update(['status' => Order::STATUS_CANCELLED, 'cancelled_at' => now()]);
                    });
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListOrders::route('/')];
    }
}
