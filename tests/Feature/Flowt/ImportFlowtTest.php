<?php

use Carbon\CarbonImmutable;
use Flowt\Categories\Models\Category;
use Flowt\Imports\Collections\SubscriptionImporter;
use Flowt\Imports\Commands\ImportFlowtCommand;
use Flowt\Imports\ExportReader;
use Flowt\Imports\ImportFlowt;
use Flowt\Imports\Models\MigrationIdMapping;
use Flowt\Imports\Models\MigrationRun;
use Flowt\Reviews\Models\CategoryWallet;
use Flowt\Settings\Models\FlowtSettings;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Transactions\Models\TransactionDismissal;
use Flowt\Transactions\TransactionCompensations;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\Models\WalletExtraApplication;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

function importFixture(): array
{
    $wallet = fn (string $id, array $data = []): array => ['id' => $id, 'nombre' => 'Prueba '.$id,
        'saldo_acumulado' => 0, 'tipo_aportacion' => 'flat', 'valor_aportacion' => 0, 'deuda_pendiente' => 0, ...$data];
    $movement = fn (string $id, array $data): array => ['id' => $id, 'concepto' => 'Concepto sintético '.$id,
        'importe' => 10, 'fecha_operacion' => '2026-10-01T12:00:00.000Z', ...$data];

    return ['format' => 'flowt-firestore-export', 'version' => 1, 'owner_uid' => 'synthetic-owner',
        'exported_at' => '2026-10-13T17:00:00.000Z', 'collections' => [
            'huchas' => [
                $wallet('primary', ['es_principal' => true, 'orden' => 0, 'saldo_acumulado' => 30]),
                $wallet('subscriptions', ['es_suscripciones' => true, 'orden' => 1]),
                $wallet('cash', ['es_metalico' => true, 'orden' => 2, 'saldo_acumulado' => 20]),
                $wallet('internal', ['es_interno' => true, 'activa' => false, 'orden' => 3, 'saldo_acumulado' => -2]),
                $wallet('percentage', ['tipo_aportacion' => 'porcentaje', 'valor_aportacion' => 12.345, 'orden' => 4]),
                $wallet('remainder', ['tipo_aportacion' => 'resto', 'orden' => 5, 'saldo_acumulado' => 65,
                    'deuda_pendiente' => 5, 'deuda_con' => 'primary', 'extra_importe' => 2, 'extra_meses' => [10],
                    'subsanar_con' => 'primary', 'subsanar_hasta' => 10, 'objetivo' => 100, 'tope_objetivo' => true, 'deuda_cuota' => 2.5]),
            ],
            'categorias' => [['id' => 'custom_'.str_repeat('a', 64), 'label' => 'Prueba propia', 'tipo' => 'gasto']],
            'bancos' => [['id' => 'bank', 'nombre' => 'Banco sintético']],
            'settings' => ['divisa' => 'EUR', 'inicio_periodo' => 'nomina', 'horas_semanales' => 40,
                'umbral_compra_pequena' => 12.345, 'cifra_destacada' => 'balance', 'pin' => 'incompatible-synthetic'],
            'suscripciones' => [['id' => 'subscription', 'nombre' => 'Servicio sintético', 'importe' => 10,
                'mi_parte' => 5, 'frecuencia' => 'mensual', 'created_at' => '2026-01-03T12:00:00Z',
                'categoria' => 'software', 'color' => '#123abc', 'hucha_id' => 'subscriptions', 'cancel_at' => '2030-01-01']],
            'movimientos' => [
                $movement('allocation', ['tipo' => 'ingreso', 'importe' => 100, 'reparto_aplicado' => [
                    'saldos' => ['primary' => 40, 'remainder' => 60],
                    'deudas' => ['remainder' => ['importe' => 10, 'con' => 'primary']], 'extras' => ['remainder' => '2026-10']]]),
                $movement('cash-income', ['tipo' => 'ingreso', 'importe' => 20, 'hucha_id' => 'cash',
                    'banco' => 'Banco sintético', 'original_concept' => 'Original sintético',
                    'compensaciones_destinos' => [['gasto_id' => 'expense', 'importe' => 6]]]),
                $movement('fallback-income', ['tipo' => 'ingreso', 'compensa_movimiento_id' => 'expense']),
                $movement('expense', ['tipo' => 'gasto', 'importe' => 15, 'hucha_id' => 'primary',
                    'compensado_por_detalles' => [['ingreso_id' => 'cash-income', 'importe' => 5]],
                    'compensado_por' => ['fallback-income']]),
                $movement('archived-expense', ['tipo' => 'gasto', 'importe' => 2, 'hucha_id' => 'internal', 'categoria' => 'custom_'.str_repeat('a', 64)]),
                $movement('transfer-out', ['tipo' => 'gasto', 'importe' => 5, 'hucha_id' => 'remainder', 'transfer_id' => 'pair']),
                $movement('transfer-in', ['tipo' => 'ingreso', 'importe' => 5, 'hucha_id' => 'primary', 'transfer_id' => 'pair']),
            ],
        ]];
}

function importFile(array $export): string
{
    $directory = base_path('storage/framework/testing');
    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }
    $path = $directory.'/import-'.Str::uuid().'.json';
    file_put_contents($path, json_encode($export, JSON_THROW_ON_ERROR));

    return $path;
}

function importedId(string $userId, string $collection, string $sourceId): string
{
    return MigrationIdMapping::query()->where('user_id', $userId)->where('source', 'flowt_firestore')
        ->where('source_entity', $collection)->where('source_id', $sourceId)->firstOrFail()->getAttribute('target_id');
}

