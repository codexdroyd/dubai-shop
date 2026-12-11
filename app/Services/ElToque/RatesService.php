<?php

namespace App\\Services\\ElToque;

use Illuminate\\Support\\Facades\\Cache;
use Illuminate\\Support\\Facades\\Http;
use Illuminate\\Support\\Facades\\Log;

class RatesService
{
    private const CACHE_KEY = 'eltoque.rates.latest';
    private const CACHE_TTL_SECONDS = 600;

    public function latest(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
            $token = trim((string) config('services.eltoque.token'));

            if ($token === '') {
                return ['available' => false, 'configured' => false, 'rates' => [], 'updated_at' => null];
            }

            try {
                $response = Http::acceptJson()->withToken($token)->connectTimeout(5)->timeout(10)
                    ->get(rtrim((string) config('services.eltoque.base_url'), '/').'/v1/trmi');

                if (! $response->successful()) {
                    Log::warning('elTOQUE rates API returned a non-success response.', ['status' => $response->status()]);
                    return ['available' => false, 'configured' => true, 'rates' => [], 'updated_at' => null];
                }

                $payload = $response->json();
                $rates = is_array($payload) && isset($payload['tasas']) && is_array($payload['tasas']) ? $payload['tasas'] : [];

                return [
                    'available' => $rates !== [],
                    'configured' => true,
                    'rates' => $rates,
                    'updated_at' => isset($payload['date'], $payload['hour'], $payload['minutes'])
                        ? sprintf('%s %02d:%02d', $payload['date'], (int) $payload['hour'], (int) $payload['minutes'])
                        : now()->format('Y-m-d H:i'),
                ];
            } catch (\\Throwable $exception) {
                Log::warning('Unable to retrieve elTOQUE rates.', ['exception' => $exception::class]);
                return ['available' => false, 'configured' => true, 'rates' => [], 'updated_at' => null];
            }
        });
    }
}
