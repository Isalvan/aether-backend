<?php

namespace Flowt\Overview;

use Carbon\CarbonImmutable;
use Flowt\Mail\Models\BankEmail;
use Flowt\Settings\Models\FlowtSettings;
use Flowt\Subscriptions\Http\SubscriptionResource;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Subscriptions\SubscriptionCalendar;
use Flowt\Subscriptions\SubscriptionMath;
use Flowt\Transactions\TransactionSummary;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Platform\Accounts\Models\UserPreference;

/**
 * Foto del estado de Flowt para un asistente o un panel: carteras activas con saldo y deuda, ingresos y gastos
 * del mes natural en curso y del anterior, categorías con más gasto del mes, suscripciones y correos por revisar.
 */
class FlowtOverview
{
    public const UPCOMING_DAYS = 7;

    public function __construct(private WalletBalances $balances, private WalletDebts $debts, private TransactionSummary $summary) {}

    /** @return array<string, mixed> */
    public function forUser(string $userId): array
    {
        $timezone = UserPreference::forUser($userId)->timezone;
        $base = FlowtSettings::forUser($userId)->base_currency;
        $today = CarbonImmutable::now($timezone)->startOfDay();

        $balances = $this->balances->forUser($userId);
        $debts = $this->debts->forUser($userId);
        $wallets = Wallet::query()->where('user_id', $userId)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->orderBy('id')->get();
        $walletTotals = [];
        foreach ($wallets as $wallet) {
            $walletTotals[$wallet->currency] = WalletBalances::sum([$walletTotals[$wallet->currency] ?? 0, $balances[$wallet->id] ?? 0]);
        }
        ksort($walletTotals);

        $currentMonth = $this->summary->between($userId, $today->startOfMonth()->toDateString(), $today->toDateString(), 'category');
        $previousStart = $today->startOfMonth()->subMonthNoOverflow();
        $previousMonth = $this->summary->between($userId, $previousStart->toDateString(), $previousStart->endOfMonth()->toDateString());

        $todayString = SubscriptionCalendar::today($userId);
        $limit = $today->addDays(self::UPCOMING_DAYS)->toDateString();
        $active = Subscription::query()->where('user_id', $userId)->with('wallet')->orderBy('name')->orderBy('id')->get()
            ->filter(fn (Subscription $subscription): bool => SubscriptionMath::isEffectivelyActive($subscription, $todayString));
        $upcoming = $active->map(fn (Subscription $subscription): array => SubscriptionResource::make($subscription, $todayString))
            ->filter(fn (array $subscription): bool => is_string($subscription['next_charge_date']) && $subscription['next_charge_date'] <= $limit)
            ->sortBy('next_charge_date')
            ->map(fn (array $subscription): array => [
                'id' => $subscription['id'], 'name' => $subscription['name'], 'next_charge_date' => $subscription['next_charge_date'],
                'amount_minor' => $subscription['user_amount_minor'] ?? $subscription['total_amount_minor'], 'currency' => $subscription['currency'],
            ])->values()->all();

        return [
            'today' => $today->toDateString(), 'timezone' => $timezone, 'base_currency' => $base,
            'wallets' => $wallets->map(fn (Wallet $wallet): array => [
                'id' => $wallet->id, 'name' => $wallet->name, 'currency' => $wallet->currency, 'wallet_type' => $wallet->wallet_type,
                'balance_minor' => $balances[$wallet->id] ?? 0, 'goal_amount_minor' => $wallet->goal_amount_minor,
                'debt' => isset($debts[$wallet->id]) ? $debts[$wallet->id] : null,
            ])->all(),
            'wallet_totals' => array_map(fn (string $currency, int $total): array => ['currency' => $currency, 'balance_minor' => $total], array_keys($walletTotals), $walletTotals),
            'current_month' => ['from' => $currentMonth['from'], 'to' => $currentMonth['to'], 'totals' => $currentMonth['totals'],
                'top_expense_categories' => array_slice(array_values(array_filter($currentMonth['groups'], fn (array $group): bool => $group['expense_minor'] > 0)), 0, 5)],
            'previous_month' => ['from' => $previousMonth['from'], 'to' => $previousMonth['to'], 'totals' => $previousMonth['totals']],
            'subscriptions' => [
                'count_active' => $active->count(),
                'monthly_total_minor' => SubscriptionMath::monthlyTotalMinor($active->where('currency', $base)),
                'upcoming' => $upcoming,
            ],
            'bank_emails_needing_review' => BankEmail::query()->where('user_id', $userId)->where('status', 'needs_review')->count(),
        ];
    }
}