function importSnapshot(): array
{
    $tables = ['flowt_wallets', 'flowt_categories', 'flowt_subscriptions', 'flowt_user_settings', 'flowt_financial_accounts',
        'flowt_transactions', 'flowt_transaction_entries', 'flowt_wallet_debt_entries', 'flowt_wallet_extra_applications',
        'flowt_transaction_compensations', 'migration_id_mappings', 'migration_runs', 'audit_entries'];
    $result = [];
    foreach ($tables as $table) {
        $result[$table] = DB::table($table)->count();
    }

    return $result;
}

beforeEach(function () {
    $this->paths = [];
    $this->travelTo(CarbonImmutable::parse('2026-10-13T18:00:00Z'));
    $this->app->make(Kernel::class)->registerCommand($this->app->make(ImportFlowtCommand::class));
});

afterEach(function () {
    $this->travelBack();
    foreach ($this->paths as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

it('importa el conjunto completo con saldos, deuda, extras y compensaciones exactos', function () {
    $user = flowtUser();
    $this->paths[] = $file = importFile(importFixture());
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    expect($report->hasDifferences())->toBeFalse();
    expect($report->totals['source']['income']['EUR']['amount_minor'])->toBe(13500)
        ->and($report->totals['destination']['income']['EUR']['amount_minor'])->toBe(13000)
        ->and($report->totals['destination']['transfer']['EUR']['count'])->toBe(1);
    foreach (['primary' => 3000, 'cash' => 2000, 'remainder' => 6500, 'subscriptions' => 0, 'internal' => -200, 'percentage' => 0] as $id => $amount) {
        expect(app(WalletBalances::class)->forWallet($user->id, importedId($user->id, 'huchas', $id)))->toBe($amount);
    }
    $debts = app(WalletDebts::class)->forUser($user->id);
    expect($debts[importedId($user->id, 'huchas', 'remainder')]['outstanding_minor'])->toBe(500)
        ->and($debts[importedId($user->id, 'huchas', 'remainder')]['lender_wallet_id'])->toBe(importedId($user->id, 'huchas', 'primary'))
        ->and(Wallet::query()->findOrFail(importedId($user->id, 'huchas', 'remainder'))->debt_installment_minor)->toBe(250)
        ->and(Wallet::query()->findOrFail(importedId($user->id, 'huchas', 'primary'))->debt_installment_minor)->toBeNull();
    expect(WalletExtraApplication::query()->count())->toBe(1)
        ->and(importedId($user->id, 'movimientos', 'transfer-in'))->toBe(importedId($user->id, 'movimientos', 'transfer-out'));
    $expense = Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'expense'));
    $compensations = app(TransactionCompensations::class)->forTransactions($user->id, [$expense]);
    expect($compensations[$expense->id]['compensated_minor'])->toBe(1500)
        ->and(TransactionCompensation::query()->count())->toBe(2);
    $subscription = Subscription::query()->firstOrFail();
    expect($subscription->user_amount_minor)->toBe(500)->and($subscription->start_date->format('Y-m-d'))->toBe('2026-01-03')
        ->and($subscription->cancel_effective_date->format('Y-m-d'))->toBe('2030-01-01');
    expect(Wallet::query()->findOrFail(importedId($user->id, 'huchas', 'subscriptions'))->fixed_allocation_minor)->toBe(500);
    expect(FlowtSettings::forUser($user->id)->period_start)->toBe('payroll')
        ->and(FlowtSettings::forUser($user->id)->privacy_pin_hash)->toBeNull();
    $cashIncome = Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'cash-income'));
    expect($cashIncome->getAttribute('original_concept'))->toBe('Original sintético')->and($cashIncome->getAttribute('financial_account_id'))->not->toBeNull();
    expect(MigrationRun::query()->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'flowt.import.completed')->value('actor_type'))->toBe('system');
    $summary = json_encode(MigrationRun::query()->firstOrFail()->getAttribute('summary'), JSON_THROW_ON_ERROR);
    expect($summary)->not->toContain('Prueba primary', 'synthetic-owner', 'Concepto sintético', 'incompatible-synthetic');
});

it('no cambia filas ni ids al repetir la exportación incluso con claves reordenadas', function () {
    $user = flowtUser();
    $export = importFixture();
    $this->paths[] = $file = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $attributes = [];
    foreach ([Wallet::class, Category::class, Subscription::class, Transaction::class, TransactionCompensation::class, MigrationIdMapping::class] as $model) {
        $attributes[$model] = $model::query()->get()->mapWithKeys(fn ($row): array => [$row->getKey() => $row->fresh()->getAttributes()])->all();
    }
    $export['collections']['movimientos'][0]['reparto_aplicado']['saldos'] = ['remainder' => 60, 'primary' => 40];
    foreach ($export['collections']['movimientos'] as &$document) {
        $document['updated_at'] = '2026-10-14T12:00:00Z';
    }
    unset($document);
    $this->travelTo(CarbonImmutable::parse('2026-10-14T18:00:00Z'));
    $this->paths[] = $file2 = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file2));
    expect($report->collections['movimientos']['unchanged'])->toBe(7)
        ->and($report->collections['huchas']['unchanged'])->toBe(6)
        ->and($report->collections['movimientos']['created'])->toBe(0)
        ->and($report->collections['movimientos']['reposted'])->toBe(0);
    foreach ($attributes as $model => $before) {
        expect($model::query()->get()->mapWithKeys(fn ($row): array => [$row->getKey() => $row->fresh()->getAttributes()])->all())->toEqual($before);
    }
});

