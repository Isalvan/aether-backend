<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\Actions\ReviewTaxKinds;
use Flowt\Mail\Clients\GeminiTaxKindClassifier;
use Flowt\Mail\Contracts\TaxKindClassifier;
use Flowt\Mail\Models\MailSettings;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Platform\Identity\Enums\UserStatus;

require_once __DIR__.'/../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

function taxMovement($test, string $kind, int $amount, array $attributes = []): Transaction
{
    return flowtPosted($test->owner, $kind, $amount, [$test->wallet->id => $kind === 'expense' ? -$amount : $amount], $attributes);
}

/** Clasificador simulado: responde según el concepto y registra lo que recibe. */
class FakeTaxKindClassifier implements TaxKindClassifier
{
    /** @var list<list<array<string, mixed>>> */
    public array $calls = [];

    public bool $fail = false;

    /** @param array<string, string> $answers */
    public function __construct(public array $answers = []) {}

    public function classify(array $rows, string $apiKey, string $model): array
    {
        $this->calls[] = $rows;
        if ($this->fail) {
            throw new RuntimeException('Fallo simulado de IA.');
        }

        return collect($rows)->mapWithKeys(fn (array $row): array => [$row['id'] => $this->answers[$row['concept']] ?? 'none'])->all();
    }
}

it('marca, cambia y descarta la Renta de un movimiento; la marca del usuario manda sobre la propuesta', function () {
    $movement = taxMovement($this, 'income', 420, ['concept' => 'Intereses de prueba', 'suggested_tax_kind' => 'interest']);
    $this->getJson('/api/v1/flowt/transactions/'.$movement->id)->assertOk()
        ->assertJsonPath('data.tax', ['kind' => 'interest', 'label' => 'Intereses de cuentas', 'source' => 'ai', 'user_mark' => null, 'suggested' => 'interest']);
    $this->patchJson('/api/v1/flowt/transactions/'.$movement->id, ['tax_kind' => 'dividends'])->assertOk()
        ->assertJsonPath('data.tax.kind', 'dividends')->assertJsonPath('data.tax.source', 'user');
    $this->patchJson('/api/v1/flowt/transactions/'.$movement->id, ['tax_kind' => 'none'])->assertOk()
        ->assertJsonPath('data.tax.kind', null)->assertJsonPath('data.tax.user_mark', 'none');
    $this->patchJson('/api/v1/flowt/transactions/'.$movement->id, ['tax_kind' => null])->assertOk()
        ->assertJsonPath('data.tax.kind', 'interest')->assertJsonPath('data.tax.source', 'ai');
    $this->patchJson('/api/v1/flowt/transactions/'.$movement->id, ['tax_kind' => 'inventado'])->assertUnprocessable()->assertJsonValidationErrors('tax_kind');
});

it('solo deja marcar ingresos y gastos, y nunca un movimiento ajeno', function () {
    $other = flowtWallet($this->owner, ['name' => 'Otra']);
    $transfer = flowtPosted($this->owner, 'transfer', 1000, [$this->wallet->id => -1000, $other->id => 1000]);
    $this->patchJson('/api/v1/flowt/transactions/'.$transfer->id, ['tax_kind' => 'donation'])->assertUnprocessable()->assertJsonValidationErrors('tax_kind');
    $stranger = flowtUser();
    $foreign = flowtPosted($stranger, 'expense', 500, [flowtWallet($stranger)->id => -500]);
    $this->patchJson('/api/v1/flowt/transactions/'.$foreign->id, ['tax_kind' => 'donation'])->assertNotFound();
    expect($foreign->fresh()->tax_kind)->toBeNull();
});

