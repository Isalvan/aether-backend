<?php

namespace Flowt\Reviews;

use RuntimeException;

/** Rechazo de negocio de la revisión asistida, con el mismo código que usa Flowt (version_conflict, manual_field…). */
class ReviewRejected extends RuntimeException
{
    public const CONFLICTS = [
        'version_conflict', 'configuration_conflict', 'operation_conflict', 'review_closed', 'revert_conflict',
        'subscription_conflict', 'question_conflict', 'manual_field', 'processing_incomplete',
    ];

    public function __construct(public readonly string $reason, string $message, public readonly string $field = 'proposal')
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->reason === 'not_found' ? 404 : (in_array($this->reason, self::CONFLICTS, true) ? 409 : 422);
    }
}
