<?php

namespace Platform\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Preferencias comunes de la cuenta. Los ajustes propios de cada aplicación no van aquí.
 *
 * @property string $user_id
 * @property string $locale
 * @property string $timezone
 * @property string $theme
 * @property Carbon $updated_at
 */
class UserPreference extends Model
{
    public const CREATED_AT = null;

    public const DEFAULT_LOCALE = 'es-ES';

    public const DEFAULT_TIMEZONE = 'Europe/Madrid';

    public const DEFAULT_THEME = 'system';

    public const THEMES = ['system', 'light', 'dark'];

    public $incrementing = false;

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    protected $fillable = ['user_id', 'locale', 'timezone', 'theme'];

    protected function casts(): array
    {
        return ['updated_at' => 'datetime'];
    }

    /**
     * Preferencias efectivas de una cuenta: las guardadas o, si no hay fila, las de por defecto (sin guardarlas).
     * Es el punto de consulta para cualquier módulo que necesite la zona horaria o el idioma del usuario.
     */
    public static function forUser(string $userId): self
    {
        return self::query()->find($userId) ?? new self([
            'user_id' => $userId,
            'locale' => self::DEFAULT_LOCALE,
            'timezone' => self::DEFAULT_TIMEZONE,
            'theme' => self::DEFAULT_THEME,
        ]);
    }
}
