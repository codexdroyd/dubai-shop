<?php

namespace Tests\Feature;

use App\Services\ElToque\RatesService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ElToqueRatesServiceTest extends TestCase
{
    private function clearRatesCache(): void
    {
        Cache::forget('eltoque.rates.latest');
        Cache::forget('eltoque.rates.stale');
        Cache::forget('eltoque.rates.last_request_at');
        Cache::forget('eltoque.rates.last_failure');
    }

    private function validPayload(): array
    {
        return [
            'date' => '2026-12-11',
            'hour' => 12,
            'minutes' => 30,
            'seconds' => 0,
            'tasas' => ['USD' => 450.25, 'CUP' => 1.00, 'EUR' => 490.00, 'MLC' => 400.00],
        ];
    }

    public function test_only_cup_and_usd_rates_are_exposed_from_eltoque(): void
    {
        $this->clearRatesCache();
        config(['services.eltoque.token' => 'test-api-token', 'services.eltoque.base_url' => 'https://tasas.eltoque.com']);
        Http::fake(['tasas.eltoque.com/v1/trmi' => Http::response([
            'date' => '2026-12-12',
            'hour' => 10,
            'minutes' => 15,
            'tasas' => ['USD' => 450.25, 'CUP' => 1.00, 'EURO' => 490.00, 'MLC' => 400.00],
        ])]);

        $result = app(RatesService::class)->latest();

        $this->assertTrue($result['available']);
        $this->assertSame(450.25, $result['rates']['USD']);
        $this->assertSame(1.0, $result['rates']['CUP']);
        $this->assertArrayNotHasKey('EUR', $result['rates']);
        $this->assertArrayNotHasKey('EURO', $result['rates']);
        $this->assertArrayNotHasKey('MLC', $result['rates']);
    }

    public function test_rates_are_requested_with_bearer_token_and_cached(): void
    {
        $this->clearRatesCache();
        config(['services.eltoque.token' => 'test-api-token', 'services.eltoque.base_url' => 'https://tasas.eltoque.com']);
        Http::fake(['tasas.eltoque.com/v1/trmi' => Http::response($this->validPayload())]);

        $first = app(RatesService::class)->latest();
        $second = app(RatesService::class)->latest();

        $this->assertTrue($first['available']);
        $this->assertSame(450.25, $first['rates']['USD']);
        $this->assertSame('2026-12-11 12:30', $first['updated_at']);
        $this->assertFalse($first['stale']);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-api-token'));
    }

    public function test_last_valid_rates_are_returned_when_eltoque_is_unavailable(): void
    {
        $this->clearRatesCache();
        config(['services.eltoque.token' => 'test-api-token', 'services.eltoque.base_url' => 'https://tasas.eltoque.com']);
        Http::fakeSequence()
            ->push($this->validPayload())
            ->push(['message' => 'Unavailable'], 503);

        $service = app(RatesService::class);
        $first = $service->latest();
        Cache::forget('eltoque.rates.latest');
        $second = $service->latest();

        $this->assertTrue($first['available']);
        $this->assertTrue($second['available']);
        $this->assertTrue($second['stale']);
        $this->assertSame(450.25, $second['rates']['USD']);
        $this->assertSame($first['updated_at'], $second['updated_at']);

        Cache::forget('eltoque.rates.latest');
        $third = $service->latest();

        $this->assertTrue($third['available']);
        $this->assertTrue($third['stale']);
        Http::assertSentCount(2);
    }

    public function test_external_requests_are_separated_by_at_least_one_second(): void
    {
        $this->clearRatesCache();
        config(['services.eltoque.token' => 'test-api-token', 'services.eltoque.base_url' => 'https://tasas.eltoque.com']);
        Http::fake(['tasas.eltoque.com/v1/trmi' => Http::response($this->validPayload())]);

        Cache::put('eltoque.rates.last_request_at', microtime(true), 300);
        $startedAt = microtime(true);

        app(RatesService::class)->latest();

        $this->assertGreaterThanOrEqual(0.95, microtime(true) - $startedAt);
        Http::assertSentCount(1);
    }

    public function test_missing_token_disables_rates_without_external_request(): void
    {
        $this->clearRatesCache();
        config(['services.eltoque.token' => '']);

        $result = app(RatesService::class)->latest();

        $this->assertFalse($result['available']);
        $this->assertFalse($result['configured']);
        Http::assertNothingSent();
    }
}
