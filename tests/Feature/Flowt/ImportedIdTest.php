<?php

use Flowt\Imports\ImportContext;
use Flowt\Imports\Models\MigrationIdMapping;
use Flowt\Imports\Models\MigrationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function rememberImportedId($user, string $entity, string $source, string $target): void
{
    $run = MigrationRun::query()->where('user_id', $user->id)->first()
        ?? MigrationRun::query()->create(['source' => ImportContext::SOURCE, 'user_id' => $user->id, 'status' => 'completed', 'started_at' => now()]);
    (new MigrationIdMapping)->forceFill(['migration_run_id' => $run->id, 'user_id' => $user->id, 'source' => ImportContext::SOURCE,
        'source_entity' => $entity, 'source_id' => $source, 'target_table' => 'flowt_transactions', 'target_id' => $target, 'source_hash' => str_repeat('a', 64)])->save();
}

it('traduce ids de Firestore propios y nunca los de otra cuenta', function () {
    $user = flowtUser();
    $other = flowtUser();
    $mine = (string) Str::uuid7();
    rememberImportedId($user, 'movimientos', 'mov-1', $mine);
    rememberImportedId($other, 'movimientos', 'mov-2', (string) Str::uuid7());

    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])->postJson('/api/v1/flowt/imported-ids', ['entity' => 'movimientos', 'ids' => ['mov-1', 'mov-2', 'nada']])
        ->assertOk()->assertExactJson(['data' => ['mov-1' => $mine]]);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])->postJson('/api/v1/flowt/imported-ids', ['entity' => 'suscripciones', 'ids' => []])
        ->assertOk()->assertContent('{"data":{}}');
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])->postJson('/api/v1/flowt/imported-ids', ['entity' => 'stats', 'ids' => ['x']])->assertUnprocessable();
});
