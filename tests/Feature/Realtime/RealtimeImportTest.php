<?php

use Flowt\Imports\ImportFlowt;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Platform\Realtime\Actions\NotifyChange;
use Platform\Realtime\Events\ResourceChanged;

uses(DatabaseMigrations::class);

function realtimeImportFixture(): array
{
    return [
        'format' => 'flowt-firestore-export', 'version' => 1, 'owner_uid' => 'propietario-sintetico',
        'exported_at' => '2026-01-03T12:00:00Z',
        'collections' => [
            'huchas' => [[
                'id' => 'principal', 'nombre' => 'Cartera sintética', 'es_principal' => true, 'orden' => 0,
                'saldo_acumulado' => 1, 'tipo_aportacion' => 'flat', 'valor_aportacion' => 0, 'deuda_pendiente' => 0,
            ]],
            'movimientos' => [[
                'id' => 'ingreso', 'concepto' => 'Ingreso sintético', 'importe' => 1,
                'fecha_operacion' => '2026-01-01T12:00:00Z', 'tipo' => 'ingreso', 'hucha_id' => 'principal',
            ]],
            'suscripciones' => [], 'categorias' => [], 'bancos' => [], 'settings' => ['divisa' => 'EUR'],
        ],
    ];
}

it('el comando emite solo el aviso global en importaciones reales y ninguno en dry-run', function (bool $dryRun) {
    Event::fake([ResourceChanged::class]);
    $user = flowtUser();
    $directory = storage_path('framework/testing');
    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }
    $path = $directory.'/realtime-'.Str::uuid7().'.json';
    file_put_contents($path, json_encode(realtimeImportFixture(), JSON_THROW_ON_ERROR));
    try {
        $this->artisan('flowt:import', ['file' => $path, '--user' => $user->email, '--dry-run' => $dryRun])->assertSuccessful();
    } finally {
        unlink($path);
    }

    if ($dryRun) {
        Event::assertNotDispatched(ResourceChanged::class);
        $this->assertDatabaseCount('flowt_transactions', 0);
    } else {
        Event::assertDispatched(ResourceChanged::class, 1);
        Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $event): bool => $event->broadcastOn()[0]->name === 'private-users.'.$user->id
            && $event->broadcastWith() === ['app' => 'flowt', 'resource' => '*', 'action' => 'imported', 'ids' => []]);
        $this->assertDatabaseCount('flowt_transactions', 1);
    }
})->with([false, true]);

it('no avisa de una importación fallida y restablece los avisos siguientes', function () {
    Event::fake([ResourceChanged::class]);
    $user = flowtUser();
    expect(fn () => app(ImportFlowt::class)->execute($user, realtimeImportFixture(), writeReport: function (): void {
        throw new RuntimeException('Fallo sintético antes del commit');
    }))->toThrow(RuntimeException::class, 'Fallo sintético antes del commit');
    app(NotifyChange::class)->flush();
    Event::assertNotDispatched(ResourceChanged::class);
    $this->assertDatabaseCount('flowt_transactions', 0);

    app(NotifyChange::class)->execute($user->id, 'flowt', 'settings', 'updated', [$user->id]);
    app(NotifyChange::class)->flush();
    Event::assertDispatched(ResourceChanged::class, 1);
});
