<?php

namespace App\\Services\\Payments;

use App\\Models\\GmailZelleInboxCandidate;

class GmailZelleInboxSyncService
{
    /**
     * Import Gmail messages into a local review inbox, without approving payments.
     *
     * @return array{fetched:int,created:int,updated:int}
     */
    public function sync(int $limit = 25): array
    {
        $messages = app(GmailZelleNotificationMonitor::class)->candidates($limit);
        $created = 0;
        $updated = 0;

        foreach ($messages as $message) {
            $candidate = GmailZelleInboxCandidate::query()->firstOrNew([
                'gmail_message_id' => $message['id'],
            ]);

            $isNew = ! $candidate->exists;
            $candidate->fill([
                'gmail_thread_id' => $message['thread_id'] ?: null,
                'message_date' => $message['date'] ? strtotime($message['date']) ? date('Y-m-d H:i:s', strtotime($message['date'])) : null : null,
                'sender' => $message['from'],
                'subject' => $message['subject'],
                'snippet' => $message['snippet'],
            ]);

            // Preserve any human review decision when a known message is refreshed.
            if ($isNew) {
                $candidate->review_status = GmailZelleInboxCandidate::STATUS_UNREVIEWED;
            }

            $candidate->save();
            $isNew ? $created++ : $updated++;
        }

        return ['fetched' => count($messages), 'created' => $created, 'updated' => $updated];
    }
}
