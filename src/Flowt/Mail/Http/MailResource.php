<?php

namespace Flowt\Mail\Http;

use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailSettings;

class MailResource
{
    /** @return array<string, mixed> */
    public static function settings(MailSettings $settings): array
    {
        return [
            'has_gemini_api_key' => filled($settings->gemini_api_key), 'model' => $settings->model,
            'senders' => $settings->senders, 'retention_days' => $settings->retention_days,
            'confidence_threshold' => $settings->confidence_threshold, 'enabled' => $settings->enabled,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function connection(?MailConnection $connection): ?array
    {
        return $connection === null ? null : [
            'gmail_account' => $connection->gmail_account, 'status' => $connection->status,
            'read_from_at' => $connection->read_from_at?->toISOString(),
            'last_read_at' => $connection->last_read_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    public static function email(BankEmail $email, bool $detail = false): array
    {
        $data = [
            'id' => $email->id, 'gmail_account' => $email->gmail_account, 'gmail_message_id' => $email->gmail_message_id, 'gmail_thread_id' => $email->gmail_thread_id,
            'gmail_url' => $email->gmail_url, 'sender' => $email->sender, 'subject' => $email->subject,
            'received_at' => $email->received_at?->toISOString(), 'status' => $email->status,
            'error_reason' => $email->error_reason, 'attempts' => $email->attempts,
            'transaction_ids' => $email->transaction_ids, 'processed_at' => $email->processed_at?->toISOString(),
            'created_at' => $email->created_at->toISOString(), 'updated_at' => $email->updated_at->toISOString(),
        ];
        if ($detail) {
            $data['body'] = $email->body;
            $data['authenticated'] = $email->authenticated;
            $data['extracted_movements'] = $email->extracted_movements;
        }

        return $data;
    }
}
