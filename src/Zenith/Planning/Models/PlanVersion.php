<?php

namespace Zenith\Planning\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Copia del plan desde el lunes en que entra en vigor.
 *
 * @property string $id
 * @property string $user_id
 * @property Carbon $effective_from
 * @property array<string, mixed> $document
 * @property Carbon $created_at
 */
class PlanVersion extends Model
{
    use HasUuidV7;

    /** Versión inicial: el plan que había antes de la primera edición rige todas las semanas anteriores. */
    public const BASELINE = '1970-01-05';

    public const UPDATED_AT = null;

    protected $table = 'zenith_plan_versions';

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'document' => 'array'];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $document = $this->document;
        $document['weeks'] = array_map(static fn (array $week) => (object) $week, $document['weeks'] ?? []);

        return ['effective_from' => $this->effective_from->toDateString(), ...$document, 'created_at' => $this->created_at->toISOString()];
    }
}