it('crea, edita, sustituye y comunica la desaparición sin duplicar', function (bool $prune) {
    $user = flowtUser();
    $export = importFixture();
    $export['collections']['movimientos'] = array_slice($export['collections']['movimientos'], 0, 4);
    $this->paths[] = $file = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $descriptiveId = importedId($user->id, 'movimientos', 'cash-income');
    $financialId = importedId($user->id, 'movimientos', 'allocation');
    $missingId = importedId($user->id, 'movimientos', 'fallback-income');
    $export['collections']['movimientos'][0]['importe'] = 101;
    $export['collections']['movimientos'][1]['concepto'] = 'Concepto cambiado sintético';
    array_splice($export['collections']['movimientos'], 2, 1);
    $export['collections']['movimientos'][] = ['id' => 'new', 'tipo' => 'ingreso', 'importe' => 3,
        'concepto' => 'Nuevo sintético', 'hucha_id' => 'cash', 'created_at' => '2026-10-12T12:00:00Z'];
    $this->paths[] = $file2 = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file2), prune: $prune);
    expect($report->collections['movimientos']['created'])->toBe(1)
        ->and($report->collections['movimientos']['updated'])->toBe(1)
        ->and($report->collections['movimientos']['reposted'])->toBe(1)
        ->and($report->incidents['documento_desaparecido_movimientos']['count'])->toBe(1)
        ->and(importedId($user->id, 'movimientos', 'cash-income'))->toBe($descriptiveId)
        ->and(Transaction::query()->findOrFail($descriptiveId)->concept)->toBe('Concepto cambiado sintético')
        ->and(importedId($user->id, 'movimientos', 'allocation'))->not->toBe($financialId)
        ->and(Transaction::query()->findOrFail($financialId)->status)->toBe('voided')
        ->and(Transaction::query()->findOrFail($missingId)->status)->toBe($prune ? 'voided' : 'posted');
})->with([false, true]);

it('revierte todas las tablas en simulación y devuelve el mismo informe', function () {
    $user = flowtUser();
    $this->paths[] = $file = importFile(importFixture());
    $before = importSnapshot();
    $dry = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file), dryRun: true);
    expect(importSnapshot())->toEqual($before);
    $real = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    expect($dry->toArray())->toEqual($real->toArray());
});

it('revierte el trabajo anterior a un fallo intermedio real', function () {
    $user = flowtUser();
    $this->paths[] = $file = importFile(importFixture());
    $before = importSnapshot();
    $failure = Mockery::mock(SubscriptionImporter::class);
    $failure->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo sintético'));
    app()->instance(SubscriptionImporter::class, $failure);
    expect(fn () => app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file)))->toThrow(RuntimeException::class);
    expect(importSnapshot())->toEqual($before);
});

it('informa diferencias con salida dos y ajusta una vez por cartera con salida cero', function (int $target) {
    $user = flowtUser();
    $export = importFixture();
    $export['collections']['huchas'][0]['saldo_acumulado'] = $target;
    $this->paths[] = $file = importFile($export);
    $this->artisan('flowt:import', ['file' => $file, '--user' => $user->email])->assertExitCode(2);
    $this->artisan('flowt:import', ['file' => $file, '--user' => $user->email, '--adjust' => true])->assertExitCode(0);
    expect(Transaction::query()->where('concept', 'Ajuste de conciliación de la importación')->count())->toBe(1)
        ->and(app(WalletBalances::class)->forWallet($user->id, importedId($user->id, 'huchas', 'primary')))->toBe($target * 100);
    $this->artisan('flowt:import', ['file' => $file, '--user' => $user->email, '--adjust' => true])->assertExitCode(0);
    expect(Transaction::query()->where('concept', 'Ajuste de conciliación de la importación')->count())->toBe(1);
})->with([31, 29]);

it('aísla dos cuentas aunque compartan identificadores de origen', function () {
    $first = flowtUser();
    $second = flowtUser();
    $this->paths[] = $file = importFile(importFixture());
    app(ImportFlowt::class)->execute($first, app(ExportReader::class)->read($file));
    $before = Transaction::query()->where('user_id', $first->id)->get()->mapWithKeys(fn ($row): array => [$row->id => $row->fresh()->getAttributes()])->all();
    app(ImportFlowt::class)->execute($second, app(ExportReader::class)->read($file));
    expect(importedId($first->id, 'huchas', 'primary'))->not->toBe(importedId($second->id, 'huchas', 'primary'))
        ->and(Transaction::query()->where('user_id', $first->id)->get()->mapWithKeys(fn ($row): array => [$row->id => $row->fresh()->getAttributes()])->all())->toEqual($before);
});

