<?php

namespace Flowt\Imports\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Correspondencia entre una entidad del sistema anterior y su fila en este backend. Única por
 * origen, tipo de entidad, identificador de origen y cuenta: es lo que hace repetible la importación.
 *
 * @property string $id
 * @property string|null $migration_run_id
 * @property string $user_id
 * @property string $source
 * @property string $source_entity
 * @property string $source_id
 * @property string $target_table
 * @property string $target_id
 * @property string|null $source_hash
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MigrationIdMapping extends Model
{
    use HasUuidV7;

    protected $table = 'migration_id_mappings';

    protected $fillable = [
        'migration_run_id', 'user_id', 'source', 'source_entity', 'source_id', 'target_table', 'target_id', 'source_hash',
    ];
}
