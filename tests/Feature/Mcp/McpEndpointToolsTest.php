<?php

use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Exercises\Models\Exercise;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Routines\Models\Routine;

uses(RefreshDatabase::class);

it('ofrece split_receipt a un token de lectura porque solo calcula', function () {
    $user = flowtUser();
    $read = mcpToken($user);
    $names = collect(mcpCall($read, 'tools/list')->json('result.tools'))->pluck('name');
    expect($names)->toContain('split_receipt', 'list_banks', 'get_receipt', 'get_settings')
        ->not->toContain('transfer_between_wallets', 'save_receipt', 'set_bank_balance');
    $split = mcpJson(mcpTool($read, 'split_receipt', [
        'total_minor' => 1000,
        'lines' => [['amount_minor' => 600, 'people' => [0]], ['amount_minor' => 400]],
        'people' => [['name' => 'Yo', 'is_me' => true], ['name' => 'Ana']],
    ]));
    expect(collect($split['data']['people'])->pluck('amount_minor')->all())->toBe([800, 200]);
});

it('traspasa entre carteras con una herramienta propia que fija el tipo', function () {
    $user = flowtUser();
    $from = flowtWallet($user, ['name' => 'Principal']);
    $to = flowtWallet($user, ['name' => 'Viajes']);
    $write = mcpToken($user, write: true);
    $result = mcpJson(mcpTool($write, 'transfer_between_wallets', [
        'from_wallet_id' => $from->id, 'to_wallet_id' => $to->id, 'amount_minor' => 2500, 'concept' => 'Ahorro', 'kind' => 'expense',
    ]));
    expect($result['data']['kind'])->toBe('transfer')
        ->and(Transaction::query()->where('user_id', $user->id)->sole()->kind)->toBe('transfer');
});

it('da de alta un banco, anota su saldo y lo lista con la estimación', function () {
    $user = flowtUser();
    $write = mcpToken($user, write: true);
    $bank = mcpJson(mcpTool($write, 'create_bank', ['name' => 'Mi banco']))['data'];
    mcpJson(mcpTool($write, 'set_bank_balance', ['bank' => $bank['id'], 'balance_minor' => 123456]));
    $list = mcpJson(mcpTool(mcpToken($user), 'list_banks'));
    expect(collect($list['data'])->pluck('name')->all())->toBe(['Mi banco'])
        ->and(FinancialAccount::query()->where('user_id', $user->id)->sole()->anchor_balance_minor)->toBe(123456);
    $other = flowtUser();
    expect(mcpTool(mcpToken($other, write: true), 'rename_bank', ['bank' => $bank['id'], 'name' => 'Robado'])->json('result.isError'))->toBeTrue();
});

it('guarda y consulta el ticket de un gasto', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user, ['name' => 'Principal']);
    $write = mcpToken($user, write: true);
    $expense = mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'expense', 'concept' => 'Cena', 'amount_minor' => 3000, 'wallet_id' => $wallet->id]))['data'];
    mcpJson(mcpTool($write, 'save_receipt', [
        'transaction' => $expense['id'], 'merchant' => 'Restaurante',
        'lines' => [['description' => 'Menú', 'quantity' => 2, 'amount_minor' => 3000]],
        'people' => [['name' => 'Yo', 'is_me' => true], ['name' => 'Ana']],
    ]));
    $receipt = mcpJson(mcpTool(mcpToken($user), 'get_receipt', ['transaction' => $expense['id']]));
    expect($receipt['data']['merchant'])->toBe('Restaurante');
});

it('crea rutinas, ejercicios propios y el plan semanal de Zenith', function () {
    $user = zenithUser();
    $write = mcpToken($user, 'zenith', true);
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $exercise = mcpJson(mcpTool($write, 'create_exercise', ['name' => 'Press en máquina', 'muscle_code' => 'chest', 'equipment_code' => 'machine'], 'zenith'))['data'];
    $routine = mcpJson(mcpTool($write, 'create_routine', [
        'name' => 'Empuje', 'slots' => [['options' => [$bench, $exercise['id']], 'sets' => [['set_type' => 'R', 'target_reps' => 8]]]],
    ], 'zenith'))['data'];
    expect(Routine::query()->where('user_id', $user->id)->count())->toBe(1);

    // El plan se envía como listas de 7 días y la herramienta lo convierte en el objeto que espera la API.
    $plan = mcpJson(mcpTool($write, 'update_weekly_plan', [
        'weeks_count' => 1, 'weeks' => [[null, $routine['id'], null, $routine['id'], null, null, null]],
    ], 'zenith'))['data'];
    expect($plan['weeks'][0]['1']['id'])->toBe($routine['id'])->and($plan['weeks'][0]['2'])->toBeNull();

    $template = mcpJson(mcpTool($write, 'save_plan_as_template', ['name' => 'Base'], 'zenith'))['data'];
    mcpJson(mcpTool($write, 'update_weekly_plan', ['weeks_count' => 1, 'weeks' => [[]]], 'zenith'));
    $applied = mcpJson(mcpTool($write, 'apply_plan_template', ['template' => $template['id']], 'zenith'))['data'];
    expect($applied['weeks'][0]['3']['id'])->toBe($routine['id'])
        ->and(TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'active')->count())->toBe(1);

    $archived = mcpJson(mcpTool($write, 'set_routine_active', ['routine' => $routine['id'], 'is_active' => false], 'zenith'))['data'];
    expect($archived['is_active'])->toBeFalse();
});
