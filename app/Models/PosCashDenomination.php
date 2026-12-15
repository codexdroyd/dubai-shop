<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Validation\\ValidationException;

class PosCashDenomination extends Model
{
    protected $fillable = ['currency', 'type', 'value', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['value' => 'decimal:2', 'is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(function (PosCashDenomination $denomination): void {
            if (! in_array($denomination->currency, ['CUP', 'USD'], true)) {
                throw ValidationException::withMessages(['currency' => 'Solo se admiten CUP y USD.']);
            }
            if (! in_array($denomination->type, ['bills', 'coins'], true)) {
                throw ValidationException::withMessages(['type' => 'Selecciona billete o moneda.']);
            }
            if ((float) $denomination->value <= 0 || round((float) $denomination->value * 100) < 1) {
                throw ValidationException::withMessages(['value' => 'El valor debe ser mayor que cero.']);
            }
        });
    }

    public static function activeGroupedInMinorUnits(): array
    {
        $result = ['CUP' => ['bills' => [], 'coins' => []], 'USD' => ['bills' => [], 'coins' => []]];

        static::query()->where('is_active', true)->orderBy('sort_order')->orderByDesc('value')->get()
            ->each(function (self $denomination) use (&$result): void {
                $minor = (int) round((float) $denomination->value * 100);
                $result[$denomination->currency][$denomination->type][$minor] = rtrim(rtrim(number_format((float) $denomination->value, 2, '.', ''), '0'), '.');
            });

        return $result;
    }
}
