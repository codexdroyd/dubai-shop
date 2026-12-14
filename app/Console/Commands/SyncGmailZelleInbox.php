<?php

namespace App\\Console\\Commands;

use App\\Services\\Payments\\GmailZelleInboxSyncService;
use Illuminate\\Console\\Command;
use Throwable;

class SyncGmailZelleInbox extends Command
{
    protected $signature = 'zelle:gmail-sync {--limit=25 : Maximum Gmail messages to import}';

    protected $description = 'Import Gmail Zelle notification candidates into the review inbox (never approves payments)';

    public function handle(GmailZelleInboxSyncService $sync): int
    {
        try {
            $result = $sync->sync((int) $this->option('limit'));
            $this->info(sprintf(
                'Gmail Zelle sync complete: %d fetched, %d created, %d updated.',
                $result['fetched'],
                $result['created'],
                $result['updated'],
            ));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Gmail Zelle sync failed. Check application logs; no payment was approved.');

            return self::FAILURE;
        }
    }
}
