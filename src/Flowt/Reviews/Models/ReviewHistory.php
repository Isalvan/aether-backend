<?php

namespace Flowt\Reviews\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Auditoría de una revisión aplicada: qué cambió (antes y después), con qué pruebas y cómo deshacerlo.
 *
 * @property string $id
 * @property string $user_id
 * @property string $transaction_id
 * @property string $operation_id
 * @property string $request_digest
 * @property array<string, array{before: array<string, mixed>, after: array<string, mixed>}> $effects
 * @property array{from: string, to: string, credits: array<string, int>}|null $wallet_move
 * @property array<string, mixed> $financial_guard
 * @property string|null $created_subscription_id
 * @property array<string, mixed>|null $subscription_evidence
 * @property string $reason
 * @property list<array<string, mixed>> $evidence
 * @property array<string, int> $evidence_versions
 * @property string $prompt_version
 * @property array<string, mixed> $result
 * @property bool $reverted
 * @property Carbon|null $reverted_at
 * @property Carbon $created_at
 */
class ReviewHistory extends Model
{
    use HasUuidV7;

    public const UPDATED_AT = null;

    public const PROMPT_VERSION = 'daily-review-v1';

    protected $table = 'flowt_review_history';

    protected $fillable = [
        'id', 'user_id', 'transaction_id', 'operation_id', 'request_digest', 'effects', 'wallet_move', 'financial_guard',
        'created_subscription_id', 'subscription_evidence', 'reason', 'evidence', 'evidence_versions', 'prompt_version',
        'result', 'reverted', 'reverted_at',
    ];

    protected function casts(): array
    {
        return [
            'effects' => 'array', 'wallet_move' => 'array', 'financial_guard' => 'array', 'subscription_evidence' => 'array',
            'evidence' => 'array', 'evidence_versions' => 'array', 'result' => 'array', 'reverted' => 'boolean',
            'reverted_at' => 'datetime', 'created_at' => 'datetime',
        ];
    }
}
