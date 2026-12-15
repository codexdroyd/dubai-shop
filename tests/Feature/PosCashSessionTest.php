<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\PosCashSession;
use App\Models\PosCashMovement;
use App\Models\PosLocation;
use App\Models\PosTerminal;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseUserAccess;
use App\Services\Pos\PosCashSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosCashSessionTest extends TestCase
{
    use RefreshDatabase;

    private function grantWarehouseAccess(User $user): void
    {
        $user->update(['admin_access_enabled' => true]);
        $user->warehouseAccesses()->create([
            'warehouse_id' => Warehouse::primary()->id,
            'permissions' => WarehouseUserAccess::PERMISSIONS,
        ]);
    }

    private function terminal(): PosTerminal
    {
        $location = PosLocation::query()->create([
            'code' => 'STORE-01',
            'name' => 'Tienda principal',
            'is_active' => true,
        ]);

        return PosTerminal::query()->create([
            'pos_location_id' => $location->id,
            'warehouse_id' => Warehouse::primary()->id,
            'code' => 'POS-01',
            'name' => 'Caja principal',
            'is_active' => true,
        ]);
    }

    public function test_cashier_can_open_record_movements_and_close_a_session_with_reconciliation(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $service = app(PosCashSessionService::class);
        $session = $service->open($this->terminal(), $user->id, 'CUP', 10000, 'Fondo inicial');

        $service->recordCashMovement($session, $user->id, 'cash_in', 2500, 'Cambio recibido');
        $service->recordCashMovement($session, $user->id, 'cash_out', 1000, 'Compra de materiales');

        $cupCounts = ['bills' => ['10000' => 1, '1000' => 1], 'coins' => ['300' => 1, '100' => 0, '20' => 0, '5' => 0, '2' => 0, '1' => 0]];
        $usdCounts = ['bills' => array_fill_keys(['10000', '5000', '2000', '1000', '500', '200', '100'], 0), 'coins' => array_fill_keys(['100', '50', '25', '10', '5', '1'], 0)];
        $closed = $service->close($session, $user->id, 11300, 'Cierre de turno', [], ['CUP' => $cupCounts, 'USD' => $usdCounts]);

        $this->assertSame(PosCashSession::STATUS_CLOSED, $closed->status);
        $this->assertSame(11500, $closed->expected_cash_amount);
        $this->assertSame(11300, $closed->counted_cash_amount);
        $this->assertSame(-200, $closed->difference_amount);
        $this->assertSame(11300, $closed->counted_cash_by_currency['CUP']);
        $this->assertSame($cupCounts, $closed->counted_cash_denominations['CUP']);
        $this->assertNotNull($closed->closed_at);
    }

    public function test_close_requires_a_complete_denominations_breakdown_for_both_currencies(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $session = app(PosCashSessionService::class)->open($this->terminal(), $user->id, 'CUP', 0);

        $this->expectException(ValidationException::class);
        app(PosCashSessionService::class)->close($session, $user->id, 0, null, [], []);
    }

    public function test_terminal_cannot_be_deactivated_while_its_cash_session_is_open(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $terminal = $this->terminal();
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 0);

        $this->expectException(ValidationException::class);
        $terminal->update(['is_active' => false]);
    }

    public function test_terminal_cannot_have_two_open_cash_sessions(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $terminal = $this->terminal();
        $service = app(PosCashSessionService::class);
        $service->open($terminal, $user->id, 'CUP', 0);

        $this->expectException(ValidationException::class);
        $service->open($terminal, $user->id, 'CUP', 0);
    }

    public function test_cash_withdrawal_cannot_exceed_the_available_register_balance(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $service = app(PosCashSessionService::class);
        $session = $service->open($this->terminal(), $user->id, 'CUP', 1000);

        $this->expectException(ValidationException::class);
        $service->recordCashMovement($session, $user->id, 'cash_out', 1001, 'Retiro no permitido');
    }

    public function test_closed_session_rejects_cash_movements_and_cannot_be_closed_twice(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $service = app(PosCashSessionService::class);
        $session = $service->open($this->terminal(), $user->id, 'USD', 0);
        $zeroCounts = ['CUP' => ['bills' => array_fill_keys(['100000', '50000', '20000', '10000', '5000', '2000', '1000', '500', '300', '100'], 0), 'coins' => array_fill_keys(['300', '100', '20', '5', '2', '1'], 0)], 'USD' => ['bills' => array_fill_keys(['10000', '5000', '2000', '1000', '500', '200', '100'], 0), 'coins' => array_fill_keys(['100', '50', '25', '10', '5', '1'], 0)]];
        $closed = $service->close($session, $user->id, 0, null, [], $zeroCounts);

        try {
            $service->recordCashMovement($closed, $user->id, 'cash_in', 100, 'Fondo adicional');
            $this->fail('Expected a validation exception for a closed session.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->expectException(ValidationException::class);
        $service->close($closed, $user->id, 0, null, [], $zeroCounts);
    }

    public function test_terminal_assignment_restricts_which_cashier_can_open_a_register(): void
    {
        $assigned = User::factory()->create();
        $unassigned = User::factory()->create();
        $this->grantWarehouseAccess($assigned);
        $this->grantWarehouseAccess($unassigned);
        $terminal = $this->terminal();
        $terminal->update(['assigned_cashier_ids' => [$assigned->id]]);

        $this->expectException(AuthorizationException::class);
        app(PosCashSessionService::class)->open($terminal, $unassigned->id, 'CUP', 0);
    }

    public function test_cash_limit_rejects_manual_cash_in_that_would_exceed_terminal_limit(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $terminal = $this->terminal();
        $terminal->update(['cash_limits' => ['CUP' => 6000]]);
        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 5000);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(PosCashSessionService::class)->recordCashMovement($session, $user->id, 'cash_in', 1001, 'Entrada que supera límite');
    }

    public function test_cash_limit_is_only_applied_to_its_configured_currency(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $terminal = $this->terminal();
        $terminal->update(['cash_limits' => ['CUP' => 6000]]);

        $session = app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 0, null, null, 10000);

        $this->assertSame('CUP', $session->currency);
        $this->assertSame(['CUP' => 0, 'USD' => 10000], $session->opening_cash_by_currency);
        $this->assertSame(6000, $terminal->fresh()->cashLimitFor('CUP'));
        $this->assertNull($terminal->fresh()->cashLimitFor('USD'));
    }

    public function test_opening_cash_cannot_exceed_the_limit_for_its_currency(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $terminal = $this->terminal();
        $terminal->update(['cash_limits' => ['CUP' => 6000]]);

        $this->expectException(ValidationException::class);
        app(PosCashSessionService::class)->open($terminal, $user->id, 'CUP', 6001);
    }

    public function test_supervised_close_requires_a_different_authorized_approver(): void
    {
        $cashier = User::factory()->create();
        $supervisor = User::factory()->create();
        $this->grantWarehouseAccess($cashier);
        $this->grantWarehouseAccess($supervisor);

        $role = AdminRole::query()->create([
            'name' => 'Supervisor de caja',
            'slug' => 'cash-close-supervisor-'.uniqid(),
            'permissions' => ['pos_cash_sessions.approve_close'],
        ]);
        $cashier->roles()->attach($role);
        $supervisor->roles()->attach($role);

        $terminal = $this->terminal();
        $terminal->update(['supervised_closing' => true]);
        $service = app(PosCashSessionService::class);
        $session = $service->open($terminal, $cashier->id, 'CUP', 500, 'Fondo', 'Turno mañana');

        $cup450 = ['bills' => array_fill_keys(['100000', '50000', '20000', '10000', '5000', '2000', '1000', '500', '300', '100'], 0), 'coins' => ['300' => 1, '100' => 1, '20' => 2, '5' => 2, '2' => 0, '1' => 0]];
        $usdZero = ['bills' => array_fill_keys(['10000', '5000', '2000', '1000', '500', '200', '100'], 0), 'coins' => array_fill_keys(['100', '50', '25', '10', '5', '1'], 0)];
        $requested = $service->close($session, $cashier->id, 450, 'Cierre de turno', [], ['CUP' => $cup450, 'USD' => $usdZero]);

        $this->assertNotNull($requested->close_requested_at);
        $this->assertNull($requested->closed_at);
        $this->assertSame('Turno mañana', $requested->shift_label);
        $this->assertFalse($requested->isOpen());

        try {
            $service->recordCashMovement($requested, $cashier->id, 'cash_in', 100, 'No debe registrarse');
            $this->fail('A session awaiting close approval must reject cash movements.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseCount('pos_cash_movements', 0);
        }

        try {
            $service->approveClose($requested, $cashier->id);
            $this->fail('The cashier who requested the close must not approve it.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertNull($requested->fresh()->closed_at);
        }

        $closed = $service->approveClose($requested, $supervisor->id);

        $this->assertSame(PosCashSession::STATUS_CLOSED, $closed->status);
        $this->assertSame($cashier->id, $closed->closed_by);
        $this->assertSame($supervisor->id, $closed->close_approved_by);
        $this->assertSame(-50, $closed->difference_amount);
    }

    public function test_close_reconciles_expected_counted_and_difference_for_cup_and_usd(): void
    {
        $user = User::factory()->create();
        $this->grantWarehouseAccess($user);
        $service = app(PosCashSessionService::class);
        $session = $service->open($this->terminal(), $user->id, 'CUP', 10000);

        $session->movements()->create([
            'user_id' => $user->id,
            'type' => PosCashMovement::TYPE_SALE,
            'amount' => 500,
            'currency' => 'USD',
            'note' => 'Venta cobrada en USD desde sesión CUP',
        ]);

        $cup9800 = ['bills' => ['100000' => 0, '50000' => 0, '20000' => 0, '10000' => 0, '5000' => 1, '2000' => 2, '1000' => 0, '500' => 1, '300' => 1, '100' => 0], 'coins' => array_fill_keys(['300', '100', '20', '5', '2', '1'], 0)];
        $usd600 = ['bills' => ['10000' => 0, '5000' => 0, '2000' => 0, '1000' => 0, '500' => 1, '200' => 0, '100' => 0], 'coins' => ['100' => 1, '50' => 0, '25' => 0, '10' => 0, '5' => 0, '1' => 0]];
        $closed = $service->close($session, $user->id, 0, 'Arqueo multimoneda', [], ['CUP' => $cup9800, 'USD' => $usd600]);

        $this->assertSame(['CUP' => 10000, 'USD' => 500], $closed->expected_cash_by_currency);
        $this->assertSame(['CUP' => 9800, 'USD' => 600], $closed->counted_cash_by_currency);
        $this->assertSame(['CUP' => -200, 'USD' => 100], $closed->difference_by_currency);
        $this->assertSame(-200, $closed->difference_amount);
    }

}