it('registra incidencias de transformación y sigue con los documentos válidos', function (string $case, string $expected) {
    $user = flowtUser();
    $export = importFixture();
    $collections = &$export['collections'];
    switch ($case) {
        case 'several-marks':
            $collections['huchas'][0]['es_metalico'] = true;
            break;
        case 'duplicate-primary':
            $collections['huchas'][] = ['id' => 'duplicate', 'nombre' => 'Duplicada sintética', 'orden' => 9,
                'tipo_aportacion' => 'resto', 'es_principal' => true, 'saldo_acumulado' => 0];
            break;
        case 'duplicate-subscriptions':
            $collections['huchas'][] = ['id' => 'duplicate', 'nombre' => 'Duplicada sintética', 'orden' => 9,
                'tipo_aportacion' => 'resto', 'es_suscripciones' => true, 'saldo_acumulado' => 0];
            break;
        case 'unknown-allocation':
            $collections['huchas'][2]['tipo_aportacion'] = 'unknown';
            break;
        case 'orphan-transfer':
            $collections['movimientos'][5]['transfer_id'] = 'different-pair';
            break;
        case 'large-transfer-group':
            $collections['movimientos'][] = [...$collections['movimientos'][6], 'id' => 'third-transfer'];
            break;
        case 'unequal-transfer':
            $collections['movimientos'][5]['importe'] = 6;
            break;
        case 'missing-transfer-wallet':
            unset($collections['movimientos'][5]['hucha_id']);
            break;
        case 'distribution-difference':
            $collections['movimientos'][0]['reparto_aplicado']['saldos']['remainder'] = 50;
            break;
        case 'over-distribution':
            $collections['movimientos'][0]['reparto_aplicado']['saldos']['primary'] = 110;
            break;
        case 'expense-fallback':
            unset($collections['movimientos'][3]['hucha_id']);
            break;
        case 'missing-wallet':
            $collections['movimientos'][4]['hucha_id'] = 'missing';
            break;
        case 'missing-allocation-wallet':
            $collections['movimientos'][0]['reparto_aplicado']['saldos']['missing'] = 1;
            break;
        case 'zero':
            $collections['movimientos'][4]['importe'] = 0;
            break;
        case 'negative':
            $collections['movimientos'][4]['importe'] = -1;
            break;
        case 'date':
            unset($collections['movimientos'][4]['fecha_operacion']);
            break;
        case 'category':
            $collections['movimientos'][4]['categoria'] = 'unknown';
            break;
        case 'debt':
            $collections['huchas'][5]['deuda_con'] = 'missing';
            break;
        case 'extra':
            $collections['movimientos'][0]['reparto_aplicado']['extras']['remainder'] = '2026-13';
            break;
        case 'extra-marker':
            $collections['huchas'][5]['extra_ultimo'] = '2026-10';
            break;
        case 'top-up':
            $collections['huchas'][5]['subsanar_con'] = 'missing';
            break;
        case 'compensation-missing':
            $collections['movimientos'][1]['compensaciones_destinos'][] = ['gasto_id' => 'missing', 'importe' => 1];
            break;
        case 'compensation-cap':
            $collections['movimientos'][1]['compensaciones_destinos'][0]['importe'] = 100;
            $collections['movimientos'][3]['compensado_por_detalles'][0]['importe'] = 100;
            break;
        case 'subscription-color':
            $collections['suscripciones'][0]['color'] = '#NOPE';
            break;
        case 'subscription-category':
            $collections['suscripciones'][0]['categoria'] = 'unknown';
            break;
        case 'period':
            $collections['settings']['inicio_periodo'] = 29;
            break;
    }
    unset($collections);
    $this->paths[] = $file = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    expect($report->incidents)->toHaveKey($expected)
        ->and($report->incidents[$expected]['count'])->toBeGreaterThan(0)
        ->and(MigrationRun::query()->count())->toBe(1);
    foreach (app(TransactionCompensations::class)->forTransactions($user->id, Transaction::query()->where('user_id', $user->id)->get()) as $row) {
        expect($row['available_minor'])->toBeGreaterThanOrEqual(0);
    }
})->with([
    ['several-marks', 'cartera_varias_marcas'], ['duplicate-primary', 'cartera_unica_duplicada'],
    ['duplicate-subscriptions', 'cartera_unica_duplicada'], ['unknown-allocation', 'aportacion_desconocida'],
    ['orphan-transfer', 'transferencia_incompleta_o_inconsistente'], ['large-transfer-group', 'transferencia_incompleta_o_inconsistente'],
    ['unequal-transfer', 'transferencia_incompleta_o_inconsistente'], ['missing-transfer-wallet', 'transferencia_incompleta_o_inconsistente'],
    ['distribution-difference', 'reparto_no_cuadra'], ['over-distribution', 'reparto_no_cuadra'],
    ['expense-fallback', 'gasto_sin_hucha'], ['missing-wallet', 'hucha_referenciada_inexistente'],
    ['missing-allocation-wallet', 'hucha_referenciada_inexistente'], ['zero', 'importe_no_positivo'], ['negative', 'importe_no_positivo'],
    ['date', 'fecha_ausente_o_invalida'], ['category', 'categoria_desconocida_o_incompatible'],
    ['debt', 'hucha_referenciada_inexistente'], ['extra', 'extra_mes_invalido'], ['extra-marker', 'extra_ultimo_solo_referencia'],
    ['top-up', 'subsanar_hucha_invalida'], ['compensation-missing', 'compensacion_movimiento_no_importado'],
    ['compensation-cap', 'compensacion_recortada'], ['subscription-color', 'color_suscripcion_invalido'],
    ['subscription-category', 'categoria_suscripcion_desconocida'], ['period', 'inicio_periodo_invalido'],
]);

it('ignora y cuenta documentos de otro propietario en todas las colecciones', function () {
    $user = flowtUser();
    $export = importFixture();
    foreach (['huchas', 'movimientos', 'categorias', 'bancos', 'suscripciones'] as $collection) {
        $export['collections'][$collection][] = [...$export['collections'][$collection][0], 'id' => 'foreign', 'id_propietario' => 'another-synthetic-owner'];
    }
    $export['collections']['settings']['id_propietario'] = 'another-synthetic-owner';
    $this->paths[] = $file = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    expect($report->incidents['otro_propietario']['count'])->toBe(6);
    foreach (['huchas', 'movimientos', 'categorias', 'bancos', 'suscripciones', 'settings'] as $collection) {
        expect($report->collections[$collection]['skipped'])->toBe(1);
    }
    expect(MigrationIdMapping::query()->where('source_id', 'foreign')->count())->toBe(0);
});

