<?php

namespace App\Services\ElToque;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RatesService
{
    private const CACHE_KEY = 'eltoque.rates.latest';
    private const STALE_CACHE_KEY = 'eltoque.rates.stale';
    private const LAST_REQUEST_KEY = 'eltoque.rates.last_request_at';
    private const FAILURE_CACHE_KEY = 'eltoque.rates.last_failure';
    private const REQUEST_LOCK_KEY = 'eltoque.rates.request_lock';
    private const CACHE_TTL_SECONDS = 600;
    private const STALE_CACHE_TTL_SECONDS = 86400;
    private const FAILURE_CACHE_TTL_SECONDS = 60;
    private const MIN_REQUEST_INTERVAL_MICROSECONDS = 1000000;

    public function latest(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && ($cached['available'] ?? false)) {
            return $cached;
        }

        try {
            return Cache::lock(self::REQUEST_LOCK_KEY, 20)->block(15, function (): array {
                // Recheck after acquiring the lock: another worker may have refreshed the rates.
                $cached = Cache::get(self::CACHE_KEY);

                if (is_array($cached) && ($cached['available'] ?? false)) {
                    return $cached;
                }

                $stale = Cache::get(self::STALE_CACHE_KEY);

                if (Cache::has(self::FAILURE_CACHE_KEY)) {
                    return $this->fallback($stale, configured: true);
                }

                $token = trim((string) config('services.eltoque.token'));

                if ($token === '') {
                    return $this->fallback($stale, configured: false);
                }

                $this->waitForRequestSlot();
                Cache::put(self::LAST_REQUEST_KEY, microtime(true), 300);

                try {
                    $response = Http::acceptJson()
                        ->withToken($token)
                        ->connectTimeout(5)
                        ->timeout(10)
                        ->get(rtrim((string) config('services.eltoque.base_url'), '/').'/v1/trmi');

                    if (! $response->successful()) {
                        Log::warning('elTOQUE rates API returned a non-success response.', ['status' => $response->status()]);

                        return $this->failedFallback($stale);
                    }

                    $payload = $response->json();
                    $rates = is_array($payload) && isset($payload['tasas']) && is_array($payload['tasas'])
                        ? $this->normalizeRates($payload['tasas'])
                        : [];

                    if ($rates === []) {
                        Log::warning('elTOQUE rates API returned an invalid or empty rates payload.');

                        return $this->failedFallback($stale);
                    }

                    $result = [
                        'available' => true,
                        'configured' => true,
                        'rates' => $rates,
                        'updated_at' => isset($payload['date'], $payload['hour'], $payload['minutes'])
                            ? sprintf('%s %02d:%02d', $payload['date'], (int) $payload['hour'], (int) $payload['minutes'])
                            : now()->format('Y-m-d H:i'),
                        'stale' => false,
                    ];

                    Cache::forget(self::FAILURE_CACHE_KEY);
                    Cache::put(self::CACHE_KEY, $result, self::CACHE_TTL_SECONDS);
                    Cache::put(self::STALE_CACHE_KEY, $result, self::STALE_CACHE_TTL_SECONDS);

                    return $result;
                } catch (\Throwable $exception) {
                    Log::warning('Unable to retrieve elTOQUE rates.', ['exception' => $exception::class]);

                    return $this->failedFallback($stale);
                }
            });
        } catch (LockTimeoutException $exception) {
            Log::warning('Timed out waiting for the elTOQUE rates request lock.');

            return $this->fallback(Cache::get(self::STALE_CACHE_KEY), configured: true);
        }
    }

    /** Normalize elTOQUE labels and expose only USD/CUP rates used by this project. */
    private function normalizeRates(array $rates): array
    {
        $normalized = [];

        foreach ($rates as $code => $value) {
            if (is_array($value)) {
                $code = $value['code'] ?? $value['currency'] ?? $value['moneda'] ?? $value['codigo'] ?? $code;
                $value = $value['rate'] ?? $value['value'] ?? $value['valor'] ?? $value['tasa'] ?? null;
            }

            $code = strtoupper(trim((string) $code));
            if ($code === 'EURO' || $code === 'EU') {
                $code = 'EUR';
            }

            if (in_array($code, ['USD', 'CUP'], true) && is_numeric($value) && (float) $value > 0) {
                $normalized[$code] = (float) $value;
            }
        }

        return $normalized;
    }

    private function waitForRequestSlot(): void
    {
        $lastRequestAt = (float) Cache::get(self::LAST_REQUEST_KEY, 0);
        $elapsedMicroseconds = (int) ((microtime(true) - $lastRequestAt) * 1000000);
        $remainingMicroseconds = self::MIN_REQUEST_INTERVAL_MICROSECONDS - $elapsedMicroseconds;

        if ($remainingMicroseconds > 0) {
            usleep($remainingMicroseconds);
        }
    }

    private function failedFallback(mixed $stale): array
    {
        Cache::put(self::FAILURE_CACHE_KEY, true, self::FAILURE_CACHE_TTL_SECONDS);

        return $this->fallback($stale, configured: true);
    }

    private function fallback(mixed $stale, bool $configured): array
    {
        if (is_array($stale) && ($stale['available'] ?? false)) {
            return array_merge($stale, [
                'configured' => $configured,
                'stale' => true,
            ]);
        }

        return [
            'available' => false,
            'configured' => $configured,
            'rates' => [],
            'updated_at' => null,
            'stale' => false,
        ];
    }
}
