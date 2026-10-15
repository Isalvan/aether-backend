<?php

namespace Zenith\Imports\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Ejecución de una importación de Zenith desde la aplicación anterior. Usa la tabla común `migration_runs`,
 * compartida con el importador de Flowt. El resumen solo lleva recuentos e incidencias agregadas.
 *
 * @property string $id
 * @property string $source
 * @property string $user_id
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 * @property array<string, mixed>|null $summary
 */
class ImportRun extends Model
{
    use HasUuidV7;

    public const SOURCE_ZENITH_FIRESTORE = 'zenith_firestore';

    public $timestamps = false;

    protected $table = 'migration_runs';

    protected $fillable = ['source', 'user_id', 'status', 'started_at', 'completed_at', 'summary'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'completed_at' => 'datetime', 'summary' => 'array'];
    }
}