it('junta la Renta del año por tipo y cuenta lo que falta confirmar', function () {
    $year = 2026;
    taxMovement($this, 'income', 310, ['suggested_tax_kind' => 'interest', 'occurred_at' => CarbonImmutable::create($year, 3, 1, 12)]);
    taxMovement($this, 'income', 225, ['tax_kind' => 'interest', 'occurred_at' => CarbonImmutable::create($year, 6, 1, 12)]);
    taxMovement($this, 'expense', 5000, ['tax_kind' => 'donation', 'concept' => 'ONG de prueba', 'occurred_at' => CarbonImmutable::create($year, 5, 1, 12)]);
    taxMovement($this, 'expense', 900, ['suggested_tax_kind' => 'pension', 'tax_kind' => 'none', 'occurred_at' => CarbonImmutable::create($year, 5, 2, 12)]);
    taxMovement($this, 'income', 100, ['tax_kind' => 'interest', 'occurred_at' => CarbonImmutable::create($year - 1, 12, 31, 12)]);
    $voided = taxMovement($this, 'income', 100, ['tax_kind' => 'interest', 'occurred_at' => CarbonImmutable::create($year, 2, 1, 12)]);
    Transaction::query()->whereKey($voided->id)->update(['status' => 'voided', 'voided_at' => now()]);
    $stranger = flowtUser();
    flowtPosted($stranger, 'income', 999, [flowtWallet($stranger)->id => 999], ['tax_kind' => 'interest', 'occurred_at' => CarbonImmutable::create($year, 2, 1, 12)]);

    $report = $this->getJson('/api/v1/flowt/tax-report?year='.$year)->assertOk()->json('data');
    expect($report['pending_confirmation'])->toBe(1)
        ->and(collect($report['groups'])->map(fn (array $group): array => [$group['kind'], $group['income_minor'], $group['expense_minor'], count($group['transactions'])])->all())
        ->toBe([['interest', 535, 0, 2], ['donation', 0, 5000, 1]])
        ->and($report['groups'][0]['section'])->toBe('Rendimientos del capital mobiliario')
        ->and($report['groups'][0]['transactions'][0]['source'])->toBe('ai');
    $this->getJson('/api/v1/flowt/tax-report?year=hola')->assertUnprocessable();
});

