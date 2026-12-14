<?php

namespace Tests\Feature;

use App\Services\Payments\GmailZelleNotificationMonitor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

class GmailZelleNotificationMonitorTest extends TestCase
{
    public function test_returns_gmail_messages_as_candidates_without_marking_payment_paid(): void
    {
        config([
            'services.gmail_zelle.access_token' => 'test-oauth-token',
            'services.gmail_zelle.query' => 'from:zelle newer_than:14d',
        ]);

        Http::fake(function (Request $request) {
            if (str_contains(parse_url($request->url(), PHP_URL_PATH) ?: '', '/messages/msg-123')) {
                return Http::response([
                    'id' => 'msg-123',
                    'threadId' => 'thread-123',
                    'snippet' => 'Zelle payment notification candidate',
                    'payload' => ['headers' => [
                        ['name' => 'From', 'value' => 'alerts@example.test'],
                        ['name' => 'Subject', 'value' => 'Payment received'],
                        ['name' => 'Date', 'value' => 'Mon, 14 Dec 2026 12:00:00 +0000'],
                    ]],
                ]);
            }

            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?: '', '/messages')) {
                return Http::response(['messages' => [['id' => 'msg-123', 'threadId' => 'thread-123']]]);
            }

            return Http::response(['error' => 'Unexpected Gmail API request'], 500);
        });

        $candidates = app(GmailZelleNotificationMonitor::class)->candidates();

        $this->assertCount(1, $candidates);
        $this->assertSame('msg-123', $candidates[0]['id']);
        $this->assertSame('Payment received', $candidates[0]['subject']);
        $this->assertSame('Zelle payment notification candidate', $candidates[0]['snippet']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-oauth-token'));
    }

    public function test_missing_oauth_credentials_fail_closed(): void
    {
        Cache::forget('gmail_zelle.oauth_access_token');
        config(['services.gmail_zelle.access_token' => '', 'services.gmail_zelle.refresh_token' => '']);

        $this->expectException(RuntimeException::class);
        app(GmailZelleNotificationMonitor::class)->candidates();
    }


    public function test_refreshes_access_token_when_gmail_returns_unauthorized(): void
    {
        Cache::forget('gmail_zelle.oauth_access_token');
        config([
            'services.gmail_zelle.access_token' => 'expired-token',
            'services.gmail_zelle.refresh_token' => 'test-refresh-token',
            'services.gmail_zelle.client_id' => 'test-client-id',
            'services.gmail_zelle.client_secret' => 'test-client-secret',
        ]);

        $gmailCalls = 0;
        Http::fake(function (Request $request) use (&$gmailCalls) {
            if (str_contains($request->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'fresh-token', 'expires_in' => 3600]);
            }

            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?: '', '/messages')) {
                $gmailCalls++;
                return $gmailCalls === 1
                    ? Http::response(['error' => ['message' => 'expired token']], 401)
                    : Http::response(['messages' => []]);
            }

            return Http::response(['error' => 'Unexpected Gmail API request'], 500);
        });

        $this->assertSame([], app(GmailZelleNotificationMonitor::class)->candidates());
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'oauth2.googleapis.com/token')
            && $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === 'test-refresh-token');
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer fresh-token'));
        $this->assertSame('fresh-token', Cache::get('gmail_zelle.oauth_access_token'));
    }

    public function test_requested_message_limit_is_clamped(): void
    {
        config(['services.gmail_zelle.access_token' => 'test-oauth-token']);
        Http::fake(function (Request $request) {
            return str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?: '', '/messages')
                ? Http::response(['messages' => []])
                : Http::response(['error' => 'Unexpected Gmail API request'], 500);
        });

        app(GmailZelleNotificationMonitor::class)->candidates(1000);

        Http::assertSent(fn ($request) => (parse_url($request->url(), PHP_URL_PATH) ?: '') === '/gmail/v1/users/me/messages'
            && (int) $request['maxResults'] === 100);
    }
}
