<?php

namespace Tests\\Feature;

use App\\Models\\PosCashDenomination;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class PosCashDenominationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_cup_and_usd_denomination_sets_are_seeded(): void
    {
        $denominations = PosCashDenomination::activeGroupedInMinorUnits();

        $this->assertArrayHasKey(100000, $denominations['CUP']['bills']);
        $this->assertArrayHasKey(1, $denominations['CUP']['coins']);
        $this->assertArrayHasKey(10000, $denominations['USD']['bills']);
        $this->assertArrayHasKey(25, $denominations['USD']['coins']);
    }

    public function test_admin_added_and_disabled_denomination_changes_future_cash_count_configuration(): void
    {
        $custom = PosCashDenomination::query()->create([
            'currency' => 'CUP',
            'type' => 'bills',
            'value' => 2000.50,
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $configured = PosCashDenomination::activeGroupedInMinorUnits();
        $this->assertSame('2000.5', $configured['CUP']['bills'][200050]);

        $custom->update(['is_active' => false]);

        $configured = PosCashDenomination::activeGroupedInMinorUnits();
        $this->assertArrayNotHasKey(200050, $configured['CUP']['bills']);
    }

    public function test_duplicate_currency_type_and_value_is_rejected_by_database(): void
    {
        $this->expectException(\\Illuminate\\Database\\QueryException::class);

        PosCashDenomination::query()->create([
            'currency' => 'USD',
            'type' => 'coins',
            'value' => 0.25,
            'is_active' => true,
        ]);
    }
}