it('rechaza ficheros inválidos sin escribir ninguna tabla', function (string $case) {
    $user = flowtUser();
    $export = importFixture();
    if ($case === 'format') {
        $export['format'] = 'unknown';
    } elseif ($case === 'version') {
        $export['version'] = 2;
    } elseif ($case === 'duplicate-id') {
        $export['collections']['huchas'][] = $export['collections']['huchas'][0];
    } elseif ($case === 'collection') {
        unset($export['collections']['huchas']);
    }
    $this->paths[] = $file = importFile($export);
    if ($case === 'json') {
        file_put_contents($file, '{invalid');
    }
    $before = importSnapshot();
    $this->artisan('flowt:import', ['file' => $file, '--user' => $user->email])->assertExitCode(1);
    expect(importSnapshot())->toEqual($before);
})->with(['json', 'format', 'version', 'duplicate-id', 'collection']);

it('exige una cuenta existente activa y con disponibilidad de Flowt', function (string $case) {
    $this->paths[] = $file = importFile(importFixture());
    $email = match ($case) {
        'missing' => null,
        'unknown' => 'unknown-synthetic@example.test',
        'inactive' => flowtUser(['status' => 'disabled'])->email,
        default => userWithoutFlowt()->email,
    };
    $before = importSnapshot();
    $parameters = ['file' => $file];
    if ($email !== null) {
        $parameters['--user'] = $email;
    }
    $this->artisan('flowt:import', $parameters)->assertExitCode(1);
    expect(importSnapshot())->toEqual($before);
})->with(['missing', 'unknown', 'inactive', 'unavailable']);

it('guarda el informe JSON sin conceptos ni importes individuales', function () {
    $user = flowtUser();
    $this->paths[] = $file = importFile(importFixture());
    $this->paths[] = $reportFile = dirname($file).'/report-'.Str::uuid().'.json';
    $this->artisan('flowt:import', ['file' => $file, '--user' => $user->email, '--report' => $reportFile, '--dry-run' => true])->assertExitCode(0);
    $contents = file_get_contents($reportFile);
    expect($contents)->not->toContain('Concepto sintético', 'Original sintético', $user->email, 'incompatible-synthetic');
    $report = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    expect($report)->toHaveKeys(['collections', 'reconciliation', 'incidents', 'totals'])
        ->and($report['reconciliation'][0]['difference_minor'])->toBe(0)
        ->and(MigrationRun::query()->count())->toBe(0);
});

it('archiva y elimina lógicamente con prune y restaura los mismos ids al reaparecer', function () {
    $user = flowtUser();
    $original = importFixture();
    $this->paths[] = $file = importFile($original);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $walletId = importedId($user->id, 'huchas', 'percentage');
    $categoryId = importedId($user->id, 'categorias', 'custom_'.str_repeat('a', 64));
    $subscriptionId = importedId($user->id, 'suscripciones', 'subscription');
    $partial = $original;
    array_splice($partial['collections']['huchas'], 4, 1);
    $partial['collections']['categorias'] = [];
    $partial['collections']['suscripciones'] = [];
    $this->paths[] = $partialFile = importFile($partial);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($partialFile), prune: true);
    expect(Wallet::query()->findOrFail($walletId)->is_active)->toBeFalse()
        ->and(Category::withTrashed()->findOrFail($categoryId)->trashed())->toBeTrue()
        ->and(Subscription::withTrashed()->findOrFail($subscriptionId)->trashed())->toBeTrue();
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    expect(importedId($user->id, 'huchas', 'percentage'))->toBe($walletId)
        ->and(Wallet::query()->findOrFail($walletId)->is_active)->toBeTrue()
        ->and(Category::query()->findOrFail($categoryId)->trashed())->toBeFalse()
        ->and(Subscription::query()->findOrFail($subscriptionId)->trashed())->toBeFalse();
});

it('actualiza carteras categorías suscripciones y ajustes conservando ids', function () {
    $user = flowtUser();
    $export = importFixture();
    $this->paths[] = $file = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $walletId = importedId($user->id, 'huchas', 'cash');
    $categoryId = importedId($user->id, 'categorias', 'custom_'.str_repeat('a', 64));
    $subscriptionId = importedId($user->id, 'suscripciones', 'subscription');
    $export['collections']['huchas'][2]['nombre'] = 'Metálico sintético cambiado';
    $export['collections']['categorias'][0]['label'] = 'Etiqueta sintética cambiada';
    $export['collections']['suscripciones'][0]['mi_parte'] = 7;
    $export['collections']['settings']['inicio_periodo'] = 15;
    $this->paths[] = $changed = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($changed));
    foreach (['huchas', 'categorias', 'suscripciones', 'settings'] as $collection) {
        expect($report->collections[$collection]['updated'])->toBe(1);
    }
    expect(Wallet::query()->findOrFail($walletId)->name)->toBe('Metálico sintético cambiado')
        ->and(Category::query()->findOrFail($categoryId)->label)->toBe('Etiqueta sintética cambiada')
        ->and(Subscription::query()->findOrFail($subscriptionId)->user_amount_minor)->toBe(700)
        ->and(FlowtSettings::forUser($user->id)->period_start)->toBe('15')
        ->and(Wallet::query()->findOrFail(importedId($user->id, 'huchas', 'subscriptions'))->fixed_allocation_minor)->toBe(700);
});

