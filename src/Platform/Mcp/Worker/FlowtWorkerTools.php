<?php

namespace Platform\Mcp\Worker;

use Carbon\CarbonImmutable;
use Closure;
use Flowt\Receipts\ReceiptSplit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Mcp\Tools\ContractTool;
use Platform\Mcp\Tools\InternalApi;
use Platform\Mcp\Tools\ToolFailure;
use RuntimeException;

/**
 * Las 46 herramientas del Worker MCP antiguo de Flowt (flowt/mcp-worker), con el mismo nombre, descripción,
 * argumentos (en español y en euros) y forma de respuesta, sobre la API del backend. Los contratos están
 * copiados tal cual en resources/mcp/flowt-worker-tools.json, donde siguen las propias del backend (próximos cobros,
 * bancos, tickets, préstamos y cuadre de huchas).
 */
class FlowtWorkerTools
{
    private const F = 'flowt/';

    /** @return array{instructions: string, tools: list<array<string, mixed>>} */
    public static function contracts(): array
    {
        static $contracts = null;
        if ($contracts === null) {
            $json = file_get_contents(resource_path('mcp/flowt-worker-tools.json'));
            if ($json === false) {
                throw new RuntimeException('Faltan los contratos del MCP de Flowt.');
            }
            $contracts = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        }

        return $contracts;
    }

    /** @return list<ContractTool> */
    public static function tools(): array
    {
        $handlers = self::handlers();
        $tools = [];
        foreach (self::contracts()['tools'] as $contract) {
            $name = $contract['name'];
            $writes = ! ($contract['annotations']['readOnlyHint'] ?? true);
            $handler = $handlers[$name] ?? throw new RuntimeException('Falta la herramienta '.$name.'.');
            $tools[] = new ContractTool($name, $contract['description'], $contract['inputSchema'], $contract['annotations'], 'flowt', $writes,
                isset($contract['inputSchema']['properties']['operation_id']) ? self::idempotent($name, $handler) : $handler);
        }

        return $tools;
    }

    /**
     * Como el Worker: repetir con el mismo operation_id devuelve el mismo resultado sin volver a aplicarlo.
     *
     * @param  Closure(array<string, mixed>, InternalApi): mixed  $handler
     * @return Closure(array<string, mixed>, InternalApi): mixed
     */
    private static function idempotent(string $name, Closure $handler): Closure
    {
        return function (array $args, InternalApi $api) use ($name, $handler): mixed {
            $operation = $args['operation_id'] ?? null;
            unset($args['operation_id']);
            if (! is_string($operation) || $operation === '') {
                return $handler($args, $api);
            }
            $key = 'mcp:flowt:operation:'.$api->user()->id.':'.hash('sha256', $name."\0".$operation);
            $fingerprint = hash('sha256', json_encode($args, JSON_THROW_ON_ERROR));
            $lock = Cache::lock($key.':lock', 30);
            $lock->block(10);
            try {
                $previous = Cache::get($key);
                if (is_array($previous)) {
                    if ($previous['fingerprint'] !== $fingerprint) {
                        throw new ToolFailure('operation_id ya se usó con otros datos.');
                    }

                    return $previous['result'];
                }
                $result = $handler($args, $api);
                Cache::put($key, ['fingerprint' => $fingerprint, 'result' => $result], now()->addDays(7));

                return $result;
            } finally {
                $lock->release();
            }
        };
    }

