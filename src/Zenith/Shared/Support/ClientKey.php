<?php

namespace Zenith\Shared\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Zenith\Shared\Exceptions\ZenithException;

/**
 * Identificador que pone la aplicación al crear (UUID generado en el dispositivo).
 *
 * Con él, el mismo objeto tiene el mismo id en la app y en el backend desde el primer momento,
 * también si se crea sin conexión, y reintentar el alta no lo duplica: devuelve lo ya creado.
 */
final class ClientKey
{
    /** Regla de validación del campo `id` en las altas. @return list<string> */
    public static function rule(): array
    {
        return ['sometimes', 'uuid'];
    }

    /** Id pedido en minúsculas, o null si no se envió. @param array<string, mixed> $data */
    public static function requested(array $data): ?string
    {
        $id = $data['id'] ?? null;

        return is_string($id) && $id !== '' ? strtolower($id) : null;
    }

    /**
     * Lo ya creado con ese id por la misma cuenta, o null si el id está libre.
     * Un id de otra cuenta o de algo borrado no se puede reutilizar (409).
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $class
     * @return TModel|null
     */
    public static function existing(string $class, string $ownerColumn, string $userId, ?string $id): ?Model
    {
        if ($id === null) {
            return null;
        }
        $query = $class::query();
        if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withTrashed(); // @phpstan-ignore method.notFound
        }
        $found = $query->whereKey($id)->first();
        if ($found === null) {
            return null;
        }
        $trashed = method_exists($found, 'trashed') && $found->trashed();
        if ((string) $found->getAttribute($ownerColumn) !== $userId || $trashed) {
            throw new ZenithException('Ese identificador ya está en uso.', 409);
        }

        return $found;
    }
}
