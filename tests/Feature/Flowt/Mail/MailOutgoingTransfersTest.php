<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\Actions\ProcessBankEmail;
use Flowt\Mail\Clients\GeminiBankEmailParser;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner, ['senders' => ['avisos@banco.example.test', 'avisos@unicaja.example.test']]);
    $this->wallet = flowtWallet($this->owner, ['wallet_type' => 'primary']);
});

function unicajaNotice(string $subject): GmailMessage
{
    return new GmailMessage(
        'mensaje-sintetico', 'hilo-sintetico', 'Unicaja <avisos@unicaja.example.test>', $subject,
        CarbonImmutable::now('UTC'), 'Has enviado 25,00 EUR a Persona de prueba.', true,
    );
}

it('descarta sin IA el aviso de transferencia de Unicaja que duplica el de cargo', function () {
    $this->gmail->messages['mensaje-sintetico'] = unicajaNotice('Transferencia realizada');
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('discarded')->and($email->error_reason)->toContain('duplicado')
        ->and($this->parser->calls)->toBe(0)->and(Transaction::query()->count())->toBe(0);
});

it('contabiliza el aviso de cargo de Unicaja de un Bizum sin propósito', function () {
    $this->gmail->messages['mensaje-sintetico'] = unicajaNotice('Nuevo pago y cargo en tu cuenta');
    $this->parser->movements = [mailExtraction(['amount' => '25.00', 'description' => 'Bizum a Persona de prueba'])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $transaction = Transaction::query()->sole();
    expect(BankEmail::query()->sole()->status)->toBe('processed')->and($this->parser->calls)->toBe(1)
        ->and($transaction->kind)->toBe('expense')->and($transaction->amount_minor)->toBe(2500)
        ->and($transaction->concept)->toBe('Bizum a Persona de prueba');
});

it('reconoce el aviso duplicado solo para Unicaja y por el principio del asunto', function (string $sender, ?string $subject, bool $expected) {
    expect(ProcessBankEmail::isDuplicateNotice($sender, $subject))->toBe($expected);
})->with([
    'unicaja' => ['avisos@unicaja.example.test', 'Transferencia realizada', true],
    'mayúsculas y espacios' => ['avisos@unicaja.example.test', '  TRANSFERENCIA   REALIZADA con éxito', true],
    'cargo' => ['avisos@unicaja.example.test', 'Nuevo pago y cargo en tu cuenta', false],
    'otro banco' => ['avisos@banco.example.test', 'Transferencia realizada', false],
    'en medio del asunto' => ['avisos@unicaja.example.test', 'Aviso: transferencia realizada', false],
    'sin asunto' => ['avisos@unicaja.example.test', null, false],
]);

it('pide a Gemini apuntar los Bizum y transferencias salientes aunque no digan para qué', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '[]']]]]]])]);
    app(GeminiBankEmailParser::class)->parse('Texto ficticio', now()->toDateString(), 'clave-sintetica', 'gemini-3.5-flash', []);
    Http::assertSent(function (ClientRequest $request): bool {
        $prompt = $request['systemInstruction']['parts'][0]['text'];

        return str_contains($prompt, 'with or without a stated purpose') && str_contains($prompt, 'Bizum a Juan')
            && str_contains($prompt, 'use sin_categorizar and baja');
    });
});
