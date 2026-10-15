<?php

namespace Platform\Realtime\Actions;

use Closure;
use Illuminate\Support\Facades\DB;
use Platform\Realtime\Events\ResourceChanged;
use Throwable;

class NotifyChange
{
    /** @var array<string, ResourceChanged> */
    private array $pending = [];

    private int $suppressed = 0;

    /** @param list<string> $ids */
    public function execute(string $userId, string $app, string $resource, string $action, array $ids = []): void
    {
        if ($this->suppressed > 0) {
            return;
        }

        // Solo se agrupan cambios confirmados. Un rollback, incluso de un savepoint,
        // descarta su callback y no puede contaminar otros cambios de la petición.
        DB::afterCommit(function () use ($userId, $app, $resource, $action, $ids): void {
            $key = implode(':', [$userId, $app, $resource, $action]);
            $previous = $this->pending[$key]->ids ?? [];
            $this->pending[$key] = new ResourceChanged($userId, $app, $resource, $action, array_values(array_unique([...$previous, ...$ids])));
        });
    }

    /** Las importaciones sustituyen los avisos individuales por un único aviso global. */
    public function withoutChanges(Closure $operation): mixed
    {
        $this->suppressed++;
        try {
            return $operation();
        } finally {
            $this->suppressed--;
        }
    }

    /** Al final de cada petición, comando o mensaje del consumidor, sin colas de Laravel. */
    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $event) {
            try {
                event($event);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
