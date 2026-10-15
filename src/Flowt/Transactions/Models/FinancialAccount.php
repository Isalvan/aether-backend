<?php

namespace Flowt\Transactions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Cuenta de origen de una operación (el banco del que procede). No es una cartera ni tiene saldo,
 * y nunca guarda un número de cuenta o de tarjeta completo.
 *
 * @property string $id
 * @property string $user_id
 * @property string $name
 * @property string|null $institution
 * @property string|null $masked_identifier
 * @property string $currency
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class FinancialAccount extends Model
{
    use HasUuidV7;
    use SoftDeletes;

    protected $table = 'flowt_financial_accounts';

    protected $fillable = ['user_id', 'name', 'institution', 'masked_identifier', 'currency', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