it('rechaza sobrescribir la propia exportación con report y no importa', function () {
    $user = flowtUser();
    $this->paths[] = $file = importFile(importFixture());
    $before = importSnapshot();
    $contents = file_get_contents($file);
    $this->artisan('flowt:import', ['file' => $file, '--user' => $user->email, '--report' => $file])->assertExitCode(1);
    expect(importSnapshot())->toEqual($before)->and(file_get_contents($file))->toBe($contents);
});

it('revierte la importación si falla la escritura del informe antes de confirmar', function () {
    $user = flowtUser();
    $this->paths[] = $file = importFile(importFixture());
    $before = importSnapshot();
    expect(fn () => app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file), writeReport: function (): void {
        throw new RuntimeException('Fallo sintético de informe');
    }))->toThrow(RuntimeException::class);
    expect(importSnapshot())->toEqual($before);
});

it('sustituye un movimiento si cambia la precisión de origen aunque redondee a los mismos céntimos', function () {
    $user = flowtUser();
    $export = importFixture();
    $export['collections']['movimientos'][4]['importe'] = 2.001;
    $this->paths[] = $file = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $old = importedId($user->id, 'movimientos', 'archived-expense');
    $export['collections']['movimientos'][4]['importe'] = 2.002;
    $this->paths[] = $changed = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($changed));
    expect($report->collections['movimientos']['reposted'])->toBe(1)
        ->and(Transaction::query()->findOrFail($old)->status)->toBe('voided')
        ->and(importedId($user->id, 'movimientos', 'archived-expense'))->not->toBe($old);
});

it('conserva la asignación histórica de un ingreso sin reparto al archivar la cartera de resto', function () {
    $user = flowtUser();
    $export = importFixture();
    $this->paths[] = $file = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $id = importedId($user->id, 'movimientos', 'fallback-income');
    $before = Transaction::query()->findOrFail($id)->fresh()->getAttributes();
    $export['collections']['huchas'][5]['activa'] = false;
    $this->paths[] = $changed = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($changed));
    expect(importedId($user->id, 'movimientos', 'fallback-income'))->toBe($id)
        ->and(Transaction::query()->findOrFail($id)->fresh()->getAttributes())->toEqual($before)
        ->and(Transaction::query()->findOrFail($id)->entries()->firstOrFail()->wallet_id)->toBe(importedId($user->id, 'huchas', 'remainder'));
});

it('informa un saldo ausente en lugar de suponer cero y ajustar, y lee la deuda ausente como cero', function () {
    $user = flowtUser();
    $export = importFixture();
    unset($export['collections']['huchas'][2]['saldo_acumulado'], $export['collections']['huchas'][2]['deuda_pendiente']);
    $this->paths[] = $file = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file), adjust: true);
    $row = collect($report->reconciliation)->firstWhere('source_id', 'cash');
    expect($row['source_balance_minor'])->toBeNull()->and($row['source_debt_minor'])->toBe(0)
        ->and($report->hasDifferences())->toBeTrue()
        ->and(Transaction::query()->where('concept', 'Ajuste de conciliación de la importación')->count())->toBe(0);
});

it('devuelve salida dos si se omite un movimiento aunque el ajuste cuadre los saldos', function () {
    $user = flowtUser();
    $own = ['id_propietario' => 'synthetic-owner'];
    $export = ['format' => 'flowt-firestore-export', 'version' => 1, 'owner_uid' => 'synthetic-owner', 'exported_at' => '2026-10-13T17:00:00.000Z',
        'collections' => ['categorias' => [], 'bancos' => [], 'suscripciones' => [], 'settings' => ['divisa' => 'EUR'],
            'huchas' => [[...$own, 'id' => 'w', 'nombre' => 'Prueba', 'saldo_acumulado' => -150, 'tipo_aportacion' => 'resto', 'es_principal' => true, 'orden' => 0]],
            'movimientos' => [
                [...$own, 'id' => 'ok', 'tipo' => 'gasto', 'concepto' => 'Sintético', 'importe' => 100, 'fecha_operacion' => '2026-10-01T12:00:00.000Z', 'hucha_id' => 'w'],
                [...$own, 'id' => 'bad', 'tipo' => 'gasto', 'concepto' => 'Sintético', 'importe' => 50, 'fecha_operacion' => 'no-es-fecha', 'hucha_id' => 'w'],
            ]]];
    $this->paths[] = $file = importFile($export);

    $this->artisan('flowt:import', ['file' => $file, '--user' => $user->email, '--adjust' => true])->assertExitCode(2);

    expect(app(WalletBalances::class)->forWallet($user->id, importedId($user->id, 'huchas', 'w')))->toBe(-15000)
        ->and(Transaction::query()->where('user_id', $user->id)->where('kind', 'expense')->count())->toBe(1);
});

