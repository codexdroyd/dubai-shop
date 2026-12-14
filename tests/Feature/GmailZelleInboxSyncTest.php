<?php

namespace Tests\\Feature;

use App\\Models\\GmailZelleInboxCandidate;
use App\\Services\\Payments\\GmailZelleNotificationMonitor;
use App\\Services\\Payments\\GmailZelleInboxSyncService;
use Tests\\TestCase;

class GmailZelleInboxSyncTest extends TestCase
{
    public function test_sync_persists_gmail_candidates_once_and_preserves_manual_review(): void
    {
        $this->mock(GmailZelleNotificationMonitor::class, function ($mock): void {
            $mock->shouldReceive('candidates')->twice()->andReturn([
                [
                    'id' => 'gmail-message-42',
                    'thread_id' => 'gmail-thread-42',
                    'date' => 'Mon, 14 Dec 2026 12:00:00 +0000',
                    'from' => 'Zelle alerts <notify@example.test>',
                    'subject' => 'Payment received',
                    'snippet' => 'Candidate notice, not proof of payment.',
                ],
            ]);
        });

        $sync = app(GmailZelleInboxSyncService::class);
        $first = $sync->sync();
        $this->assertSame(['fetched' => 1, 'created' => 1, 'updated' => 0], $first);

        $candidate = GmailZelleInboxCandidate::query()->firstOrFail();
        $candidate->update([
            'review_status' => GmailZelleInboxCandidate::STATUS_REVIEWING,
            'review_note' => 'Validar importe y referencia manualmente.',
        ]);

        $second = $sync->sync();
        $this->assertSame(['fetched' => 1, 'created' => 0, 'updated' => 1], $second);
        $this->assertDatabaseCount('gmail_zelle_inbox_candidates', 1);
        $this->assertDatabaseHas('gmail_zelle_inbox_candidates', [
            'gmail_message_id' => 'gmail-message-42',
            'review_status' => GmailZelleInboxCandidate::STATUS_REVIEWING,
            'review_note' => 'Validar importe y referencia manualmente.',
        ]);
    }

    public function test_sync_command_reports_failure_when_gmail_is_not_configured(): void
    {
        $this->mock(GmailZelleInboxSyncService::class, function ($mock): void {
            $mock->shouldReceive('sync')->once()->andThrow(new \\RuntimeException('OAuth unavailable'));
        });

        $this->artisan('zelle:gmail-sync')->assertExitCode(1);
    }
}
