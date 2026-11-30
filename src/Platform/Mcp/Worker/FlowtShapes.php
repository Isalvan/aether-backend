<?php

namespace Platform\Mcp\Worker;

/**
 * Traduce los recursos de la API de Flowt a la forma que devolvía el Worker antiguo (documentos de Firestore en
 * español y en euros), igual que src/api/mappers.ts de la app Flowt. Un traspaso son dos patas, con los sufijos
 * «:out» e «:in» en el id, como en la app.
 */
class FlowtShapes
{
    public const OUT_LEG = ':out';

    public const IN_LEG = ':in';

    private const ALLOCATION = ['fixed' => 'flat', 'percentage' => 'porcentaje', 'remainder' => 'resto', 'none' => 'flat'];

    private const FREQUENCY = ['monthly' => 'mensual', 'quarterly' => 'trimestral', 'semiannual' => 'semestral', 'annual' => 'anual'];

    public const RENTA = ['interest' => 'intereses', 'dividends' => 'dividendos', 'investment_sale' => 'venta_inversion',
        'investment_purchase' => 'compra_inversion', 'pension' => 'pension', 'donation' => 'donativo', 'union_fee' => 'sindicato',
        'professional_fee' => 'colegio', 'rent' => 'alquiler', 'other' => 'otro'];

    /** @param array<string, array<string, mixed>> $wallets  id => cartera de la API
     * @param  array<string, array<string, mixed>>  $categories  id => categoría de la API
     */
    public function __construct(private array $wallets = [], private array $categories = []) {}

    /** @param list<array<string, mixed>> $wallets
     * @param  list<array<string, mixed>>  $categories
     */
    public static function with(array $wallets, array $categories): self
    {
        return new self(array_column($wallets, null, 'id'), array_column($categories, null, 'id'));
    }

    public static function euros(int|float|null $minor): float
    {
        return round(((int) $minor) / 100, 2);
    }

    public static function eurosOrNull(int|float|null $minor): ?float
    {
        return $minor === null ? null : self::euros($minor);
    }

    /** Euros del Worker a céntimos de la API. */
    public static function minor(mixed $euros): int
    {
        return (int) round(((float) $euros) * 100);
    }

    /** El id de la API detrás de un movimiento (una pata de traspaso lleva sufijo). */
    public static function transactionId(string $movementId): string
    {
        return (string) preg_replace('/:(out|in)$/', '', $movementId);
    }

    /** Una categoría del sistema se ve con su código del catálogo de Flowt; una propia, con su id. */
    public static function categoryKey(array $category): string
    {
        return is_string($category['code'] ?? null) ? $category['code'] : (string) $category['id'];
    }

