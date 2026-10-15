<?php

use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    mailDoubles();
});

it('vacía solo cuerpos caducados según la retención de cada usuario y conserva los recibos', function () {
    $owner = flowtUser();
    $other = flowtUser();
    MailSettings::query()->create(['user_id' => $other->id, 'retention_days' => 30]);
    $old = mailRecord($owner, ['received_at' => now()->subDays(91), 'status' => 'processed']);
    $recent = mailRecord($owner, ['gmail_message_id' => 'reciente', 'received_at' => now()->subDays(31)]);
    $short = mailRecord($other, ['received_at' => now()->subDays(31)]);
    $fresh = mailRecord($other, ['gmail_message_id' => 'nuevo', 'received_at' => now()->subDays(29)]);
    $this->artisan('flowt:mail:prune')->assertSuccessful();
    $this->artisan('flowt:mail:prune')->assertSuccessful();
    expect($old->fresh()->body)->toBeNull()->and($short->fresh()->body)->toBeNull()
        ->and($recent->fresh()->body)->not->toBeNull()->and($fresh->fresh()->body)->not->toBeNull()
        ->and($old->fresh()->status)->toBe('processed')->and($old->fresh()->gmail_message_id)->toBe('mensaje-sintetico')
        ->and(BankEmail::query()->count())->toBe(4);
});

it('no vuelve a descargar cuerpos caducados durante un reintento', function () {
    [$gmail, $parser] = mailDoubles();
    $owner = flowtUser();
    mailConfigure($owner);
    mailRecord($owner, ['body' => null, 'received_at' => now()->subDays(91), 'status' => 'failed', 'attempts' => 1]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->body)->toBeNull()->and(BankEmail::query()->sole()->status)->toBe('needs_review')
        ->and($gmail->reads)->toBe(0)->and($parser->calls)->toBe(0);
});
