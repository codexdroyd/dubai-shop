<?php

namespace Tests\\Feature;

use App\\Services\\ElToque\\RatesService;
use Illuminate\\Support\\Facades\\Cache;
use Illuminate\\Support\\Facades\\Http;
use Tests\\TestCase;

class ElToqueRatesServiceTest extends TestCase
{
    public function test_rates_are_requested_with_bearer_token_and_cached(): void
    {
        Cache::forget('eltoque.rates.latest');
        config(['services.eltoque.token' => 'test-api-token', 'services.eltoque.base_url' => 'https://tasas.eltoque.com']);
        Http::fake(['tasas.eltoque.com/v1/trmi' => Http::response([
            'date' => '2026-12-11', 'hour' => 12, 'minutes' => 30, 'seconds' => 0,
            'tasas' => ['USD' => 450.25, 'EUR' => 490.00, 'MLC' => 400.00],
        ])]);

        $first = app(RatesService::class)->latest();
        $second = app(RatesService::class)->latest();

        $this->assertTrue($first['available']);
        $this->assertSame(450.25, $first['rates']['USD']);
        $this->assertSame('2026-12-11 12:30', $first['updated_at']);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-api-token'));
    }

    public function test_missing_token_disables_rates_without_external_request(): void
    {
        Cache::forget('eltoque.rates.latest');
        config(['services.eltoque.token' => '']);

        $result = app(RatesService::class)->latest();

        $this->assertFalse($result['available']);
        $this->assertFalse($result['configured']);
        Http::assertNothingSent();
    }
}