    /** @param list<array<string, mixed>> $categories */
    public static function categoryId(?string $key, array $categories): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }
        foreach ($categories as $category) {
            if (($category['code'] ?? null) === $key || $category['id'] === $key) {
                return $category['id'];
            }
        }

        return null;
    }

    public static function tipo(string $kind): string
    {
        return match ($kind) {
            'income' => 'ingreso', 'expense' => 'gasto', 'both' => 'ambos', default => $kind,
        };
    }

    /** @return array{id: string, label: string, tipo: string} */
    public static function category(array $category): array
    {
        return ['id' => self::categoryKey($category), 'label' => $category['label'], 'tipo' => self::tipo($category['kind'])];
    }

    private static function renta(?string $mark): ?string
    {
        return $mark === 'none' ? 'no' : (self::RENTA[$mark ?? ''] ?? null);
    }

    /**
     * Un movimiento de la API: uno en Flowt, o dos patas si es un traspaso.
     *
     * @param  array<string, mixed>  $tx
     * @return list<array<string, mixed>>
     */
    public function movements(array $tx): array
    {
        $category = is_array($tx['category'] ?? null) ? ($this->categories[$tx['category']['id']] ?? $tx['category']) : null;
        $renta = self::renta($tx['tax']['user_mark'] ?? null);
        $suggested = self::RENTA[$tx['tax']['suggested'] ?? ''] ?? null;
        $base = array_filter([
            'concepto' => $tx['concept'],
            'original_concept' => $tx['original_concept'] ?? null,
            'fecha_operacion' => $tx['occurred_at'],
            'created_at' => $tx['created_at'] ?? null,
            'updated_at' => $tx['updated_at'] ?? null,
            'moneda' => $tx['currency'],
            'banco' => $tx['financial_account']['name'] ?? null,
            'suscripcion_id' => $tx['subscription']['id'] ?? null,
            'categoria' => $category !== null ? self::categoryKey($category) : null,
            'renta' => $renta,
            'renta_sugerida' => $suggested,
            'renta_revisada' => ($tx['tax']['suggested'] ?? null) !== null || ($tx['tax']['user_mark'] ?? null) !== null ? true : null,
            'duplicados_descartados' => ($tx['dismissed_duplicate_ids'] ?? []) ?: null,
            'compensaciones_descartadas' => ($tx['dismissed_compensation_ids'] ?? []) ?: null,
            'ticket' => is_array($tx['receipt'] ?? null) ? self::ticket($tx['receipt']) : null,
            'notas' => $tx['notes'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
        $entries = $tx['entries'] ?? [];
        $isCash = fn (?string $wallet): bool => ($this->wallets[$wallet ?? '']['wallet_type'] ?? null) === 'cash';

        if ($tx['kind'] === 'transfer') {
            $out = collect($entries)->first(fn (array $entry): bool => $entry['amount_minor'] < 0);
            $in = collect($entries)->first(fn (array $entry): bool => $entry['amount_minor'] > 0);
            $shared = $base + ['importe' => self::euros($tx['amount_minor']), 'es_interno' => true, 'transfer_id' => $tx['id']];

            return [
                ['id' => $tx['id'].self::OUT_LEG, 'tipo' => 'gasto', ...$shared, 'hucha_id' => $out['wallet_id'] ?? null, 'es_metalico' => $isCash($out['wallet_id'] ?? null)],
                ['id' => $tx['id'].self::IN_LEG, 'tipo' => 'ingreso', ...$shared, 'hucha_id' => $in['wallet_id'] ?? null, 'es_metalico' => $isCash($in['wallet_id'] ?? null)],
            ];
        }
        $net = array_sum(array_column($entries, 'amount_minor'));
        $tipo = $tx['kind'] === 'income' || ($tx['kind'] === 'adjustment' && $net > 0) ? 'ingreso' : 'gasto';
        $movement = ['id' => $tx['id'], 'tipo' => $tipo, ...$base, 'importe' => self::euros($tx['amount_minor'])];
        if (count($entries) === 1) {
            $movement['hucha_id'] = $entries[0]['wallet_id'];
        }
        $movement['es_metalico'] = $entries !== [] && collect($entries)->every(fn (array $entry): bool => $isCash($entry['wallet_id']));
        if ($tx['kind'] === 'adjustment' || ($tx['is_internal'] ?? false)) {
            $movement['es_interno'] = true;
        }
        if ($category === null && is_array($tx['suggested_category'] ?? null)) {
            $suggestedCategory = $this->categories[$tx['suggested_category']['id']] ?? $tx['suggested_category'];
            $movement['categoria_sugerida'] = self::categoryKey($suggestedCategory);
            $movement['categoria_confianza'] = $tx['suggested_category']['confidence'] ?? 'baja';
        }
        if ($tipo === 'ingreso' && $tx['kind'] === 'income' && $entries !== []) {
            $movement['reparto_aplicado'] = ['saldos' => array_map(fn (int $minor): float => self::euros($minor), array_column($entries, 'amount_minor', 'wallet_id')), 'deudas' => (object) []];
        }
        $compensations = $tx['compensations'] ?? [];
        if ($compensations !== []) {
            if ($tipo === 'ingreso') {
                $movement['compensaciones_destinos'] = array_map(fn (array $c): array => ['gasto_id' => $c['transaction_id'], 'importe' => self::euros($c['amount_minor'])], $compensations);
            } else {
                $movement['compensado_por_detalles'] = array_map(fn (array $c): array => ['ingreso_id' => $c['transaction_id'], 'importe' => self::euros($c['amount_minor'])], $compensations);
                $movement['importe_neto'] = self::euros($tx['net_amount_minor'] ?? $tx['amount_minor']);
            }
        }
        if (($tx['status'] ?? 'posted') === 'voided') {
            $movement['anulado'] = true;
        }

        return [$movement];
    }

    /** @return array<string, mixed> */
    public static function ticket(array $receipt): array
    {
        return array_filter([
            'comercio' => $receipt['merchant'] ?? null,
            'lineas' => array_map(fn (array $line): array => array_filter(['d' => $line['description'], 'i' => self::euros($line['amount_minor']),
                'p' => ($line['people'] ?? []) ?: null], fn (mixed $value): bool => $value !== null), $receipt['lines'] ?? []),
            'personas' => ($receipt['people'] ?? []) === [] ? null : array_map(fn (array $person): array => array_filter(['nombre' => $person['name'],
                'importe' => self::euros($person['amount_minor'] ?? 0), 'yo' => ($person['is_me'] ?? false) ? true : null], fn (mixed $value): bool => $value !== null), $receipt['people']),
        ], fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> */
    public static function hucha(array $wallet): array
    {
        return [
            'id' => $wallet['id'], 'nombre' => $wallet['name'], 'saldo_acumulado' => self::euros($wallet['balance_minor'] ?? 0),
            'objetivo' => self::eurosOrNull($wallet['goal_amount_minor'] ?? null),
            'tipo_aportacion' => self::ALLOCATION[$wallet['allocation_type'] ?? 'none'] ?? 'flat',
            'valor_aportacion' => match ($wallet['allocation_type'] ?? null) {
                'fixed' => self::euros($wallet['fixed_allocation_minor'] ?? 0), 'percentage' => ($wallet['allocation_basis_points'] ?? 0) / 100, default => 0,
            },
            'orden' => $wallet['sort_order'] ?? 0,
            'es_principal' => $wallet['wallet_type'] === 'primary', 'es_suscripciones' => $wallet['wallet_type'] === 'subscriptions',
            'es_metalico' => $wallet['wallet_type'] === 'cash', 'es_interno' => $wallet['wallet_type'] === 'internal',
            'activa' => $wallet['is_active'] ?? true, 'tope_objetivo' => $wallet['cap_at_goal'] ?? false,
            'extra_importe' => self::eurosOrNull($wallet['extra_allocation_minor'] ?? null), 'extra_meses' => $wallet['extra_allocation_months'] ?? null,
            'subsanar_con' => $wallet['top_up_source_wallet_id'] ?? null, 'subsanar_hasta' => self::euros($wallet['top_up_target_minor'] ?? 0),
            'deuda_pendiente' => is_array($wallet['debt'] ?? null) ? self::euros($wallet['debt']['outstanding_minor'] ?? 0) : 0,
            'deuda_con' => $wallet['debt']['lender_wallet_id'] ?? null,
            'deuda_cuota' => self::eurosOrNull($wallet['debt_installment_minor'] ?? null),
            'created_at' => $wallet['created_at'] ?? null, 'updated_at' => $wallet['updated_at'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public static function suscripcion(array $subscription): array
    {
        return [
            'id' => $subscription['id'], 'nombre' => $subscription['name'], 'importe' => self::euros($subscription['total_amount_minor']),
            'mi_parte' => self::eurosOrNull($subscription['user_amount_minor'] ?? null),
            'frecuencia' => self::FREQUENCY[$subscription['frequency']] ?? $subscription['frequency'],
            'fecha_inicio' => $subscription['start_date'] ?? null, 'dia_pago' => $subscription['payment_day'],
            'categoria' => $subscription['category'] ?? null, 'color' => $subscription['color'] ?? null,
            'activa' => $subscription['is_active'],
            'cancelando' => ($subscription['cancel_effective_date'] ?? null) !== null && ($subscription['effectively_active'] ?? false),
            'cancel_at' => $subscription['cancel_effective_date'] ?? null, 'hucha_id' => $subscription['wallet_id'] ?? null,
            'created_at' => $subscription['created_at'] ?? null, 'updated_at' => $subscription['updated_at'] ?? null,
            'monthly_cost' => self::euros($subscription['monthly_equivalent_minor'] ?? 0),
            'next_charge' => $subscription['next_charge_date'] ?? null,
        ];
    }

    public static function frequencyToApi(string $frecuencia): string
    {
        return array_flip(self::FREQUENCY)[$frecuencia] ?? $frecuencia;
    }

    /** Un correo en revisión, como correos_pendientes. */
    public static function pendingEmail(array $email): array
    {
        return array_filter([
            'id' => $email['id'], 'email_id' => $email['gmail_message_id'] ?? null,
            'cuerpo' => $email['body'] ?? $email['subject'] ?? '', 'fecha_envio' => $email['received_at'] ?? $email['created_at'] ?? null,
            'motivo' => $email['error_reason'] ?? 'Revisión manual', 'procesado' => false, 'banco' => $email['sender'] ?? null,
            'asunto' => $email['subject'] ?? null, 'created_at' => $email['created_at'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** Un correo procesado, como correos_historico. */
    public static function historyEmail(array $email): array
    {
        return array_filter([
            'id' => $email['id'], 'email_id' => $email['gmail_message_id'] ?? null,
            'cuerpo' => $email['body'] ?? $email['subject'] ?? '', 'fecha_envio' => $email['received_at'] ?? $email['created_at'] ?? null,
            'movimientos_generados' => $email['transaction_ids'] ?? [], 'banco' => $email['sender'] ?? null,
            'asunto' => $email['subject'] ?? null, 'created_at' => $email['created_at'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
