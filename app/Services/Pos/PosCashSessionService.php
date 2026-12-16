<?php

namespace App\Services\Pos;

use App\Models\PosCashMovement;
use App\Models\PosCashDenomination;
use App\Models\PosCashSession;
use App\Models\PosTerminal;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosCashSessionService
{
    public function open(
        PosTerminal $terminal,
        int $userId,
        string $currency,
        int $openingAmount,
        ?string $note = null,
        ?string $shiftLabel = null,
        int $openingAmountUSD = 0,
    ): PosCashSession {
        if ($openingAmount < 0 || $openingAmountUSD < 0 || ! in_array($currency, ['CUP', 'USD'], true)) {
            throw ValidationException::withMessages(['opening_cash_amount' => 'El importe inicial o la moneda no son válidos.']);
        }

        return DB::transaction(function () use ($terminal, $userId, $currency, $openingAmount, $openingAmountUSD, $note, $shiftLabel): PosCashSession {
            $lockedTerminal = PosTerminal::query()->lockForUpdate()->with(['location', 'warehouse'])->findOrFail($terminal->id);
            $cashier = User::query()->findOrFail($userId);

            if (! $cashier->hasWarehousePermission($lockedTerminal->warehouse_id, 'pos.operate')) {
                throw new AuthorizationException('No tienes permiso para operar cajas en este almacén.');
            }
            $this->assertAssignedCashier($cashier, $lockedTerminal);

            if (! $lockedTerminal->is_active || ! $lockedTerminal->location?->is_active || ! $lockedTerminal->warehouse?->is_active) {
                throw ValidationException::withMessages(['pos_terminal_id' => 'El terminal, establecimiento y almacén deben estar activos.']);
            }

            foreach (['CUP' => $openingAmount, 'USD' => $openingAmountUSD] as $code => $initialAmount) {
                $cashLimit = $lockedTerminal->cashLimitFor($code);
                if ($cashLimit !== null && $initialAmount > $cashLimit) {
                    throw ValidationException::withMessages(['opening_cash_amount' => 'El fondo inicial en '.$code.' supera el límite de efectivo configurado para este terminal.']);
                }
            }

            $alreadyOpen = PosCashSession::query()
                ->where('pos_terminal_id', $lockedTerminal->id)
                ->where('status', PosCashSession::STATUS_OPEN)
                ->whereNull('closed_at')
                ->lockForUpdate()
                ->exists();

            if ($alreadyOpen) {
                throw ValidationException::withMessages(['pos_terminal_id' => 'Este terminal ya tiene una sesión de caja abierta.']);
            }

            return PosCashSession::query()->create([
                'pos_terminal_id' => $lockedTerminal->id,
                'opened_by' => $userId,
                'status' => PosCashSession::STATUS_OPEN,
                'currency' => $currency,
                'opening_cash_amount' => $openingAmount,
                'opening_cash_by_currency' => ['CUP' => $openingAmount, 'USD' => $openingAmountUSD],
                'opening_note' => $note,
                'shift_label' => filled($shiftLabel) ? trim($shiftLabel) : null,
                'opened_at' => now(),
            ]);
        });
    }

    public function recordCashMovement(
        PosCashSession $session,
        int $userId,
        string $type,
        int $amount,
        string $note,
        ?string $reference = null,
        ?string $currency = null,
    ): PosCashMovement {
        if (! in_array($type, [PosCashMovement::TYPE_CASH_IN, PosCashMovement::TYPE_CASH_OUT], true) || $amount <= 0 || trim($note) === '') {
            throw ValidationException::withMessages(['amount' => 'Indica un importe positivo y un motivo válido para la entrada o salida de efectivo.']);
        }

        $currency = strtoupper($currency ?: $session->currency);
        if (! in_array($currency, ['CUP', 'USD'], true)) {
            throw ValidationException::withMessages(['currency' => 'Selecciona CUP o USD para el movimiento de caja.']);
        }

        return DB::transaction(function () use ($session, $userId, $type, $amount, $note, $reference, $currency): PosCashMovement {
            $locked = PosCashSession::query()->with('terminal')->lockForUpdate()->findOrFail($session->id);
            $cashier = User::query()->findOrFail($userId);

            if (! $cashier->hasWarehousePermission($locked->terminal->warehouse_id, 'pos.operate')) {
                throw new AuthorizationException('No tienes permiso para operar cajas en este almacén.');
            }
            $this->assertAssignedCashier($cashier, $locked->terminal);

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['session' => 'La caja está cerrada o pendiente de aprobación de cierre.']);
            }

            $balances = $this->expectedCashByCurrency($locked);
            $availableCash = $balances[$currency] ?? 0;

            if ($type === PosCashMovement::TYPE_CASH_OUT && $amount > $availableCash) {
                throw ValidationException::withMessages(['amount' => 'La salida supera el efectivo disponible en la caja.']);
            }

            if ($type === PosCashMovement::TYPE_CASH_IN
                && ($cashLimit = $locked->terminal->cashLimitFor($currency)) !== null
                && $availableCash + $amount > $cashLimit) {
                throw ValidationException::withMessages(['amount' => 'La entrada supera el límite de efectivo configurado para este terminal.']);
            }

            return $locked->movements()->create([
                'user_id' => $userId,
                'type' => $type,
                'amount' => $amount,
                'currency' => $currency,
                'reference' => $reference,
                'note' => trim($note),
            ]);
        });
    }

    public function close(
        PosCashSession $session,
        int $userId,
        int $countedAmount,
        ?string $note = null,
        array $countedByCurrency = [],
        array $denominationCounts = [],
    ): PosCashSession {
        if ($countedAmount < 0 || collect($countedByCurrency)->contains(fn ($amount): bool => ! is_numeric($amount) || (int) $amount < 0)) {
            throw ValidationException::withMessages(['counted_cash_amount' => 'El efectivo contado no puede ser negativo.']);
        }

        return DB::transaction(function () use ($session, $userId, $countedAmount, $note, $countedByCurrency, $denominationCounts): PosCashSession {
            $locked = PosCashSession::query()->with('terminal')->lockForUpdate()->findOrFail($session->id);
            $cashier = User::query()->findOrFail($userId);

            if (! $cashier->hasWarehousePermission($locked->terminal->warehouse_id, 'pos.operate')) {
                throw new AuthorizationException('No tienes permiso para operar cajas en este almacén.');
            }
            $this->assertAssignedCashier($cashier, $locked->terminal);

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['session' => 'La sesión ya está cerrada o tiene un cierre pendiente de aprobación.']);
            }

            $expectedByCurrency = $this->expectedCashByCurrency($locked);
            $denominations = PosCashDenomination::activeGroupedInMinorUnits();
            $calculatedCountedByCurrency = ['CUP' => 0, 'USD' => 0];
            foreach ($denominations as $currencyCode => $groups) {
                if (! isset($denominationCounts[$currencyCode]) || ! is_array($denominationCounts[$currencyCode])) {
                    throw ValidationException::withMessages(['denominationCounts.'.$currencyCode => 'Debes completar el arqueo de billetes de '.$currencyCode.'.']);
                }

                // Coins are optional: many registers operate exclusively with bills.
                // A currency must still have at least one active denomination configured.
                $activeDenominationCount = 0;

                foreach ($groups as $type => $values) {
                    if ($values === []) {
                        continue;
                    }

                    $activeDenominationCount += count($values);

                    if (! isset($denominationCounts[$currencyCode][$type]) || ! is_array($denominationCounts[$currencyCode][$type])) {
                        throw ValidationException::withMessages(['denominationCounts.'.$currencyCode.'.'.$type => 'Completa todas las denominaciones activas.']);
                    }

                    foreach (array_keys($values) as $value) {
                        $rawCount = $denominationCounts[$currencyCode][$type][(string) $value] ?? $denominationCounts[$currencyCode][$type][$value] ?? null;
                        if ($rawCount === null || ! is_numeric($rawCount) || (int) $rawCount < 0 || (string) (int) $rawCount !== (string) $rawCount) {
                            throw ValidationException::withMessages(['denominationCounts.'.$currencyCode.'.'.$type.'.'.$value => 'Introduce una cantidad entera igual o superior a cero para cada denominación.']);
                        }
                        $calculatedCountedByCurrency[$currencyCode] += $value * (int) $rawCount;
                    }
                }

                if ($activeDenominationCount === 0) {
                    throw ValidationException::withMessages(['denominationCounts.'.$currencyCode => 'Debe existir al menos una denominación activa para el arqueo de '.$currencyCode.'.']);
                }
            }
            $countedByCurrency = $calculatedCountedByCurrency;
            $differenceByCurrency = [];
            foreach (['CUP', 'USD'] as $currencyCode) {
                $differenceByCurrency[$currencyCode] = $countedByCurrency[$currencyCode] - ($expectedByCurrency[$currencyCode] ?? 0);
            }
            $expected = $expectedByCurrency[$locked->currency] ?? 0;

            if ($locked->terminal->supervised_closing) {
                $locked->update([
                    'close_requested_by' => $userId,
                    'close_requested_at' => now(),
                    'close_counted_cash_amount' => $countedByCurrency[$locked->currency],
                    'close_counted_cash_by_currency' => $countedByCurrency,
                    'close_counted_cash_denominations' => $denominationCounts,
                    'close_request_note' => $note,
                    'expected_cash_amount' => $expected,
                    'expected_cash_by_currency' => $expectedByCurrency,
                    'counted_cash_amount' => $countedByCurrency[$locked->currency],
                    'counted_cash_by_currency' => $countedByCurrency,
                    'counted_cash_denominations' => $denominationCounts,
                    'difference_amount' => $differenceByCurrency[$locked->currency],
                    'difference_by_currency' => $differenceByCurrency,
                ]);

                return $locked->refresh();
            }

            $locked->update([
                'status' => PosCashSession::STATUS_CLOSED,
                'closed_by' => $userId,
                'expected_cash_amount' => $expected,
                'expected_cash_by_currency' => $expectedByCurrency,
                'counted_cash_amount' => $countedByCurrency[$locked->currency],
                'counted_cash_by_currency' => $countedByCurrency,
                'counted_cash_denominations' => $denominationCounts,
                'difference_amount' => $differenceByCurrency[$locked->currency],
                'difference_by_currency' => $differenceByCurrency,
                'closing_note' => $note,
                'closed_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    public function approveClose(PosCashSession $session, int $approverId): PosCashSession
    {
        return DB::transaction(function () use ($session, $approverId): PosCashSession {
            $locked = PosCashSession::query()->with('terminal')->lockForUpdate()->findOrFail($session->id);
            $approver = User::query()->findOrFail($approverId);

            if (! $approver->hasAdminPermission('pos_cash_sessions.approve_close')
                || ! $approver->hasWarehousePermission($locked->terminal->warehouse_id, 'pos.operate')) {
                throw new AuthorizationException('No tienes permiso para aprobar cierres de caja en este almacén.');
            }

            if ($locked->closed_at !== null || $locked->close_requested_at === null || $locked->status !== PosCashSession::STATUS_OPEN) {
                throw ValidationException::withMessages(['session' => 'No existe una solicitud de cierre pendiente para aprobar.']);
            }

            if ((int) $locked->close_requested_by === $approverId) {
                throw ValidationException::withMessages(['session' => 'El cajero que solicita el cierre no puede aprobar su propio cierre.']);
            }

            $expectedByCurrency = $this->expectedCashByCurrency($locked);
            $countedByCurrency = $locked->close_counted_cash_by_currency ?? [$locked->currency => (int) $locked->close_counted_cash_amount];
            $differenceByCurrency = [];
            foreach (['CUP', 'USD'] as $currencyCode) {
                $countedByCurrency[$currencyCode] = (int) ($countedByCurrency[$currencyCode] ?? 0);
                $differenceByCurrency[$currencyCode] = $countedByCurrency[$currencyCode] - ($expectedByCurrency[$currencyCode] ?? 0);
            }
            $expected = $expectedByCurrency[$locked->currency] ?? 0;
            $counted = $countedByCurrency[$locked->currency];

            $locked->update([
                'status' => PosCashSession::STATUS_CLOSED,
                'closed_by' => $locked->close_requested_by,
                'close_approved_by' => $approverId,
                'close_approved_at' => now(),
                'expected_cash_amount' => $expected,
                'counted_cash_amount' => $counted,
                'difference_amount' => $differenceByCurrency[$locked->currency],
                'expected_cash_by_currency' => $expectedByCurrency,
                'counted_cash_by_currency' => $countedByCurrency,
                'counted_cash_denominations' => $locked->close_counted_cash_denominations,
                'difference_by_currency' => $differenceByCurrency,
                'closing_note' => $locked->close_request_note,
                'closed_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    private function assertAssignedCashier(User $user, PosTerminal $terminal): void
    {
        $assignedIds = array_map('intval', $terminal->assigned_cashier_ids ?? []);

        if ($assignedIds !== [] && ! in_array((int) $user->id, $assignedIds, true)) {
            throw new AuthorizationException('No estás asignado a este terminal POS.');
        }
    }

    private function cashTotals(PosCashSession $session): object
    {
        return $session->movements()
            ->selectRaw("COALESCE(SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END), 0) as cash_in", [
                PosCashMovement::TYPE_CASH_IN, PosCashMovement::TYPE_SALE,
            ])
            ->selectRaw("COALESCE(SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END), 0) as cash_out", [
                PosCashMovement::TYPE_CASH_OUT, PosCashMovement::TYPE_REFUND,
            ])->first();
    }

    private function expectedCash(PosCashSession $session): int
    {
        return $this->expectedCashByCurrency($session)[$session->currency] ?? 0;
    }

    private function expectedCashByCurrency(PosCashSession $session): array
    {
        $balances = ['CUP' => 0, 'USD' => 0];
        $openingByCurrency = $session->opening_cash_by_currency ?? [$session->currency => (int) $session->opening_cash_amount];
        foreach (['CUP', 'USD'] as $code) $balances[$code] = (int) ($openingByCurrency[$code] ?? 0);
        foreach ($session->movements()->get(['type', 'amount', 'currency']) as $movement) {
            $code = strtoupper((string) $movement->currency);
            if (! array_key_exists($code, $balances)) continue;
            if (in_array($movement->type, [PosCashMovement::TYPE_CASH_IN, PosCashMovement::TYPE_SALE], true)) {
                $balances[$code] += (int) $movement->amount;
            } elseif (in_array($movement->type, [PosCashMovement::TYPE_CASH_OUT, PosCashMovement::TYPE_REFUND], true)) {
                $balances[$code] -= (int) $movement->amount;
            }
        }
        foreach ($balances as $code => $amount) {
            if ($amount < 0) throw ValidationException::withMessages(['session' => 'Los movimientos registrados producen un saldo negativo en '.$code.'. Revisa los movimientos antes de cerrar.']);
        }
        return $balances;
    }
}
