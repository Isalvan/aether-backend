<?php

namespace Platform\Audit\Actions;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Models\User;

class RecordAuditEntry
{
    private const FORBIDDEN_METADATA_KEYS = '/password|token|secret|cookie|authorization/i';

    /**
     * Registra una acción sensible. Debe llamarse dentro de la misma transacción que el cambio auditado.
     *
     * $action sigue el formato modulo.recurso.verbo (p. ej. identity.user.disabled).
     * $actor nulo significa que la acción la ejecuta el sistema (comando de consola o proceso interno).
     *
     * @param  array<string, scalar|null>  $metadata  Contexto mínimo; nunca secretos ni datos privados.
     */
    public function execute(
        string $action,
        ?User $actor = null,
        ?Model $target = null,
        array $metadata = [],
        string $result = AuditEntry::RESULT_SUCCESS,
        ?string $ipAddress = null,
    ): AuditEntry {
        foreach (array_keys($metadata) as $key) {
            if (preg_match(self::FORBIDDEN_METADATA_KEYS, (string) $key) === 1) {
                throw new InvalidArgumentException("La auditoría no admite el metadato [{$key}].");
            }
        }

        return AuditEntry::create([
            'actor_user_id' => $actor?->getKey(),
            'actor_type' => $actor === null ? AuditEntry::ACTOR_SYSTEM : AuditEntry::ACTOR_USER,
            'action' => $action,
            'target_type' => $target?->getMorphClass(),
            'target_id' => $target?->getKey(),
            'result' => $result,
            'metadata' => $metadata,
            'ip_address' => $ipAddress,
        ]);
    }
}
