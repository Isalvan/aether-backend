<?php

namespace Flowt\Imports\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Ejecución de una importación desde un sistema anterior. El resumen solo lleva recuentos e incidencias
 * agregadas, nunca conceptos ni importes de movimientos concretos.
 *
 * @property string $id
 * @property string $source
 * @property string $user_id
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 * @property array<string, mixed>|null $summary
 */
class MigrationRun extends Model
{
    use HasUuidV7;

    public const SOURCE_FLOWT_FIRESTORE = 'flowt_firestore';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public $timestamps = false;

    protected $table = 'migration_runs';

    protected $fillable = ['source', 'user_id', 'status', 'started_at', 'completed_at', 'summary'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'completed_at' => 'datetime', 'summary' => 'array'];
    }
}