    /** @return array<string, Closure(array<string, mixed>, InternalApi): mixed> */
    private static function handlers(): array
    {
        return [
            // --- Revisión programada ---------------------------------------------------------------
            'list_pending_reviews' => fn (array $a, InternalApi $api) => self::data($api->call('GET', self::F.'reviews/pending', self::page($a))),
            'get_movement_context' => function (array $a, InternalApi $api) {
                $id = self::id($a['movement_id']);
                $context = self::data($api->call('GET', self::F.'transactions/'.$id.'/review'));
                $tx = self::data($api->call('GET', self::F.'transactions/'.$id));

                return ['movement' => self::shapes($api)->movements($tx)[0], 'version' => $context['version'] ?? null] + $context;
            },
            'get_finance_configuration' => function (array $a, InternalApi $api) {
                $configuration = self::data($api->call('GET', self::F.'reviews/configuration'));
                $categories = $configuration['categories'] ?? [];

                return [
                    'categories' => array_map(FlowtShapes::category(...), $categories),
                    'configuration' => ['revision' => $configuration['configuration']['revision'] ?? 0,
                        'category_huchas' => self::categoryWallets($configuration['configuration']['category_wallets'] ?? [], $categories)],
                    'huchas' => array_map(FlowtShapes::hucha(...), self::wallets($api, true)),
                    'subscriptions' => array_map(FlowtShapes::suscripcion(...), self::data($api->call('GET', self::F.'subscriptions'))),
                ];
            },
            'search_related_movements' => fn (array $a, InternalApi $api) => self::data($api->call('GET', self::F.'reviews/related',
                ['start_date' => $a['start_date'], 'end_date' => $a['end_date']] + self::page($a))),
            'preview_review' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'transactions/'.self::id($a['movement_id']).'/review/preview', ['proposal' => self::proposal($a['proposal'], $api)])),
            'apply_review' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'transactions/'.self::id($a['movement_id']).'/review', ['proposal' => self::proposal($a['proposal'], $api)])),
            'get_review_history' => fn (array $a, InternalApi $api) => self::data($api->call('GET', self::F.'reviews/history', self::page($a))),
            'revert_review' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'reviews/'.self::id($a['review_id']).'/revert')),
            'record_question' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'reviews/questions', [
                'question_id' => $a['question_id'], 'question' => $a['question'],
                'transaction_ids' => array_values(array_unique(array_map(self::id(...), (array) $a['movement_ids']))),
            ])),
            'resolve_question' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'reviews/questions/answer', ['question_id' => $a['question_id'], 'answer' => $a['answer']])),
            'list_review_questions' => fn (array $a, InternalApi $api) => self::data($api->call('GET', self::F.'reviews/questions')),
            'defer_review' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'transactions/'.self::id($a['movement_id']).'/review/defer', ['state' => $a['state'], 'reason' => $a['reason']])),

            // --- Lectura ------------------------------------------------------------------------------
            'get_overview' => function (array $a, InternalApi $api) {
                $overview = self::data($api->call('GET', self::F.'overview'));
                $wallets = self::wallets($api);
                $lifetime = self::data($api->call('GET', self::F.'transactions/summary'));
                $month = fn (array $period): array => self::totals($period['totals'] ?? []);

                return [
                    'date' => $overview['today'],
                    'total_balance' => FlowtShapes::euros(array_sum(array_column($wallets, 'balance_minor'))),
                    'huchas' => array_map(FlowtShapes::hucha(...), $wallets),
                    'current_month' => $month($overview['current_month'] ?? []),
                    'previous_month' => $month($overview['previous_month'] ?? []),
                    'lifetime_totals' => ['total_ingresos' => self::totals($lifetime['totals'] ?? [])['ingresos'], 'total_gastos' => self::totals($lifetime['totals'] ?? [])['gastos']],
                    'subscriptions' => ['active' => $overview['subscriptions']['count_active'] ?? 0, 'monthly_cost' => FlowtShapes::euros($overview['subscriptions']['monthly_total_minor'] ?? 0)],
                    'pending_emails' => $overview['bank_emails_needing_review'] ?? 0,
                ];
            },
            'list_movements' => fn (array $a, InternalApi $api) => self::listMovements($a, $api),
            'get_movement' => function (array $a, InternalApi $api) {
                $shapes = self::shapes($api);
                $tx = self::data($api->call('GET', self::F.'transactions/'.self::id($a['movement_id'])));
                $legs = $shapes->movements($tx);
                $movement = collect($legs)->firstWhere('id', $a['movement_id']) ?? $legs[0];
                $related = array_values(array_filter($legs, fn (array $leg): bool => $leg['id'] !== $movement['id']));
                foreach ($tx['compensations'] ?? [] as $compensation) {
                    array_push($related, ...$shapes->movements(self::data($api->call('GET', self::F.'transactions/'.$compensation['transaction_id']))));
                }

                return ['movement' => $movement, 'related' => $related];
            },
            'summarize_movements' => function (array $a, InternalApi $api) {
                [$from, $to] = self::range($a['start_date'] ?? null, $a['end_date'] ?? null, $api);
                $groupBy = $a['group_by'] ?? 'category';
                $summary = self::data($api->call('GET', self::F.'transactions/summary', ['from' => $from, 'to' => $to,
                    'group_by' => $groupBy === 'hucha' ? 'wallet' : $groupBy]));
                $categories = self::categories($api);
                $groups = array_map(function (array $group) use ($groupBy, $categories): array {
                    $key = $group['key'];
                    if ($groupBy === 'category') {
                        $category = collect($categories)->firstWhere('id', $key);
                        $key = $category !== null ? FlowtShapes::categoryKey($category) : 'sin_categorizar';
                    } elseif ($groupBy === 'hucha') {
                        $key ??= 'sin_cartera';
                    }

                    return ['key' => $key, 'label' => $group['label'], 'ingresos' => FlowtShapes::euros($group['income_minor']),
                        'gastos' => FlowtShapes::euros($group['expense_minor']), 'movements' => $group['count']];
                }, $summary['groups'] ?? []);

                return ['group_by' => $groupBy, 'groups' => $groups, 'totals' => array_intersect_key(self::totals($summary['totals'] ?? []), ['ingresos' => 1, 'gastos' => 1]), 'truncated' => false];
            },
            'get_renta' => function (array $a, InternalApi $api) {
                $report = self::data($api->call('GET', self::F.'tax-report', ['year' => $a['year']]));

                return ['year' => $report['year'], 'por_confirmar' => $report['pending_confirmation'], 'truncated' => false,
                    'grupos' => array_map(fn (array $group): array => [
                        'tipo' => FlowtShapes::RENTA[$group['kind']] ?? $group['kind'], 'label' => $group['label'], 'apartado' => $group['section'],
                        'ingresos' => FlowtShapes::euros($group['income_minor']), 'gastos' => FlowtShapes::euros($group['expense_minor']),
                        'movimientos' => array_map(fn (array $tx): array => ['id' => $tx['id'], 'fecha' => self::localDate($tx['occurred_at'], $api),
                            'concepto' => $tx['concept'], 'tipo' => FlowtShapes::tipo($tx['kind']), 'importe' => FlowtShapes::euros($tx['amount_minor']),
                            'banco' => $tx['bank'] ?? null, 'origen' => ($tx['source'] ?? 'user') === 'ai' ? 'ia' : 'usuario'], $group['transactions'] ?? []),
                    ], $report['groups'] ?? [])];
            },
            'list_huchas' => fn (array $a, InternalApi $api) => ['items' => array_map(FlowtShapes::hucha(...), self::wallets($api, (bool) ($a['include_archived'] ?? false)))],
            'list_subscriptions' => function (array $a, InternalApi $api) {
                $result = $api->call('GET', self::F.'subscriptions');
                $items = array_map(FlowtShapes::suscripcion(...), $result['data'] ?? []);
                usort($items, fn (array $x, array $y): int => strcmp($x['nombre'], $y['nombre']));

                return ['items' => $items, 'monthly_cost' => FlowtShapes::euros($result['meta']['monthly_total_minor'] ?? 0)];
            },
            'list_categories' => function (array $a, InternalApi $api) {
                $configuration = self::data($api->call('GET', self::F.'reviews/configuration'));
                $categories = self::categories($api);

                return ['categories' => array_map(FlowtShapes::category(...), $categories),
                    'category_huchas' => self::categoryWallets($configuration['configuration']['category_wallets'] ?? [], $categories),
                    'subscription_categories' => ['streaming', 'musica', 'software', 'gaming', 'fitness', 'noticias', 'otros']];
            },
            'list_pending_emails' => fn (array $a, InternalApi $api) => ['items' => array_map(FlowtShapes::pendingEmail(...),
                $api->all(self::F.'mail/emails', ['status' => 'needs_review', 'include' => 'body', 'per_page' => 50], 1))],
            'list_email_history' => function (array $a, InternalApi $api) {
                $limit = (int) ($a['limit'] ?? 20);
                $page = max(1, (int) ($a['cursor'] ?? 1));
                $result = $api->call('GET', self::F.'mail/emails', ['status' => 'processed', 'include' => 'body', 'per_page' => $limit, 'page' => $page]);
                $items = array_map(function (array $email): array {
                    $shaped = FlowtShapes::historyEmail($email);
                    $body = $shaped['cuerpo'] ?? '';
                    unset($shaped['cuerpo']);

                    return $shaped + ['excerpt' => mb_substr($body, 0, 400), 'truncated' => mb_strlen($body) > 400];
                }, $result['data'] ?? []);

                return ['items' => $items, 'next_cursor' => ($result['meta']['last_page'] ?? 1) > $page ? (string) ($page + 1) : null];
            },
            'get_email' => function (array $a, InternalApi $api) {
                $email = self::data($api->call('GET', self::F.'mail/emails/'.self::id($a['email_id']), ['include' => 'body']));

                return $email['status'] === 'processed'
                    ? ['source' => 'correos_historico', 'email' => FlowtShapes::historyEmail($email)]
                    : ['source' => 'correos_pendientes', 'email' => FlowtShapes::pendingEmail($email)];
            },

            // --- Movimientos ---------------------------------------------------------------------------
            'create_movement' => function (array $a, InternalApi $api) {
                $wallet = ($a['es_metalico'] ?? false) === true ? self::cashWallet($api)['id'] : ($a['hucha_id'] ?? null);
                $category = isset($a['categoria']) ? self::requireCategory($a['categoria'], $a['tipo'], $api) : null;
                $tx = self::data($api->call('POST', self::F.'transactions', array_filter([
                    'kind' => $a['tipo'] === 'ingreso' ? 'income' : 'expense', 'concept' => trim((string) $a['concepto']),
                    'amount_minor' => FlowtShapes::minor($a['importe']), 'occurred_at' => self::instant($a['fecha_operacion'], $api),
                    'wallet_id' => $wallet, 'category_id' => $category, 'is_internal' => ($a['es_interno'] ?? false) === true ? true : null,
                ], fn (mixed $value): bool => $value !== null)));

                return ['movement' => self::shapes($api)->movements($tx)[0]];
            },
            'create_cash_withdrawal' => function (array $a, InternalApi $api) {
                $result = self::data($api->call('POST', self::F.'wallets/'.self::id($a['hucha_origen_id']).'/cash-withdrawal', [
                    'amount_minor' => FlowtShapes::minor($a['importe']), 'concept' => trim((string) $a['concepto']), 'occurred_at' => self::instant($a['fecha_operacion'], $api),
                ]));
                $tx = $result['transaction'] ?? $result;

                return ['movements' => isset($tx['kind']) ? self::shapes($api)->movements($tx) : [], 'result' => $result];
            },
            'update_movement' => function (array $a, InternalApi $api) {
                $id = self::id($a['movement_id']);
                $tx = self::data($api->call('GET', self::F.'transactions/'.$id));
                $edit = array_filter(['name' => $a['name'] ?? null, 'wallet_id' => $a['hucha_id'] ?? null,
                    'category_id' => isset($a['category']) ? self::requireCategory($a['category'], FlowtShapes::tipo($tx['kind']), $api) : null], fn (mixed $value): bool => $value !== null);
                $result = in_array($tx['kind'], ['income', 'expense'], true)
                    ? self::data($api->call('POST', self::F.'transactions/'.$id.'/edit', $edit))
                    : self::data($api->call('PATCH', self::F.'transactions/'.$id, array_filter(['concept' => $edit['name'] ?? null], fn (mixed $value): bool => $value !== null)));
                $updated = self::data($api->call('GET', self::F.'transactions/'.$id));

                return ['movement' => self::shapes($api)->movements($updated)[0], 'result' => $result];
            },
            'set_renta' => function (array $a, InternalApi $api) {
                $renta = $a['renta'];
                $kind = $renta === null ? null : ($renta === 'no' ? 'none' : (array_flip(FlowtShapes::RENTA)[$renta] ?? throw new ToolFailure('Tipo de Renta no válido.')));
                $tx = self::data($api->call('PATCH', self::F.'transactions/'.self::id($a['movement_id']), ['tax_kind' => $kind]));
                $movement = self::shapes($api)->movements($tx)[0];
                $mark = $movement['renta'] ?? null;
                $suggested = $movement['renta_sugerida'] ?? null;

                return ['movement_id' => $a['movement_id'], 'renta' => $renta,
                    'renta_cuenta' => $mark !== null && $mark !== 'no' ? ['tipo' => $mark, 'origen' => 'usuario']
                        : ($mark === null && $suggested !== null ? ['tipo' => $suggested, 'origen' => 'ia'] : null)];
            },
            'delete_movement' => function (array $a, InternalApi $api) {
                $tx = self::data($api->call('POST', self::F.'transactions/'.self::id($a['movement_id']).'/void'));

                return ['deleted' => array_column(self::shapes($api)->movements($tx), 'id')];
            },
            'convert_movement' => function (array $a, InternalApi $api) {
                $id = self::id($a['movement_id']);
                $tx = self::data($api->call('GET', self::F.'transactions/'.$id));
                if (! in_array($tx['kind'], ['income', 'expense'], true)) {
                    throw new ToolFailure('Solo se pueden convertir gastos e ingresos.');
                }
                $base = ['concept' => $tx['concept'], 'amount_minor' => $tx['amount_minor'], 'occurred_at' => $tx['occurred_at'],
                    'financial_account_id' => $tx['financial_account']['id'] ?? null, 'subscription_id' => $tx['subscription']['id'] ?? null,
                    'notes' => $tx['notes'] ?? null, 'category_id' => null];
                if ($tx['kind'] === 'income') {
                    if (! isset($a['target_hucha_id'])) {
                        throw new ToolFailure('Para convertir un ingreso en gasto indica target_hucha_id.');
                    }
                    $body = $base + ['kind' => 'expense', 'wallet_id' => self::id($a['target_hucha_id'])];
                } else {
                    $body = $base + ['kind' => 'income'];
                    if (! empty($a['distribution'])) {
                        $body['entries'] = array_map(fn (array $share): array => ['wallet_id' => self::id($share['hucha_id']), 'amount_minor' => FlowtShapes::minor($share['importe'])], $a['distribution']);
                    }
                }
                $result = $api->call('POST', self::F.'transactions/'.$id.'/correct', $body);

                return ['movement' => self::shapes($api)->movements($result['data'])[0], 'replaced_movement_id' => $a['movement_id']];
            },
            'link_compensation' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'transactions/'.self::id($a['movement_id']).'/compensations', [
                'allocations' => array_map(fn (array $allocation): array => ['transaction_id' => self::id($allocation['movement_id']), 'amount_minor' => FlowtShapes::minor($allocation['importe'])], $a['allocations']),
            ])),
            'unlink_compensation' => function (array $a, InternalApi $api) {
                $id = self::id($a['movement_id']);
                $others = isset($a['other_movement_id']) ? [self::id($a['other_movement_id'])]
                    : array_column(self::data($api->call('GET', self::F.'transactions/'.$id))['compensations'] ?? [], 'transaction_id');
                foreach ($others as $other) {
                    $api->call('DELETE', self::F.'transactions/'.$id.'/compensations/'.$other);
                }

                return ['movement_id' => $a['movement_id'], 'unlinked' => $others];
            },

            // --- Huchas ----------------------------------------------------------------------------------
            'create_hucha' => fn (array $a, InternalApi $api) => FlowtShapes::hucha(self::data($api->call('POST', self::F.'wallets', self::walletInput($a)))),
            'update_hucha' => function (array $a, InternalApi $api) {
                $id = self::id($a['hucha_id']);
                $current = self::data($api->call('GET', self::F.'wallets/'.$id));
                $body = self::walletInput($a, $current);
                if (array_key_exists('subsanar_con', $a)) {
                    $body['top_up_source_wallet_id'] = $a['subsanar_con'] ?: null;
                }
                if (array_key_exists('subsanar_hasta', $a)) {
                    $body['top_up_target_minor'] = (float) $a['subsanar_hasta'] > 0 ? FlowtShapes::minor($a['subsanar_hasta']) : null;
                }
                $wallet = $body === [] ? $current : self::data($api->call('PATCH', self::F.'wallets/'.$id, $body));
                if (isset($a['orden'])) {
                    $ids = array_values(array_diff(array_column(self::wallets($api), 'id'), [$id]));
                    array_splice($ids, min((int) $a['orden'], count($ids)), 0, [$id]);
                    $api->call('PUT', self::F.'wallets/order', ['wallet_ids' => $ids]);
                    $wallet = self::data($api->call('GET', self::F.'wallets/'.$id));
                }

                return FlowtShapes::hucha($wallet);
            },
            'archive_hucha' => function (array $a, InternalApi $api) {
                $body = empty($a['distribution']) ? ['mode' => 'auto'] : ['mode' => 'manual',
                    'allocations' => array_map(fn (array $share): array => ['wallet_id' => self::id($share['hucha_id']), 'amount_minor' => FlowtShapes::minor($share['importe'])], $a['distribution'])];
                $result = self::data($api->call('POST', self::F.'wallets/'.self::id($a['hucha_id']).'/close', $body));

                return ['hucha' => FlowtShapes::hucha($result['wallet']), 'archived' => $result['archived'] ?? true] + array_diff_key($result, ['wallet' => 1, 'archived' => 1]);
            },
            'restore_hucha' => fn (array $a, InternalApi $api) => FlowtShapes::hucha(self::data($api->call('PATCH', self::F.'wallets/'.self::id($a['hucha_id']), ['is_active' => true]))),
            'transfer_between_huchas' => function (array $a, InternalApi $api) {
                $wallets = array_column(self::wallets($api), null, 'id');
                $from = self::id($a['from_hucha_id']);
                $to = self::id($a['to_hucha_id']);
                $tx = self::data($api->call('POST', self::F.'transactions', ['kind' => 'transfer',
                    'concept' => 'Traspaso: '.($wallets[$from]['name'] ?? 'cartera').' → '.($wallets[$to]['name'] ?? 'cartera'),
                    'amount_minor' => FlowtShapes::minor($a['importe']), 'occurred_at' => now()->utc()->toISOString(), 'from_wallet_id' => $from, 'to_wallet_id' => $to]));

                return ['movements' => self::shapes($api)->movements($tx), 'hucha_changes' => [$from => -FlowtShapes::euros($tx['amount_minor']), $to => FlowtShapes::euros($tx['amount_minor'])]];
            },
            'cover_hucha_shortfall' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'wallets/'.self::id($a['hucha_id']).'/top-up')),
            'revert_hucha_debt' => fn (array $a, InternalApi $api) => self::data($api->call('POST', self::F.'wallets/'.self::id($a['hucha_id']).'/debt/settle')),

            // --- Suscripciones ---------------------------------------------------------------------------
            'create_subscription' => fn (array $a, InternalApi $api) => FlowtShapes::suscripcion(self::data($api->call('POST', self::F.'subscriptions', self::subscriptionInput($a)))),
            'update_subscription' => fn (array $a, InternalApi $api) => FlowtShapes::suscripcion(self::data($api->call('PATCH', self::F.'subscriptions/'.self::id($a['subscription_id']), self::subscriptionInput($a, true)))),
            'delete_subscription' => function (array $a, InternalApi $api) {
                $api->call('DELETE', self::F.'subscriptions/'.self::id($a['subscription_id']));

                return ['deleted' => $a['subscription_id']];
            },
            'cancel_subscription' => fn (array $a, InternalApi $api) => FlowtShapes::suscripcion(self::data(($a['undo'] ?? false) === true
                ? $api->call('PATCH', self::F.'subscriptions/'.self::id($a['subscription_id']), ['cancel_effective_date' => null])
                : $api->call('POST', self::F.'subscriptions/'.self::id($a['subscription_id']).'/cancel'))),

            // --- Correos y categorías ------------------------------------------------------------------------
            'approve_pending_email' => function (array $a, InternalApi $api) {
                $email = self::data($api->call('POST', self::F.'mail/emails/'.self::id($a['email_id']).'/approve', ['movements' => [array_filter([
                    'kind' => $a['tipo'] === 'ingreso' ? 'income' : 'expense', 'concept' => trim((string) $a['concepto']),
                    'amount_minor' => FlowtShapes::minor($a['importe']), 'currency' => 'EUR', 'occurred_at' => self::instant($a['fecha_operacion'], $api),
                    'wallet_id' => isset($a['hucha_id']) ? self::id($a['hucha_id']) : null,
                ], fn (mixed $value): bool => $value !== null)]]));

                return ['email_id' => $a['email_id'], 'movement_ids' => $email['transaction_ids'] ?? []];
            },
            'discard_pending_email' => function (array $a, InternalApi $api) {
                $api->call('POST', self::F.'mail/emails/'.self::id($a['email_id']).'/discard');

                return ['email_id' => $a['email_id'], 'discarded' => true];
            },
            'create_category' => fn (array $a, InternalApi $api) => FlowtShapes::category(self::data($api->call('POST', self::F.'categories', [
                'label' => trim((string) $a['label']), 'kind' => match ($a['tipo']) {
                    'gasto' => 'expense', 'ingreso' => 'income', default => 'both'
                },
            ]))),
            'set_category_hucha' => function (array $a, InternalApi $api) {
                $category = FlowtShapes::categoryId($a['category'], self::categories($api)) ?? throw new ToolFailure('Categoría no válida');
                $result = self::data($api->call('PUT', self::F.'reviews/category-wallets/'.$category, ['wallet_id' => $a['hucha_id'] ?? null]));

                return ['category' => $a['category'], 'hucha_id' => $a['hucha_id'] ?? null, 'configuration' => $result];
            },

            // --- Propias del backend (no estaban en el Worker) -----------------------------------------------
            'list_upcoming_charges' => function (array $a, InternalApi $api) {
                $days = (int) ($a['days'] ?? 30);
                $charges = self::data($api->call('GET', self::F.'subscriptions/upcoming', ['days' => $days]));
                $wallets = array_column(self::wallets($api), null, 'id');
                $items = [];
                $byWallet = [];
                foreach ($charges as $charge) {
                    $wallet = $charge['wallet_id'] ?? null;
                    $items[] = ['fecha' => $charge['date'], 'suscripcion_id' => $charge['subscription_id'], 'nombre' => $charge['name'],
                        'importe' => FlowtShapes::euros($charge['user_amount_minor']), 'divisa' => $charge['currency'],
                        'hucha_id' => $wallet, 'hucha' => $wallet !== null ? ($wallets[$wallet]['name'] ?? null) : null];
                    $key = $wallet ?? '';
                    $byWallet[$key] ??= ['minor' => 0, 'count' => 0, 'first_short' => null];
                    $byWallet[$key]['minor'] += $charge['user_amount_minor'];
                    $byWallet[$key]['count']++;
                    if ($wallet !== null && $byWallet[$key]['first_short'] === null && ($wallets[$wallet]['balance_minor'] ?? 0) < $byWallet[$key]['minor']) {
                        $byWallet[$key]['first_short'] = $charge['date'];
                    }
                }
                $huchas = [];
                foreach ($byWallet as $wallet => $total) {
                    $balance = $wallet !== '' ? ($wallets[$wallet]['balance_minor'] ?? 0) : null;
                    $huchas[] = ['hucha_id' => $wallet !== '' ? $wallet : null, 'nombre' => $wallet !== '' ? ($wallets[$wallet]['name'] ?? null) : null,
                        'cobros' => $total['count'], 'total' => FlowtShapes::euros($total['minor']),
                        'saldo' => FlowtShapes::eurosOrNull($balance), 'saldo_tras_cobros' => $balance !== null ? FlowtShapes::euros($balance - $total['minor']) : null,
                        'alcanza' => $balance !== null ? $balance >= $total['minor'] : null, 'falta_desde' => $total['first_short']];
                }
                usort($huchas, fn (array $x, array $y): int => strcmp((string) $x['nombre'], (string) $y['nombre']));

                return ['days' => $days, 'items' => $items, 'total' => FlowtShapes::euros(array_sum(array_column($charges, 'user_amount_minor'))), 'huchas' => $huchas];
            },
            'list_banks' => function (array $a, InternalApi $api) {
                $result = $api->call('GET', self::F.'banks');
                $meta = $result['meta'] ?? [];

                return ['items' => array_map(self::bank(...), $result['data'] ?? []),
                    'total_estimado' => FlowtShapes::euros($meta['total_estimated_minor'] ?? 0), 'total_huchas' => FlowtShapes::euros($meta['wallets_total_minor'] ?? 0),
                    'diferencia' => FlowtShapes::eurosOrNull($meta['difference_minor'] ?? null), 'bancos_sin_saldo' => $meta['missing_anchor_count'] ?? 0];
            },
            'set_bank_balance' => fn (array $a, InternalApi $api) => self::bank(self::data($api->call('PUT', self::F.'banks/'.self::id($a['bank_id']).'/anchor',
                ['balance_minor' => FlowtShapes::minor($a['saldo'])]))),
            'get_receipt' => function (array $a, InternalApi $api) {
                $receipt = self::data($api->call('GET', self::F.'transactions/'.self::id($a['movement_id']).'/receipt'));
                $people = $receipt['people'] ?? null;
                $names = is_array($people) ? array_column($people, 'name') : [];
                $shares = is_array($people) && $people !== [] ? ReceiptSplit::amounts((int) $receipt['total_minor'], $receipt['lines'], count($people)) : [];

                return ['movement_id' => $a['movement_id'], 'comercio' => $receipt['merchant'] ?? null, 'total' => FlowtShapes::euros($receipt['total_minor']),
                    'suma_lineas' => FlowtShapes::euros($receipt['lines_total_minor']), 'diferencia' => FlowtShapes::euros($receipt['difference_minor']),
                    'lineas' => array_map(fn (array $line): array => ['descripcion' => $line['description'], 'cantidad' => $line['quantity'] ?? null,
                        'importe' => FlowtShapes::euros($line['amount_minor']),
                        'personas' => isset($line['people']) && $line['people'] !== [] ? array_values(array_map(fn (int $i): ?string => $names[$i] ?? null, $line['people'])) : ($names === [] ? null : 'todas'),
                    ], $receipt['lines']),
                    'personas' => is_array($people) ? array_map(fn (array $person, int $i): array => ['nombre' => $person['name'], 'es_yo' => $person['is_me'] ?? false,
                        'parte' => FlowtShapes::euros($shares[$i] ?? 0), 'pagado' => $person['paid'] ?? false], $people, array_keys($people)) : null,
                    'escaneado' => $receipt['scanned_at'] ?? null];
            },
            'lend_between_huchas' => function (array $a, InternalApi $api) {
                $result = self::data($api->call('POST', self::F.'wallets/'.self::id($a['hucha_id']).'/loan', [
                    'lender_wallet_id' => self::id($a['prestamista_hucha_id']), 'amount_minor' => FlowtShapes::minor($a['importe']), 'months' => (int) $a['meses'],
                ]));

                return ['hucha' => FlowtShapes::hucha($result['wallet']), 'movements' => self::shapes($api)->movements($result['transaction'])];
            },
            'reconcile_hucha' => function (array $a, InternalApi $api) {
                $id = self::id($a['hucha_id']);
                $wallet = self::data($api->call('GET', self::F.'wallets/'.$id));
                $delta = FlowtShapes::minor($a['saldo_real']) - (int) ($wallet['balance_minor'] ?? 0);
                if ($delta === 0) {
                    return ['hucha' => FlowtShapes::hucha($wallet), 'ajuste' => 0, 'movement' => null];
                }
                $tx = self::data($api->call('POST', self::F.'wallets/'.$id.'/reconcile', ['delta_minor' => $delta]));

                return ['hucha' => FlowtShapes::hucha(self::data($api->call('GET', self::F.'wallets/'.$id))), 'ajuste' => FlowtShapes::euros($delta),
                    'movement' => self::shapes($api)->movements($tx)[0] ?? null];
            },
        ];
    }

    /** @return array<string, mixed> */
    private static function bank(array $bank): array
    {
        return ['id' => $bank['id'], 'nombre' => $bank['name'], 'divisa' => $bank['currency'],
            'saldo_estimado' => FlowtShapes::eurosOrNull($bank['estimated_balance_minor'] ?? null), 'saldo_ancla' => FlowtShapes::eurosOrNull($bank['anchor_balance_minor'] ?? null),
            'fecha_ancla' => $bank['anchored_at'] ?? null, 'movimientos_desde_ancla' => $bank['movements_since_anchor'] ?? 0];
    }

    // --- Utilidades ---------------------------------------------------------------------------------------

    /** @return array<string, mixed>|list<mixed> */
    private static function data(array $response): array
    {
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    private static function id(mixed $value): string
    {
        $id = is_string($value) ? strtolower(FlowtShapes::transactionId($value)) : '';
        if (! Str::isUuid($id)) {
            throw new ToolFailure('Identificador no válido.');
        }

        return $id;
    }

    /** @return array<string, mixed> */
    private static function page(array $args): array
    {
        return array_filter(['limit' => $args['limit'] ?? null, 'cursor' => $args['cursor'] ?? null], fn (mixed $value): bool => $value !== null);
    }

    /** @return list<array<string, mixed>> */
    private static function wallets(InternalApi $api, bool $inactive = false): array
    {
        return self::data($api->call('GET', self::F.'wallets', $inactive ? ['include_inactive' => 'true'] : []));
    }

    /** @return list<array<string, mixed>> */
    private static function categories(InternalApi $api): array
    {
        return self::data($api->call('GET', self::F.'categories'));
    }

    private static function shapes(InternalApi $api): FlowtShapes
    {
        return FlowtShapes::with(self::wallets($api, true), self::categories($api));
    }

    /** @return array<string, mixed> */
    private static function cashWallet(InternalApi $api): array
    {
        return collect(self::wallets($api))->firstWhere('wallet_type', 'cash') ?? throw new ToolFailure('No hay una cartera de efectivo activa.');
    }

    private static function requireCategory(mixed $key, string $tipo, InternalApi $api): string
    {
        $category = is_string($key) ? collect(self::categories($api))->first(fn (array $c): bool => ($c['code'] ?? null) === $key || $c['id'] === $key) : null;
        if ($category === null || ! in_array(FlowtShapes::tipo($category['kind']), [$tipo, 'ambos'], true)) {
            throw new ToolFailure('Categoría no válida para este tipo de movimiento');
        }

        return $category['id'];
    }

    /**
     * @param  array<string, string|null>  $categoryWallets  id de categoría => id de cartera
     * @param  list<array<string, mixed>>  $categories
     * @return array<string, string|null>
     */
    private static function categoryWallets(array $categoryWallets, array $categories): array
    {
        $keys = array_column(array_map(fn (array $c): array => ['id' => $c['id'], 'key' => FlowtShapes::categoryKey($c)], $categories), 'key', 'id');
        $result = [];
        foreach ($categoryWallets as $category => $wallet) {
            $result[$keys[$category] ?? $category] = $wallet;
        }

        return $result;
    }

    /** @param list<array<string, mixed>> $totals
     * @return array{ingresos: float, gastos: float, neto: float}
     */
    private static function totals(array $totals): array
    {
        $eur = collect($totals)->firstWhere('currency', 'EUR') ?? [];
        $income = (int) ($eur['income_minor'] ?? 0);
        $expense = (int) ($eur['expense_minor'] ?? 0);

        return ['ingresos' => FlowtShapes::euros($income), 'gastos' => FlowtShapes::euros($expense), 'neto' => FlowtShapes::euros($income - $expense)];
    }

    private static function timezone(InternalApi $api): string
    {
        return UserPreference::forUser($api->user()->id)->timezone;
    }

    /** «YYYY-MM-DD o ISO 8601» del Worker como instante ISO para la API (un día solo, a mediodía local, como la app). */
    private static function instant(mixed $value, InternalApi $api): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new ToolFailure('Fecha no válida');
        }
        try {
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
                ? CarbonImmutable::parse($value.' 12:00', self::timezone($api)) : CarbonImmutable::parse($value);
        } catch (\Throwable) {
            throw new ToolFailure('Fecha no válida');
        }

        return $date->utc()->toISOString();
    }

    private static function localDate(string $instant, InternalApi $api): string
    {
        return CarbonImmutable::parse($instant)->setTimezone(self::timezone($api))->toDateString();
    }

    /**
     * [start_date, end_date) del Worker (día o instante, fin exclusivo) como fechas locales [from, to] de la API.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function range(mixed $start, mixed $end, InternalApi $api): array
    {
        $timezone = self::timezone($api);
        $parse = function (mixed $value) use ($timezone): ?CarbonImmutable {
            if (! is_string($value) || $value === '') {
                return null;
            }
            try {
                return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 ? CarbonImmutable::parse($value, $timezone)->startOfDay() : CarbonImmutable::parse($value)->setTimezone($timezone);
            } catch (\Throwable) {
                throw new ToolFailure('Fecha no válida');
            }
        };
        $from = $parse($start);
        $to = $parse($end);
        // Fin exclusivo: hasta el instante anterior.
        $to = $to?->subSecond();

        return [$from?->toDateString(), $to?->toDateString()];
    }

    /** @return array<string, mixed> */
    private static function listMovements(array $a, InternalApi $api): array
    {
        $limit = (int) ($a['limit'] ?? 50);
        $page = max(1, (int) ($a['cursor'] ?? 1));
        [$from, $to] = self::range($a['start_date'] ?? null, $a['end_date'] ?? null, $api);
        $categories = self::categories($api);
        $query = array_filter([
            'from' => $from, 'to' => $to, 'search' => $a['text'] ?? null, 'per_page' => 100, 'page' => $page,
            'wallet_id' => isset($a['hucha_id']) ? self::id($a['hucha_id']) : null,
            'category_id' => isset($a['categoria']) ? (FlowtShapes::categoryId($a['categoria'], $categories) ?? throw new ToolFailure('Categoría no válida')) : null,
        ], fn (mixed $value): bool => $value !== null);
        if ($from !== null && $to === null) {
            $query['to'] = CarbonImmutable::now(self::timezone($api))->addYear()->toDateString();
        }
        if ($to !== null && $from === null) {
            $query['from'] = '2000-01-01';
        }
        $result = $api->call('GET', self::F.'transactions', $query);
        $shapes = FlowtShapes::with(self::wallets($api, true), $categories);
        $start = isset($a['start_date']) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $a['start_date']) ? CarbonImmutable::parse($a['start_date']) : null;
        $end = isset($a['end_date']) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $a['end_date']) ? CarbonImmutable::parse($a['end_date']) : null;
        $items = [];
        foreach ($result['data'] ?? [] as $tx) {
            $instant = CarbonImmutable::parse($tx['occurred_at']);
            if (($start !== null && $instant->lt($start)) || ($end !== null && $instant->gte($end))) {
                continue;
            }
            foreach ($shapes->movements($tx) as $movement) {
                if ((isset($a['tipo']) && $movement['tipo'] !== $a['tipo'])
                    || (isset($a['hucha_id']) && ($movement['hucha_id'] ?? null) !== self::id($a['hucha_id']) && $tx['kind'] === 'transfer')
                    || (($a['include_internal'] ?? true) === false && ($movement['es_interno'] ?? false))) {
                    continue;
                }
                $mark = $movement['renta'] ?? null;
                $count = $mark !== null && $mark !== 'no' ? ['tipo' => $mark, 'origen' => 'usuario']
                    : ($mark === null && isset($movement['renta_sugerida']) ? ['tipo' => $movement['renta_sugerida'], 'origen' => 'ia'] : null);
                if (isset($a['renta']) && ($count !== null) !== $a['renta']) {
                    continue;
                }
                $items[] = $movement + ['renta_cuenta' => $count];
            }
        }
        // Una página puede quedar corta por los filtros: sigue next_cursor hasta que sea null.
        $more = ($result['meta']['last_page'] ?? 1) > $page;

        return ['items' => array_slice($items, 0, max($limit, count($items))), 'next_cursor' => $more ? (string) ($page + 1) : null];
    }

    /**
     * Propuesta de revisión del Worker (categoría del catálogo, euros, evidence_movement_ids) al formato de la API.
     *
     * @return array<string, mixed>
     */
    private static function proposal(mixed $proposal, InternalApi $api): array
    {
        if (! is_array($proposal)) {
            throw new ToolFailure('Propuesta no válida.');
        }
        if (array_key_exists('category', $proposal)) {
            $proposal['category_id'] = FlowtShapes::categoryId($proposal['category'], self::categories($api)) ?? throw new ToolFailure('Categoría no válida');
            unset($proposal['category']);
        }
        if (isset($proposal['subscription_id'])) {
            $proposal['subscription_id'] = self::id($proposal['subscription_id']);
        }
        if (is_array($proposal['new_subscription'] ?? null)) {
            $subscription = $proposal['new_subscription'];
            $subscription['amount_minor'] = FlowtShapes::minor($subscription['amount'] ?? 0);
            $subscription['evidence_transaction_ids'] = array_values(array_unique(array_map(self::id(...), (array) ($subscription['evidence_movement_ids'] ?? []))));
            unset($subscription['amount'], $subscription['evidence_movement_ids']);
            $proposal['new_subscription'] = $subscription;
        }

        return $proposal;
    }

    /** @return array<string, mixed> */
    private static function walletInput(array $a, ?array $current = null): array
    {
        $body = [];
        if (isset($a['nombre'])) {
            $body['name'] = trim((string) $a['nombre']);
        }
        if (isset($a['tipo_aportacion']) || isset($a['valor_aportacion'])) {
            $type = $a['tipo_aportacion'] ?? array_flip(['fixed' => 'flat', 'percentage' => 'porcentaje', 'remainder' => 'resto'])[$current['allocation_type'] ?? 'fixed'] ?? 'flat';
            $value = (float) ($a['valor_aportacion'] ?? 0);
            $body['allocation_type'] = match ($type) {
                'porcentaje' => 'percentage', 'resto' => 'remainder', default => 'fixed'
            };
            $body['fixed_allocation_minor'] = $body['allocation_type'] === 'fixed' ? FlowtShapes::minor($value) : null;
            $body['allocation_basis_points'] = $body['allocation_type'] === 'percentage' ? (int) round($value * 100) : null;
        }
        if (array_key_exists('objetivo', $a)) {
            $body['goal_amount_minor'] = $a['objetivo'] === null || (float) $a['objetivo'] <= 0 ? null : FlowtShapes::minor($a['objetivo']);
        }
        if (isset($a['tope_objetivo'])) {
            $body['cap_at_goal'] = (bool) $a['tope_objetivo'];
        }
        if (isset($a['es_principal'])) {
            $body['wallet_type'] = $a['es_principal'] ? 'primary' : (($current['wallet_type'] ?? 'standard') === 'primary' ? 'standard' : ($current['wallet_type'] ?? 'standard'));
        } elseif ($current === null) {
            $body['wallet_type'] = 'standard';
        }

        return $body;
    }

    /** @return array<string, mixed> */
    private static function subscriptionInput(array $a, bool $partial = false): array
    {
        $body = [];
        foreach (['nombre' => 'name', 'dia_pago' => 'payment_day', 'categoria' => 'category', 'color' => 'color', 'fecha_inicio' => 'start_date', 'activa' => 'is_active'] as $from => $to) {
            if (array_key_exists($from, $a)) {
                $body[$to] = is_string($a[$from]) ? trim($a[$from]) : $a[$from];
            }
        }
        if (array_key_exists('importe', $a)) {
            $body['total_amount_minor'] = FlowtShapes::minor($a['importe']);
        }
        if (array_key_exists('mi_parte', $a)) {
            $body['user_amount_minor'] = $a['mi_parte'] === null ? null : FlowtShapes::minor($a['mi_parte']);
        }
        if (array_key_exists('frecuencia', $a)) {
            $body['frequency'] = FlowtShapes::frequencyToApi($a['frecuencia']);
        }
        if (array_key_exists('hucha_id', $a)) {
            $body['wallet_id'] = $a['hucha_id'] === null ? null : self::id($a['hucha_id']);
        }
        if (! $partial) {
            $body += ['frequency' => 'monthly', 'category' => 'otros', 'color' => '#8b5cf6', 'is_active' => true];
        }

        return $body;
    }
}
