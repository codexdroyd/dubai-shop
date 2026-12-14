<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GmailZelleNotificationMonitor
{
    private const TOKEN_CACHE_KEY = 'gmail_zelle.oauth_access_token';

    /**
     * Fetch likely Zelle notifications as reconciliation candidates.
     * Gmail messages are untrusted evidence and must never auto-approve a payment.
     *
     * @return array<int, array{id: string, thread_id: string, date: string|null, from: string|null, subject: string|null, snippet: string}>
     */
    public function candidates(int $limit = 25): array
    {
        $limit = max(1, min($limit, 100));
        $query = (string) config('services.gmail_zelle.query', 'from:(zelle OR notifications@zelle.com) newer_than:14d');
        $list = $this->gmailGet('messages', ['q' => $query, 'maxResults' => $limit])->throw()->json();

        $candidates = [];
        foreach (($list['messages'] ?? []) as $message) {
            if (! isset($message['id'])) {
                continue;
            }

            $messageId = (string) $message['id'];
            $detail = $this->gmailGet('messages/'.rawurlencode($messageId), [
                'format' => 'metadata',
                'metadataHeaders' => ['From', 'Subject', 'Date'],
            ])->throw()->json();

            $headers = collect($detail['payload']['headers'] ?? [])
                ->mapWithKeys(fn (array $header): array => [strtolower((string) ($header['name'] ?? '')) => (string) ($header['value'] ?? '')]);

            $candidates[] = [
                'id' => (string) ($detail['id'] ?? $messageId),
                'thread_id' => (string) ($detail['threadId'] ?? $message['threadId'] ?? ''),
                'date' => $headers->get('date'),
                'from' => $headers->get('from'),
                'subject' => $headers->get('subject'),
                'snippet' => (string) ($detail['snippet'] ?? ''),
            ];
        }

        return $candidates;
    }

    private function gmailGet(string $endpoint, array $query = []): Response
    {
        $token = $this->accessToken();
        $response = $this->client($token)->get($endpoint, $query);

        if ($response->status() !== 401) {
            return $response;
        }

        $token = $this->refreshAccessToken();
        return $this->client($token)->get($endpoint, $query);
    }

    private function accessToken(): string
    {
        $token = (string) Cache::get(self::TOKEN_CACHE_KEY, config('services.gmail_zelle.access_token', ''));

        if ($token !== '') {
            return $token;
        }

        if ((string) config('services.gmail_zelle.refresh_token') === '') {
            throw new RuntimeException('Gmail API no está configurada: falta el access token o refresh token OAuth.');
        }

        return $this->refreshAccessToken();
    }

    private function refreshAccessToken(): string
    {
        $refreshToken = (string) config('services.gmail_zelle.refresh_token');
        $clientId = (string) config('services.gmail_zelle.client_id');
        $clientSecret = (string) config('services.gmail_zelle.client_secret');

        if ($refreshToken === '' || $clientId === '' || $clientSecret === '') {
            throw new RuntimeException('No se puede renovar Gmail OAuth: configura refresh token, client ID y client secret.');
        }

        $response = Http::asForm()
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->post((string) config('services.gmail_zelle.token_url', 'https://oauth2.googleapis.com/token'), [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
            ])->throw()->json();

        $token = (string) ($response['access_token'] ?? '');
        if ($token === '') {
            throw new RuntimeException('Google OAuth no devolvió un access token válido.');
        }

        $expiresIn = max(60, (int) ($response['expires_in'] ?? 3600) - 60);
        Cache::put(self::TOKEN_CACHE_KEY, $token, now()->addSeconds($expiresIn));

        return $token;
    }

    private function client(string $token): PendingRequest
    {
        return Http::baseUrl('https://gmail.googleapis.com/gmail/v1/users/me/')
            ->acceptJson()
            ->withToken($token)
            ->connectTimeout(5)
            ->timeout(15);
    }
}
