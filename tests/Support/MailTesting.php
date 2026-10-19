<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\Contracts\BankEmailParser;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Platform\Identity\Models\User;
use Tests\Support\Mail\FakeBankEmailParser;
use Tests\Support\Mail\FakeGmailClient;

function mailDoubles(): array
{
    Http::preventStrayRequests();
    $gmail = new FakeGmailClient;
    $parser = new FakeBankEmailParser;
    $gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', 'hilo-sintetico', 'Banco de pruebas <avisos@banco.example.test>', 'Compra confirmada',
        CarbonImmutable::now('UTC'), 'Compra confirmada de 12,50 EUR en Comercio de prueba.', true,
    );
    $parser->movements = [mailExtraction()];
    app()->instance(GmailClient::class, $gmail);
    app()->instance(BankEmailParser::class, $parser);

    return [$gmail, $parser];
}

function mailLogin($test, User $user): void
{
    Auth::forgetGuards();
    $test->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

function mailConfigure(User $user, array $settings = []): MailConnection
{
    MailSettings::query()->create([
        'user_id' => $user->id, 'gemini_api_key' => 'clave-sintetica', 'enabled' => true,
        'senders' => ['avisos@banco.example.test'], ...$settings,
    ]);

    return MailConnection::query()->create([
        'user_id' => $user->id, 'gmail_account' => 'buzon@example.test', 'status' => 'active', 'last_read_at' => now()->subDay()->startOfSecond(),
        'token' => ['access_token' => 'acceso-sintetico', 'refresh_token' => 'renovacion-sintetica', 'expires_at' => now()->timestamp + 3600],
    ]);
}

function mailExtraction(array $changes = []): array
{
    return ['kind' => 'expense', 'amount' => '12.50', 'currency' => 'EUR', 'date' => now()->toDateString(), 'description' => 'Comercio de prueba', 'confidence' => 98, 'category_id' => null, ...$changes];
}

function mailCorrection(array $changes = []): array
{
    return ['kind' => 'expense', 'concept' => 'Concepto corregido', 'amount_minor' => 1234, 'currency' => 'EUR', 'occurred_at' => now()->utc()->toISOString(), ...$changes];
}

function mailRecord(User $user, array $changes = []): BankEmail
{
    return BankEmail::query()->create([
        'user_id' => $user->id, 'gmail_message_id' => 'mensaje-sintetico', 'gmail_thread_id' => 'hilo-sintetico',
        'gmail_url' => 'https://mail.google.com/mail/u/0/#all/mensaje-sintetico',
        'sender' => 'avisos@banco.example.test', 'subject' => 'Compra confirmada', 'received_at' => now()->utc(),
        'body' => 'Compra de 12,50 EUR en Comercio de prueba.', 'authenticated' => true, 'status' => 'needs_review', ...$changes,
    ]);
}
