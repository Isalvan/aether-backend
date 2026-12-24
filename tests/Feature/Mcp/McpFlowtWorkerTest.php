<?php

use Carbon\CarbonImmutable;
use Flowt\Reviews\Models\ReviewJob;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->user = flowtUser();
    $this->main = flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary']);
    flowtPosted($this->user, 'income', 100000, [$this->main->id => 100000], ['occurred_at' => now()->subDays(3)]);
    $this->write = mcpToken($this->user, write: true);
    $this->read = mcpToken($this->user);
});

/** Llama a la herramienta y falla con el texto del error si la herramienta lo devuelve. */
function workerCall(string $token, string $name, array $arguments = []): array
{
    $response = mcpTool($token, $name, $arguments);
    expect($response->json('error'))->toBeNull();
    if ($response->json('result.isError') === true) {
        throw new RuntimeException($name.': '.$response->json('result.content.0.text'));
    }

    return json_decode($response->json('result.content.0.text'), true);
}

it('publica exactamente las 46 herramientas del Worker con sus instrucciones', function () {
    $contracts = json_decode(file_get_contents(resource_path('mcp/flowt-worker-tools.json')), true);
    $init = mcpCall($this->write, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'pruebas', 'version' => '1']]);
    expect($init->json('result.instructions'))->toBe($contracts['instructions']);
    $tools = collect(mcpCall($this->write, 'tools/list')->json('result.tools'));
    expect($tools->pluck('name')->all())->toBe(array_column($contracts['tools'], 'name'));
    $first = collect($contracts['tools'])->firstWhere('name', 'create_movement');
    expect($tools->firstWhere('name', 'create_movement')['inputSchema'])->toEqual($first['inputSchema']);
    // Con un token de lectura solo aparecen las de lectura.
    $readNames = collect(mcpCall($this->read, 'tools/list')->json('result.tools'))->pluck('name');
    expect($readNames)->toContain('list_movements', 'get_overview')->not->toContain('create_movement', 'delete_movement');
});

it('crea, consulta, edita, convierte y borra movimientos en euros', function () {
    $created = workerCall($this->write, 'create_movement', ['tipo' => 'gasto', 'concepto' => 'Mercadona', 'importe' => 12.5, 'fecha_operacion' => '2026-11-19', 'categoria' => 'alimentacion', 'operation_id' => 'op-1']);
    $movement = $created['movement'];
    expect($movement['importe'])->toEqual(12.5)->and($movement['tipo'])->toBe('gasto')->and($movement['concepto'])->toBe('Mercadona');
    // Repetir con el mismo operation_id no crea otro.
    workerCall($this->write, 'create_movement', ['tipo' => 'gasto', 'concepto' => 'Mercadona', 'importe' => 12.5, 'fecha_operacion' => '2026-11-19', 'categoria' => 'alimentacion', 'operation_id' => 'op-1']);
    expect(Transaction::query()->where('kind', 'expense')->count())->toBe(1);
    expect(app(WalletBalances::class)->forUser($this->user->id)[$this->main->id])->toBe(98750);

    $list = workerCall($this->read, 'list_movements', ['start_date' => '2026-11-01', 'end_date' => '2026-12-01']);
    expect(collect($list['items'])->pluck('concepto'))->toContain('Mercadona');
    expect(workerCall($this->read, 'get_movement', ['movement_id' => $movement['id']])['movement']['id'])->toBe($movement['id']);
    // Como en el Worker, el contexto de revisión solo existe para movimientos con revisión programada.
    expect(mcpTool($this->read, 'get_movement_context', ['movement_id' => $movement['id']])->json('result.isError'))->toBeTrue();

    $updated = workerCall($this->write, 'update_movement', ['movement_id' => $movement['id'], 'name' => 'Mercadona Centro']);
    expect($updated['movement']['concepto'])->toBe('Mercadona Centro');
    expect(workerCall($this->write, 'set_renta', ['movement_id' => $movement['id'], 'renta' => 'donativo'])['renta_cuenta']['tipo'])->toBe('donativo');

    $converted = workerCall($this->write, 'convert_movement', ['movement_id' => $movement['id']]);
    expect($converted['movement']['tipo'])->toBe('ingreso');
    workerCall($this->write, 'delete_movement', ['movement_id' => $converted['movement']['id']]);
    expect(app(WalletBalances::class)->forUser($this->user->id)[$this->main->id])->toBe(100000);

    $summary = workerCall($this->read, 'summarize_movements', ['start_date' => '2026-11-01', 'end_date' => '2026-12-01', 'group_by' => 'month']);
    expect($summary['totals']['ingresos'])->toEqual(1000);
    workerCall($this->read, 'get_renta', ['year' => 2026]);
    $overview = workerCall($this->read, 'get_overview');
    expect($overview['total_balance'])->toEqual(1000);
});

