<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\Models\BankEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
});

it('resume ingresos y gastos netos de compensaciones y sin transferencias', function () {
    $user = flowtUser();
    $main = flowtWallet($user, ['name' => 'Principal']);
    $savings = flowtWallet($user, ['name' => 'Ahorro']);
    $write = mcpToken($user, write: true);
    $food = mcpJson(mcpTool($write, 'create_category', ['label' => 'Comida', 'kind' => 'expense']))['data'];
    $at = '2026-11-10T12:00:00Z';
    mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => 200000, 'wallet_id' => $main->id, 'occurred_at' => $at]));
    $dinner = mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'expense', 'concept' => 'Cena', 'amount_minor' => 6000, 'wallet_id' => $main->id, 'category_id' => $food['id'], 'occurred_at' => $at]))['data'];
    $bizum = mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'income', 'concept' => 'Bizum cena', 'amount_minor' => 3000, 'wallet_id' => $main->id, 'occurred_at' => $at]))['data'];
    mcpJson(mcpTool($write, 'compensate_transaction', ['transaction' => $dinner['id'], 'allocations' => [['transaction_id' => $bizum['id'], 'amount_minor' => 3000]]]));
    mcpJson(mcpTool($write, 'transfer_between_wallets', ['from_wallet_id' => $main->id, 'to_wallet_id' => $savings->id, 'amount_minor' => 50000, 'concept' => 'Ahorro', 'occurred_at' => $at]));
    // Fuera del periodo: no cuenta.
    mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'expense', 'concept' => 'Octubre', 'amount_minor' => 999, 'wallet_id' => $main->id, 'occurred_at' => '2026-10-15T12:00:00Z']));
    // Interno: no cuenta nunca.
    $internal = mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'income', 'concept' => 'De mi otra cuenta', 'amount_minor' => 70000, 'wallet_id' => $main->id, 'occurred_at' => $at, 'is_internal' => true]))['data'];
    expect($internal['is_internal'])->toBeTrue();

    $read = mcpToken($user);
    $summary = mcpJson(mcpTool($read, 'summarize_transactions', ['from' => '2026-11-01', 'to' => '2026-11-30', 'group_by' => 'category']))['data'];
    expect($summary['totals'])->toBe([['currency' => 'EUR', 'income_minor' => 200000, 'expense_minor' => 3000, 'balance_minor' => 197000, 'income_count' => 1, 'expense_count' => 1]])
        ->and($summary['groups'][0]['label'])->toBe('Comida')->and($summary['groups'][0]['expense_minor'])->toBe(3000);

    $byMonth = mcpJson(mcpTool($read, 'summarize_transactions', ['from' => '2026-10-01', 'to' => '2026-11-30', 'group_by' => 'month']))['data'];
    expect(collect($byMonth['groups'])->pluck('key')->all())->toBe(['2026-10', '2026-11']);
    expect(mcpTool($read, 'summarize_transactions', ['from' => '2026-11-30', 'to' => '2026-11-01'])->json('result.isError'))->toBeTrue()
        ->and(mcpTool($read, 'summarize_transactions', ['from' => '2026-11-01'])->json('result.isError'))->toBeTrue();

    // Histórico bruto, como stats/{uid} de Flowt: sin descontar compensaciones ni contar transferencias o internos.
    $historical = mcpJson(mcpTool($read, 'summarize_transactions'))['data'];
    expect($historical['from'])->toBeNull()->and($historical['to'])->toBeNull()
        ->and($historical['totals'])->toBe([['currency' => 'EUR', 'income_minor' => 203000, 'expense_minor' => 6999, 'balance_minor' => 196001, 'income_count' => 2, 'expense_count' => 2]]);

    $overview = mcpJson(mcpTool($read, 'get_overview'))['data'];
    expect($overview['current_month']['totals'][0]['expense_minor'])->toBe(3000)
        ->and($overview['previous_month']['totals'][0]['expense_minor'])->toBe(999)
        ->and(collect($overview['wallets'])->pluck('name')->all())->toContain('Principal', 'Ahorro')
        ->and($overview['bank_emails_needing_review'])->toBe(0);
});

it('no mezcla movimientos de otra cuenta en el resumen ni en el contexto', function () {
    $user = flowtUser();
    $other = flowtUser();
    $wallet = flowtWallet($other);
    $foreign = flowtPosted($other, 'expense', 1000, [$wallet->id => -1000], ['occurred_at' => '2026-11-10T12:00:00Z']);
    $read = mcpToken($user);
    expect(mcpJson(mcpTool($read, 'summarize_transactions', ['from' => '2026-11-01', 'to' => '2026-11-30']))['data']['totals'])->toBe([])
        ->and(mcpTool($read, 'get_transaction_context', ['transaction' => $foreign->id])->json('result.isError'))->toBeTrue();
});

it('da el contexto de un movimiento con su correo y los anteriores del mismo concepto', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $write = mcpToken($user, write: true);
    $groceries = mcpJson(mcpTool($write, 'create_category', ['label' => 'Súper', 'kind' => 'expense']))['data'];
    mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'expense', 'concept' => 'Mercadona', 'amount_minor' => 4000, 'wallet_id' => $wallet->id, 'category_id' => $groceries['id'], 'occurred_at' => '2026-09-01T12:00:00Z']));
    $current = mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'expense', 'concept' => 'MERCADONA ', 'amount_minor' => 2500, 'wallet_id' => $wallet->id, 'occurred_at' => '2026-11-18T12:00:00Z']))['data'];
    $email = BankEmail::query()->create([
        'user_id' => $user->id, 'gmail_account' => 'cuenta@example.com', 'gmail_message_id' => 'm-1', 'gmail_url' => 'https://mail.google.com/mail/u/0/#all/m-1', 'sender' => 'banco@example.com',
        'subject' => 'Pago con tarjeta', 'received_at' => '2026-11-18T12:01:00Z', 'body' => 'Texto', 'status' => 'processed',
    ]);
    DB::table('flowt_mail_movements')->insert(['id' => (string) Str::uuid7(), 'bank_email_id' => $email->id, 'movement_index' => 0, 'transaction_id' => $current['id']]);

    $context = mcpJson(mcpTool(mcpToken($user), 'get_transaction_context', ['transaction' => $current['id']]))['data'];
    expect($context['transaction']['id'])->toBe($current['id'])
        ->and($context['bank_email']['subject'])->toBe('Pago con tarjeta')
        ->and($context['bank_email'])->not->toHaveKey('body')
        ->and($context['has_receipt'])->toBeFalse()
        ->and(collect($context['similar'])->pluck('concept')->all())->toBe(['Mercadona'])
        ->and($context['similar_categories'][0]['label'])->toBe('Súper');
});
