<?php

namespace Tests\\Feature;

use App\\Services\\Payments\\GmailZelleNotificationMonitor;
use Illuminate\\Support\\Facades\\Http;
use RuntimeException;
use Tests\\TestCase;

class GmailZelleNotificationMonitorTest extends TestCase
{
    public function test_returns_gmail_messages_as_candidates_without_marking_payment_paid(): void
    {
        config([
            'services.gmail_zelle.access_token' => 'test-oauth-token',
            'services.gmail_zelle.query' => 'from:zelle newer_than:14d',
        ]);

        Http::fake([
            'gmail.googleapis.com/gmail/v1/users/me/messages*' => Http::response([
                'messages' => [['id' => 'msg-123', 'threadId' => 'thread-123']],
            ]),
            'gmail.googleapis.com/gmail/v1/users/me/messages/msg-123*' => Http::response([
                'id' => 'msg-123',
                'threadId' => 'thread-123',
                'snippet' => 'Zelle payment notification candidate',
                'payload' => ['headers' => [
                    ['name' => 'From', 'value' => 'alerts@example.test'],
                    ['name' => 'Subject', 'value' => 'Payment received'],
                    ['name' => 'Date', 'value' => 'Mon, 14 Dec 2026 12:00:00 +0000'],
                ]],
            ]),
        ]);

        $candidates = app(GmailZelleNotificationMonitor::class)->candidates();

        $this->assertCount(1, $candidates);
        $this->assertSame('msg-123', $candidates[0]['id']);
        $this->assertSame('Payment received', $candidates[0]['subject']);
        $this->assertSame('Zelle payment notification candidate', $candidates[0]['snippet']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-oauth-token'));
    }

    public function test_missing_oauth_token_fails_closed(): void
    {
        config(['services.gmail_zelle.access_token' => '']);

        $this->expectException(RuntimeException::class);
        app(GmailZelleNotificationMonitor::class)->candidates();
    }

    public function test_requested_message_limit_is_clamped(): void
    {
        config(['services.gmail_zelle.access_token' => 'test-oauth-token']);
        Http::fake([
            'gmail.googleapis.com/gmail/v1/users/me/messages*' => Http::response(['messages' => []]),
        ]);

        app(GmailZelleNotificationMonitor::class)->candidates(1000);

        Http::assertSent(fn ($request) => $request->url() === 'https://gmail.googleapis.com/gmail/v1/users/me/messages'
            && $request['maxResults'] === 100);
    }
}