it('guarda la propuesta de Renta que llega con el correo sin descartar el movimiento si es inválida', function (mixed $proposal, ?string $stored, bool $reviewed) {
    [, $parser] = mailDoubles();
    mailConfigure($this->owner);
    flowtWallet($this->owner, ['wallet_type' => 'primary', 'name' => 'Principal']);
    $parser->movements = [mailExtraction(['tax_kind' => $proposal])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $transaction = Transaction::query()->where('source', 'email')->sole();
    expect($transaction->suggested_tax_kind)->toBe($stored)->and($transaction->tax_reviewed_at !== null)->toBe($reviewed)
        ->and($transaction->tax_kind)->toBeNull();
})->with([
    'tipo' => ['donation', 'donation', true],
    'ninguno' => ['none', null, true],
    'inventado' => ['inventado', null, true],
    'sin respuesta' => [null, null, false],
]);

it('revisa con la IA el histórico de este año y el anterior sin tocar la marca del usuario', function () {
    $classifier = new FakeTaxKindClassifier(['Intereses de prueba' => 'interest']);
    app()->instance(TaxKindClassifier::class, $classifier);
    MailSettings::query()->create(['user_id' => $this->owner->id, 'gemini_api_key' => 'clave-sintetica', 'enabled' => true]);
    $interest = taxMovement($this, 'income', 420, ['concept' => 'Intereses de prueba']);
    $coffee = taxMovement($this, 'expense', 250, ['concept' => 'Cafetería de prueba']);
    $manual = taxMovement($this, 'income', 100, ['concept' => 'Marcado a mano', 'tax_kind' => 'none']);
    $old = taxMovement($this, 'income', 100, ['concept' => 'Muy antiguo', 'occurred_at' => now()->subYears(3)]);
    $stranger = flowtUser();
    $foreign = flowtPosted($stranger, 'income', 100, [flowtWallet($stranger)->id => 100], ['concept' => 'Ajeno']);

    $this->artisan('flowt:tax:review')->assertSuccessful();

    $sent = collect($classifier->calls)->flatten(1)->pluck('concept')->all();
    expect($sent)->toEqualCanonicalizing(['Intereses de prueba', 'Cafetería de prueba'])
        ->and($interest->fresh()->suggested_tax_kind)->toBe('interest')
        ->and($coffee->fresh()->suggested_tax_kind)->toBeNull()->and($coffee->fresh()->tax_reviewed_at)->not->toBeNull()
        ->and($manual->fresh()->tax_kind)->toBe('none')->and($manual->fresh()->tax_reviewed_at)->toBeNull()
        ->and($old->fresh()->tax_reviewed_at)->toBeNull()->and($foreign->fresh()->tax_reviewed_at)->toBeNull();

    // Una segunda pasada no vuelve a llamar a la IA.
    $this->artisan('flowt:tax:review')->assertSuccessful();
    expect($classifier->calls)->toHaveCount(1);
});

it('deja el histórico para la siguiente pasada si la IA falla o la cuenta no la tiene activada', function () {
    $classifier = new FakeTaxKindClassifier;
    $classifier->fail = true;
    app()->instance(TaxKindClassifier::class, $classifier);
    $settings = MailSettings::query()->create(['user_id' => $this->owner->id, 'gemini_api_key' => 'clave-sintetica', 'enabled' => true]);
    $movement = taxMovement($this, 'income', 420);
    $this->artisan('flowt:tax:review')->assertSuccessful();
    expect($movement->fresh()->tax_reviewed_at)->toBeNull();
    $settings->update(['enabled' => false]);
    $classifier->fail = false;
    $this->artisan('flowt:tax:review')->assertSuccessful();
    expect($classifier->calls)->toHaveCount(1)->and($movement->fresh()->tax_reviewed_at)->toBeNull();
});

it('omite la revisión fiscal sin una cuenta activa con acceso a Flowt', function (bool $disabled) {
    $user = $disabled ? flowtUser(['status' => UserStatus::DISABLED]) : userWithoutFlowt();
    $classifier = new FakeTaxKindClassifier;
    app()->instance(TaxKindClassifier::class, $classifier);
    mailConfigure($user);
    $movement = flowtPosted($user, 'income', 100, [flowtWallet($user)->id => 100]);

    expect(app(ReviewTaxKinds::class)->execute($user->id))->toBe(0);
    $this->artisan('flowt:tax:review')->assertSuccessful();

    expect($classifier->calls)->toBe([])->and($movement->fresh()->tax_reviewed_at)->toBeNull();
})->with(['usuario deshabilitado' => [true], 'usuario sin acceso a Flowt' => [false]]);

it('envía a la revisión fiscal una copia saneada del concepto y conserva el original', function () {
    $concept = 'Intereses ES00 0000 0000 00 0000000000, tarjeta 0000 0000 0000 0000, documento 00000000A';
    $sanitized = 'Intereses [CUENTA_REDACTADA], tarjeta [TARJETA_REDACTADA], documento [ID_REDACTADO]';
    $classifier = new FakeTaxKindClassifier([$sanitized => 'interest']);
    app()->instance(TaxKindClassifier::class, $classifier);
    mailConfigure($this->owner);
    $movement = taxMovement($this, 'income', 100, ['concept' => $concept]);

    $this->artisan('flowt:tax:review')->assertSuccessful();

    expect(collect($classifier->calls)->flatten(1)->pluck('concept')->all())->toBe([$sanitized])
        ->and($movement->fresh()->concept)->toBe($concept)
        ->and($movement->fresh()->suggested_tax_kind)->toBe('interest');
});

it('el clasificador de Gemini pide el tipo con esquema y descarta identificadores que no envió', function () {
    $answer = json_encode([['id' => 'a', 'tax_kind' => 'interest'], ['id' => 'intruso', 'tax_kind' => 'donation'], ['id' => 'b']]);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $answer]]]]]])]);
    $result = app(GeminiTaxKindClassifier::class)->classify([
        ['id' => 'a', 'kind' => 'income', 'amount' => '4.20', 'currency' => 'EUR', 'date' => '2026-03-01', 'category' => null, 'concept' => 'Intereses'],
        ['id' => 'b', 'kind' => 'expense', 'amount' => '2.50', 'currency' => 'EUR', 'date' => '2026-03-01', 'category' => null, 'concept' => 'Café'],
    ], 'clave-sintetica', 'modelo-sintetico');
    expect($result)->toBe(['a' => 'interest']);
    Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('x-goog-api-key', 'clave-sintetica')
        && in_array('none', $request['generationConfig']['responseSchema']['items']['properties']['tax_kind']['enum'], true));
});

it('programa la revisión del histórico cada hora', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'flowt:tax:review'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 * * * *')->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(30)->and($event->runInBackground)->toBeTrue();
});
