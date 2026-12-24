<?php

use Carbon\CarbonImmutable;
use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Mcp\Tools\InternalApi;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->user = flowtUser();
    $this->main = flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary']);
    $this->subs = flowtWallet($this->user, ['name' => 'Suscripciones', 'wallet_type' => 'subscriptions']);
    flowtPosted($this->user, 'income', 100000, [$this->main->id => 95000, $this->subs->id => 5000], ['occurred_at' => now()->subDays(3)]);
    $this->write = mcpToken($this->user, write: true);
    $this->read = mcpToken($this->user);
});

/** Llama a una herramienta de Flowt y devuelve su JSON, o falla con el texto del error. */
function flowtExtra(string $token, string $name, array $arguments = []): array
{
    $response = mcpTool($token, $name, $arguments);
    expect($response->json('error'))->toBeNull();
    if ($response->json('result.isError') === true) {
        throw new RuntimeException($name.': '.$response->json('result.content.0.text'));
    }

    return json_decode($response->json('result.content.0.text'), true);
}

it('publica las herramientas propias del backend y oculta las de escritura a un token de lectura', function () {
    $read = collect(mcpCall($this->read, 'tools/list')->json('result.tools'))->pluck('name');
    expect($read)->toContain('list_upcoming_charges', 'list_banks', 'get_receipt')->not->toContain('set_bank_balance', 'lend_between_huchas', 'reconcile_hucha');
    $write = collect(mcpCall($this->write, 'tools/list')->json('result.tools'))->pluck('name');
    expect($write)->toContain('set_bank_balance', 'lend_between_huchas', 'reconcile_hucha');
});

it('lista los próximos cobros y avisa de la hucha que no llega', function () {
    flowtExtra($this->write, 'create_subscription', ['nombre' => 'Música', 'importe' => 10.99, 'dia_pago' => 25, 'frecuencia' => 'mensual', 'categoria' => 'musica',
        'fecha_inicio' => '2026-01-25', 'hucha_id' => $this->subs->id]);
    flowtExtra($this->write, 'create_subscription', ['nombre' => 'Gimnasio', 'importe' => 45, 'dia_pago' => 1, 'frecuencia' => 'mensual', 'categoria' => 'fitness',
        'fecha_inicio' => '2026-01-01', 'hucha_id' => $this->subs->id]);

    $upcoming = flowtExtra($this->read, 'list_upcoming_charges', ['days' => 30]);
    expect(array_column($upcoming['items'], 'nombre'))->toBe(['Música', 'Gimnasio'])
        ->and($upcoming['items'][0])->toMatchArray(['fecha' => '2026-11-25', 'importe' => 10.99, 'hucha' => 'Suscripciones'])
        ->and($upcoming['total'])->toEqual(55.99);
    $subs = collect($upcoming['huchas'])->firstWhere('hucha_id', $this->subs->id);
    expect($subs)->toMatchArray(['cobros' => 2, 'saldo' => 50, 'alcanza' => false, 'falta_desde' => '2026-12-01'])
        ->and($subs['saldo_tras_cobros'])->toEqual(-5.99);
});

it('lista los bancos con su saldo estimado y guarda el saldo real', function () {
    $bank = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Banco', 'currency' => 'EUR']);
    $banks = flowtExtra($this->read, 'list_banks');
    expect($banks['items'][0])->toMatchArray(['id' => $bank->id, 'nombre' => 'Banco', 'saldo_estimado' => null])
        ->and($banks['bancos_sin_saldo'])->toBe(1)->and($banks['diferencia'])->toBeNull()->and($banks['total_huchas'])->toEqual(1000);

    $anchored = flowtExtra($this->write, 'set_bank_balance', ['bank_id' => $bank->id, 'saldo' => 1234.56]);
    expect($anchored['saldo_ancla'])->toEqual(1234.56)->and($anchored['saldo_estimado'])->toEqual(1234.56);
    $banks = flowtExtra($this->read, 'list_banks');
    expect($banks['total_estimado'])->toEqual(1234.56)->and($banks['diferencia'])->toEqual(234.56)->and($banks['bancos_sin_saldo'])->toBe(0);
});

it('devuelve el ticket de un gasto con la parte exacta de cada persona', function () {
    $expense = flowtPosted($this->user, 'expense', 2345, [$this->main->id => -2345], ['concept' => 'Mercadona']);
    (new InternalApi($this->user))->call('PUT', 'flowt/transactions/'.$expense->id.'/receipt', ['merchant' => 'Mercadona', 'lines' => [
        ['description' => 'Leche', 'amount_minor' => 594, 'people' => [0]],
        ['description' => 'Pizza', 'amount_minor' => 1200, 'people' => [1, 2]],
        ['description' => 'Pan', 'amount_minor' => 600],
    ], 'people' => [['name' => 'Yo', 'is_me' => true], ['name' => 'Ana'], ['name' => 'Luis']]]);

    $receipt = flowtExtra($this->read, 'get_receipt', ['movement_id' => $expense->id]);
    expect($receipt['comercio'])->toBe('Mercadona')->and($receipt['total'])->toEqual(23.45)->and($receipt['diferencia'])->toEqual(-0.49)
        ->and($receipt['lineas'][1]['personas'])->toBe(['Ana', 'Luis'])->and($receipt['lineas'][2]['personas'])->toBe('todas')
        ->and(array_column($receipt['personas'], 'nombre'))->toBe(['Yo', 'Ana', 'Luis'])
        ->and(round(array_sum(array_column($receipt['personas'], 'parte')), 2))->toEqual(23.45)
        ->and($receipt['personas'][0]['es_yo'])->toBeTrue();

    $plain = flowtPosted($this->user, 'expense', 500, [$this->main->id => -500]);
    expect(mcpTool($this->read, 'get_receipt', ['movement_id' => $plain->id])->json('result.isError'))->toBeTrue();
});

it('presta entre huchas y cuadra el saldo real de una hucha', function () {
    $loan = flowtExtra($this->write, 'lend_between_huchas', ['hucha_id' => $this->subs->id, 'prestamista_hucha_id' => $this->main->id, 'importe' => 120, 'meses' => 4, 'operation_id' => 'prestamo-1']);
    expect($loan['hucha']['deuda_pendiente'])->toEqual(120)->and($loan['hucha']['deuda_con'])->toBe($this->main->id);
    flowtExtra($this->write, 'lend_between_huchas', ['hucha_id' => $this->subs->id, 'prestamista_hucha_id' => $this->main->id, 'importe' => 120, 'meses' => 4, 'operation_id' => 'prestamo-1']);
    $balances = app(WalletBalances::class)->forUser($this->user->id);
    expect($balances[$this->subs->id])->toBe(17000)->and($balances[$this->main->id])->toBe(83000);

    $reconciled = flowtExtra($this->write, 'reconcile_hucha', ['hucha_id' => $this->subs->id, 'saldo_real' => 162.3]);
    expect($reconciled['ajuste'])->toEqual(-7.7)->and($reconciled['hucha']['saldo_acumulado'])->toEqual(162.3)->and($reconciled['movement'])->not->toBeNull();
    expect(flowtExtra($this->write, 'reconcile_hucha', ['hucha_id' => $this->subs->id, 'saldo_real' => 162.3])['ajuste'])->toBe(0);
    $cash = flowtWallet($this->user, ['name' => 'Efectivo', 'wallet_type' => 'cash']);
    expect(mcpTool($this->write, 'reconcile_hucha', ['hucha_id' => $cash->id, 'saldo_real' => 1])->json('result.isError'))->toBeTrue();
});