it('gestiona huchas, traspasos, efectivo y compensaciones', function () {
    $travel = workerCall($this->write, 'create_hucha', ['nombre' => 'Viajes', 'tipo_aportacion' => 'porcentaje', 'valor_aportacion' => 10, 'objetivo' => 500]);
    expect($travel['nombre'])->toBe('Viajes');
    workerCall($this->write, 'update_hucha', ['hucha_id' => $travel['id'], 'nombre' => 'Viajes 2027', 'orden' => 0]);
    $moved = workerCall($this->write, 'transfer_between_huchas', ['from_hucha_id' => $this->main->id, 'to_hucha_id' => $travel['id'], 'importe' => 50]);
    expect($moved['hucha_changes'][$travel['id']])->toEqual(50);
    workerCall($this->write, 'create_cash_withdrawal', ['hucha_origen_id' => $this->main->id, 'importe' => 20, 'concepto' => 'Cajero', 'fecha_operacion' => '2026-11-20']);
    $huchas = workerCall($this->read, 'list_huchas')['items'];
    expect(collect($huchas)->pluck('nombre'))->toContain('Viajes 2027');

    $expense = workerCall($this->write, 'create_movement', ['tipo' => 'gasto', 'concepto' => 'Cena', 'importe' => 40, 'fecha_operacion' => '2026-11-18'])['movement'];
    $refund = workerCall($this->write, 'create_movement', ['tipo' => 'ingreso', 'concepto' => 'Bizum cena', 'importe' => 20, 'fecha_operacion' => '2026-11-19'])['movement'];
    workerCall($this->write, 'link_compensation', ['movement_id' => $refund['id'], 'allocations' => [['movement_id' => $expense['id'], 'importe' => 20]]]);
    workerCall($this->write, 'unlink_compensation', ['movement_id' => $refund['id']]);

    workerCall($this->write, 'archive_hucha', ['hucha_id' => $travel['id']]);
    workerCall($this->write, 'restore_hucha', ['hucha_id' => $travel['id']]);
    workerCall($this->read, 'get_finance_configuration');
    workerCall($this->read, 'list_categories');
    workerCall($this->write, 'create_category', ['label' => 'Mascotas', 'tipo' => 'gasto']);
    workerCall($this->write, 'set_category_hucha', ['category' => 'ocio', 'hucha_id' => $travel['id']]);
});

it('gestiona suscripciones y correos pendientes', function () {
    $subscription = workerCall($this->write, 'create_subscription', ['nombre' => 'Música', 'importe' => 9.99, 'dia_pago' => 5, 'frecuencia' => 'mensual', 'categoria' => 'musica', 'fecha_inicio' => '2026-01-05']);
    expect($subscription['importe'])->toEqual(9.99);
    workerCall($this->write, 'update_subscription', ['subscription_id' => $subscription['id'], 'importe' => 10.99]);
    expect(workerCall($this->read, 'list_subscriptions')['monthly_cost'])->toEqual(10.99);
    workerCall($this->write, 'cancel_subscription', ['subscription_id' => $subscription['id']]);
    workerCall($this->write, 'cancel_subscription', ['subscription_id' => $subscription['id'], 'undo' => true]);
    workerCall($this->write, 'delete_subscription', ['subscription_id' => $subscription['id']]);

    $email = mailRecord($this->user);
    $other = mailRecord($this->user, ['gmail_message_id' => 'otro']);
    expect(workerCall($this->read, 'list_pending_emails')['items'])->toHaveCount(2);
    workerCall($this->read, 'get_email', ['email_id' => $email->id]);
    $approved = workerCall($this->write, 'approve_pending_email', ['email_id' => $email->id, 'tipo' => 'gasto', 'concepto' => 'Comercio', 'importe' => 12.5, 'fecha_operacion' => '2026-11-20']);
    expect($approved['movement_ids'])->toHaveCount(1);
    workerCall($this->write, 'discard_pending_email', ['email_id' => $other->id]);
    workerCall($this->read, 'list_email_history');
});

