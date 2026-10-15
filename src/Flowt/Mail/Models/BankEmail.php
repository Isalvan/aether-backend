<?php

namespace Flowt\Mail\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string|null $gmail_account
 * @property string $gmail_message_id
 * @property string|null $gmail_thread_id
 * @property string $gmail_url
 * @property string $sender
 * @property string $subject
 * @property Carbon|null $received_at
 * @property string|null $body
 * @property bool $authenticated
 * @property string $status
 * @property string|null $error_reason
 * @property int $attempts
 * @property list<array<string, mixed>>|null $extracted_movements
 * @property list<string> $transaction_ids
 * @property string|null $processing_token
 * @property Carbon|null $processing_started_at
 * @property Carbon|null $processed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class BankEmail extends Model
{
    use HasUuidV7;

    public const STATUSES = ['pending', 'processing', 'processed', 'failed', 'needs_review', 'discarded'];

    protected $table = 'flowt_bank_emails';

    protected $fillable = ['user_id', 'gmail_account', 'gmail_message_id', 'gmail_thread_id', 'gmail_url', 'sender', 'subject', 'received_at', 'body', 'authenticated', 'status', 'error_reason', 'attempts', 'extracted_movements', 'transaction_ids', 'processing_token', 'processing_started_at', 'processed_at'];

    protected $hidden = ['processing_token'];

    protected $attributes = ['status' => 'pending', 'attempts' => 0, 'transaction_ids' => '[]', 'authenticated' => false];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'authenticated' => 'boolean', 'attempts' => 'integer', 'extracted_movements' => 'array', 'transaction_ids' => 'array', 'processing_started_at' => 'datetime', 'processed_at' => 'datetime'];
    }
}
