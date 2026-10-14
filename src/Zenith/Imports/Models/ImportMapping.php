<?php

namespace Zenith\Imports\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Correspondencia entre una entidad de la aplicación anterior y su fila en Zenith (tabla común
 * `migration_id_mappings`). Única por origen, tipo de entidad, identificador de origen y cuenta.
 *
 * @property string $id
 * @property string|null $migration_run_id
 * @property string $user_id
 * @property string $source
 * @property string $source_entity
 * @property string $source_id
 * @property string $target_table
 * @property string $target_id
 * @property bool|null $created_by_import
 * @property string|null $source_hash
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ImportMapping extends Model
{
    use HasUuidV7;

    protected $table = 'migration_id_mappings';

    protected $fillable = [
        'migration_run_id', 'user_id', 'source', 'source_entity', 'source_id', 'target_table', 'target_id', 'source_hash', 'created_by_import',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_by_import' => 'boolean'];
    }
}