it('expone la revisión programada', function () {
    workerCall($this->read, 'list_pending_reviews');
    workerCall($this->read, 'get_review_history');
    workerCall($this->read, 'list_review_questions');
    workerCall($this->read, 'search_related_movements', ['start_date' => '2026-11-01', 'end_date' => '2026-12-01']);
});

it('revisa un movimiento del banco con el contexto, la propuesta y el historial del Worker', function () {
    $expense = flowtPosted($this->user, 'expense', 2000, [$this->main->id => -2000], ['concept' => 'MERCADONA 123', 'source' => 'email']);
    ReviewJob::query()->create(['user_id' => $this->user->id, 'transaction_id' => $expense->id]);
    $pending = workerCall($this->read, 'list_pending_reviews');
    expect($pending['items'][0]['transaction']['id'])->toBe($expense->id);

    $context = workerCall($this->read, 'get_movement_context', ['movement_id' => $expense->id]);
    expect($context['movement']['importe'])->toEqual(20);
    $configuration = workerCall($this->read, 'get_finance_configuration');
    $proposal = ['expected_version' => $context['version'], 'configuration_revision' => $configuration['configuration']['revision'],
        'operation_id' => 'rev-1', 'reason' => 'Supermercado.', 'name' => 'Mercadona', 'category' => 'alimentacion',
        'evidence' => [['source' => 'movement', 'reference' => $expense->id, 'summary' => 'Concepto del banco']]];
    expect(workerCall($this->write, 'preview_review', ['movement_id' => $expense->id, 'proposal' => $proposal])['changes']['concept'])->toBe('Mercadona');
    $applied = workerCall($this->write, 'apply_review', ['movement_id' => $expense->id, 'proposal' => $proposal]);
    expect($expense->fresh()->concept)->toBe('Mercadona');
    expect(workerCall($this->read, 'get_review_history')['items'][0]['id'])->toBe($applied['review_id']);
    workerCall($this->write, 'revert_review', ['review_id' => $applied['review_id']]);
    expect($expense->fresh()->concept)->toBe('MERCADONA 123');
});

it('no deja colar otra ruta en un identificador para escribir con un token de lectura', function () {
    $expense = flowtPosted($this->user, 'expense', 2000, [$this->main->id => -2000], ['concept' => 'MERCADONA 123', 'source' => 'email']);
    $proposal = ['expected_version' => 1, 'configuration_revision' => 0, 'operation_id' => 'rev-x', 'reason' => 'x',
        'name' => 'Cambiado', 'evidence' => [['source' => 'movement', 'reference' => $expense->id, 'summary' => 'x']]];
    foreach ([$expense->id.'/void?x=', $expense->id.'/review?x=', $expense->id.'#', '../transactions/'.$expense->id, 'no-es-un-uuid'] as $movementId) {
        $response = mcpTool($this->read, 'preview_review', ['movement_id' => $movementId, 'proposal' => $proposal]);
        expect($response->json('result.isError'))->toBeTrue()
            ->and($response->json('result.content.0.text'))->toContain('Identificador no válido');
    }
    $fresh = $expense->fresh();
    expect($fresh->concept)->toBe('MERCADONA 123')->and($fresh->status)->not->toBe('voided');
});

it('sigue aceptando los ids de movimiento con sufijo :out o :in', function () {
    $expense = flowtPosted($this->user, 'expense', 2000, [$this->main->id => -2000], ['concept' => 'MERCADONA 123', 'source' => 'email']);
    ReviewJob::query()->create(['user_id' => $this->user->id, 'transaction_id' => $expense->id]);
    expect(workerCall($this->read, 'get_movement_context', ['movement_id' => strtoupper($expense->id).':out'])['movement']['importe'])->toEqual(20);
});