it('con prune retira una compensación desaparecida antes de repartir y no necesita una segunda ejecución', function () {
    $user = flowtUser();
    $own = ['id_propietario' => 'synthetic-owner'];
    $movement = fn (string $id, string $type, array $data = []): array => [...$own, 'id' => $id, 'tipo' => $type, 'concepto' => 'Sintético',
        'importe' => 100, 'fecha_operacion' => '2026-10-01T12:00:00.000Z', 'hucha_id' => 'w', ...$data];
    $export = fn (string $expense): array => ['format' => 'flowt-firestore-export', 'version' => 1, 'owner_uid' => 'synthetic-owner',
        'exported_at' => '2026-10-13T17:00:00.000Z',
        'collections' => ['categorias' => [], 'bancos' => [], 'suscripciones' => [], 'settings' => ['divisa' => 'EUR'],
            'huchas' => [[...$own, 'id' => 'w', 'nombre' => 'Prueba', 'saldo_acumulado' => -100, 'tipo_aportacion' => 'resto', 'es_principal' => true, 'orden' => 0]],
            'movimientos' => [
                $movement('income', 'ingreso', ['compensaciones_destinos' => [['gasto_id' => $expense, 'importe' => 100]]]),
                $movement('a', 'gasto'), $movement('b', 'gasto'),
            ]]];
    $links = fn (): array => TransactionCompensation::query()->where('user_id', $user->id)->get()
        ->map(fn (TransactionCompensation $link): array => [$link->expense_transaction_id, $link->amount_minor])->all();

    $this->paths[] = $first = importFile($export('a'));
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($first));
    expect($links())->toBe([[importedId($user->id, 'movimientos', 'a'), 10000]]);

    $this->paths[] = $second = importFile($export('b'));
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($second), prune: true);
    $after = $links();
    expect($after)->toBe([[importedId($user->id, 'movimientos', 'b'), 10000]]);

    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($second), prune: true);
    expect($links())->toBe($after);
});

it('importa anclas y desfases exactos y enlaza los movimientos al banco por nombre', function () {
    $user = flowtUser();
    $export = importFixture();
    $export['collections']['bancos'][0] += ['ancla_saldo' => 123.45, 'ancla_fecha' => '2026-10-01T12:00:00.654321Z', 'ultimo_desfase' => -2.35];
    $export['collections']['bancos'][] = ['id' => 'custom_synthetic', 'nombre' => 'Banco propio sintético',
        'ancla_saldo' => 0, 'ancla_fecha' => '2026-10-01T00:00:00Z', 'ultimo_desfase' => 0];
    $this->paths[] = $file = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $bank = FinancialAccount::query()->findOrFail(importedId($user->id, 'bancos', 'bank'));
    $custom = FinancialAccount::query()->findOrFail(importedId($user->id, 'bancos', 'custom_synthetic'));
    $movement = Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'cash-income'));
    expect($bank->anchor_balance_minor)->toBe(12345)->and($bank->last_offset_minor)->toBe(-235)
        ->and($bank->anchored_at->utc()->toISOString())->toBe('2026-10-01T12:00:00.000000Z')
        ->and($bank->catalog_key)->toBe('bank')->and($custom->catalog_key)->toBeNull()
        ->and($custom->anchor_balance_minor)->toBe(0)->and($custom->last_offset_minor)->toBe(0)
        ->and($movement->financial_account_id)->toBe($bank->id)
        ->and(FinancialAccount::query()->where('user_id', $user->id)->where('name', $bank->name)->count())->toBe(1);
    $before = $bank->fresh()->getAttributes();
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    expect($bank->fresh()->getAttributes())->toEqual($before);
    $export['collections']['bancos'][0]['ancla_saldo'] = -12.34;
    $this->paths[] = $changed = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($changed));
    expect(importedId($user->id, 'bancos', 'bank'))->toBe($bank->id)->and($bank->fresh()->anchor_balance_minor)->toBe(-1234)
        ->and($movement->fresh()->financial_account_id)->toBe($bank->id);
});

it('conserva el banco sin ancla y registra incidencia si falta saldo o fecha', function (string $missing) {
    $user = flowtUser();
    $export = importFixture();
    $export['collections']['bancos'][0] += ['ancla_saldo' => 12.34, 'ancla_fecha' => '2026-10-01T00:00:00Z', 'ultimo_desfase' => 1.23];
    unset($export['collections']['bancos'][0][$missing]);
    $this->paths[] = $file = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $bank = FinancialAccount::query()->findOrFail(importedId($user->id, 'bancos', 'bank'));
    expect($bank->anchor_balance_minor)->toBeNull()->and($bank->anchored_at)->toBeNull()->and($bank->last_offset_minor)->toBe(123)
        ->and($report->incidents['ancla_banco_incompleta']['count'])->toBe(1);
})->with(['ancla_saldo', 'ancla_fecha']);

it('informa campos de ancla inválidos sin omitir el banco ni sus enlaces', function (string $case, string $incident) {
    $user = flowtUser();
    $export = importFixture();
    $export['collections']['bancos'][0] += ['ancla_saldo' => 12.34, 'ancla_fecha' => '2026-10-01T00:00:00Z', 'ultimo_desfase' => 0];
    $export['collections']['bancos'][0][$case] = 'invalid';
    $this->paths[] = $file = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $bank = FinancialAccount::query()->findOrFail(importedId($user->id, 'bancos', 'bank'));
    expect($report->incidents)->toHaveKey($incident)
        ->and(Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'cash-income'))->financial_account_id)->toBe($bank->id);
    if ($case !== 'ultimo_desfase') {
        expect($bank->anchor_balance_minor)->toBeNull()->and($bank->anchored_at)->toBeNull();
    } else {
        expect($bank->anchor_balance_minor)->toBe(1234)->and($bank->last_offset_minor)->toBeNull();
    }
})->with([['ancla_saldo', 'importe_invalido'], ['ancla_fecha', 'fecha_ausente_o_invalida'], ['ultimo_desfase', 'importe_invalido']]);

it('conserva bancos y enlaces con un id de origen que no cabe en catalog_key', function () {
    $user = flowtUser();
    $export = importFixture();
    $id = str_repeat('a', 81);
    $export['collections']['bancos'][0]['id'] = $id;
    $this->paths[] = $file = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    $bank = FinancialAccount::query()->findOrFail(importedId($user->id, 'bancos', $id));
    expect($bank->catalog_key)->toBeNull()->and($report->incidents['catalogo_banco_fuera_de_rango']['count'])->toBe(1)
        ->and(Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'cash-income'))->financial_account_id)->toBe($bank->id);
});

