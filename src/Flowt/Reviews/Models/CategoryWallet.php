<?php

namespace Flowt\Reviews\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Cartera de la que salen los gastos de una categoría.
 *
 * @property string $id
 * @property string $user_id
 * @property string $category_id
 * @property string $wallet_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CategoryWallet extends Model
{
    use HasUuidV7;

    public const MAX = 200;

    protected $table = 'flowt_category_wallets';

    protected $fillable = ['user_id', 'category_id', 'wallet_id'];

    /** @return array<string, string> category_id => wallet_id */
    public static function mapFor(string $userId): array
    {
        /** @var array<string, string> */
        return self::query()->where('user_id', $userId)->pluck('wallet_id', 'category_id')->all();
    }
}
