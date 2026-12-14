<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GmailZelleNotificationMonitor
{
    /**
     * Fetch likely Zelle notifications as reconciliation candidates.
     * Gmail messages are untrusted evidence and must never auto-approve a payment.
     *
     * @return array<int, array{id: string, thread_id: string, date: string|null, from: string|null, subject: string|null, snippet: string}>
     */
    public function candidates(int $limit = 25): array
    {
        $token = (string) config('services.gmail_zelle.access_token');
        if ($token === '') {
            throw new RuntimeException('Gmail API no está configurada: falta el token OAuth de acceso.');
        }

        $limit = max(1, min($limit, 100));
        $query = (string) config('services.gmail_zelle.query', 'from:(zelle OR notifications@zelle.com) newer_than:14d');
        $client = $this->client($token);
        $list = $client->get('messages', ['q' => $query, 'maxResults' => $limit])->throw()->json();

        $candidates = [];
        foreach (($list['messages'] ?? []) as $message) {
            if (! isset($message['id'])) {
                continue;
            }

            $messageId = (string) $message['id'];
            $detail = $client->get('messages/'.rawurlencode($messageId), [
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

    private function client(string $token): PendingRequest
    {
        return Http::baseUrl('https://gmail.googleapis.com/gmail/v1/users/me/')
            ->acceptJson()
            ->withToken($token)
            ->connectTimeout(5)
            ->timeout(15);
    }
}