it('importa los datos de revisión, la Renta, los avisos descartados y las reglas categoría → cartera', function () {
    $user = flowtUser();
    $export = importFixture();
    $movements = collect($export['collections']['movimientos'])->keyBy('id');
    $movements['expense'] = [...$movements['expense'], 'es_interno' => true, 'categoria_sugerida' => 'restaurantes', 'categoria_confianza' => 'alta',
        'renta' => 'donativo', 'renta_revisada' => true, 'review_version' => 3, 'review_protected_fields' => ['concepto', 'hucha_id', 'otro'],
        'field_provenance' => ['categoria' => ['source' => 'automatic', 'review_id' => 'r1'], 'notas' => ['source' => 'manual']],
        'duplicados_descartados' => ['archived-expense', 'missing']];
    $movements['cash-income'] = [...$movements['cash-income'], 'renta' => 'no', 'renta_sugerida' => 'intereses', 'categoria_sugerida' => 'intereses',
        'compensaciones_descartadas' => ['expense']];
    // Flowt marcaba como internos algunos traspasos (p. ej. las multas de ZenithFit); la tabla solo lo admite en ingresos y gastos.
    $movements['transfer-in'] = [...$movements['transfer-in'], 'review_version' => 9, 'es_interno' => true];
    $export['collections']['movimientos'] = $movements->values()->all();
    $export['collections']['review_configuration'] = ['category_huchas' => ['restaurantes' => 'primary', 'desconocida' => 'primary', 'ocio' => 'cash', 'hogar' => 'nope']];
    $this->paths[] = $file = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));

    $expense = Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'expense'));
    expect($expense->is_internal)->toBeTrue()
        ->and(Category::query()->findOrFail($expense->suggested_category_id)->code)->toBe('restaurantes')
        ->and($expense->suggested_category_confidence)->toBe('alta')
        ->and($expense->tax_kind)->toBe('donation')->and($expense->tax_reviewed_at?->toIso8601ZuluString())->toBe('2026-10-13T17:00:00Z')
        ->and($expense->review_version)->toBe(3)
        ->and($expense->review_protected_fields)->toBe(['concept', 'wallet_id'])
        ->and($expense->field_provenance)->toBe(['category_id' => ['source' => 'automatic', 'source_detail' => 'flowt_import']]);
    $income = Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'cash-income'));
    expect($income->tax_kind)->toBe('none')->and($income->suggested_tax_kind)->toBe('interest')
        ->and(Category::query()->findOrFail($income->suggested_category_id)->code)->toBe('intereses')
        ->and($income->suggested_category_confidence)->toBe('baja')->and($income->is_internal)->toBeFalse();
    expect(Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'transfer-out'))->review_version)->toBe(0)
        ->and(Transaction::query()->findOrFail(importedId($user->id, 'movimientos', 'transfer-in'))->is_internal)->toBeFalse();

    $archived = importedId($user->id, 'movimientos', 'archived-expense');
    expect(TransactionDismissal::query()->where('kind', 'duplicate')->get()->map(fn ($row) => [$row->transaction_id, $row->other_transaction_id])->sort()->values()->all())
        ->toEqual(collect([[$expense->id, $archived], [$archived, $expense->id]])->sort()->values()->all())
        ->and(TransactionDismissal::query()->where('kind', 'compensation')->sole()->only(['transaction_id', 'other_transaction_id']))
        ->toBe(['transaction_id' => $income->id, 'other_transaction_id' => $expense->id]);
    expect(CategoryWallet::query()->where('user_id', $user->id)->sole()->wallet_id)->toBe(importedId($user->id, 'huchas', 'primary'))
        ->and($report->summary()['incidents']['descarte_referencia_inexistente'] ?? null)->not->toBeNull()
        ->and($report->summary()['incidents']['regla_categoria_cartera_invalida'] ?? null)->not->toBeNull();

    // Repetir no duplica descartes ni pisa una decisión tomada ya en el backend si el origen no cambió.
    $expense->forceFill(['review_version' => 5])->save();
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    expect(TransactionDismissal::query()->count())->toBe(3)->and($expense->fresh()->review_version)->toBe(5);
    $movements['expense'] = [...$movements['expense'], 'review_version' => 4];
    $export['collections']['movimientos'] = $movements->values()->all();
    $this->paths[] = $changed = importFile($export);
    app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($changed));
    expect($expense->fresh()->review_version)->toBe(4);
});

it('rechaza review_configuration que no sea un objeto', function () {
    $export = importFixture();
    $export['collections']['review_configuration'] = [1, 2];
    $this->paths[] = $file = importFile($export);
    expect(fn () => app(ExportReader::class)->read($file))->toThrow(InvalidArgumentException::class, 'review_configuration');
});

it('omite un movimiento con original_concept mayor de 500 caracteres sin tumbar la importación', function () {
    $user = flowtUser();
    $export = importFixture();
    $export['collections']['movimientos'][4]['original_concept'] = str_repeat('a', 600);
    $this->paths[] = $file = importFile($export);
    $report = app(ImportFlowt::class)->execute($user, app(ExportReader::class)->read($file));
    expect($report->collections['movimientos']['skipped'])->toBe(1)
        ->and($report->collections['movimientos']['created'])->toBe(6)
        ->and($report->incidents['texto_descriptivo_invalido']['count'])->toBe(1)
        ->and(MigrationRun::query()->count())->toBe(1);
});
