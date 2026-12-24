<?php

namespace Flowt\Overview;

use Carbon\CarbonImmutable;

/** Cuadro de Flowt en el Hub (docs/ecosistema/cuadro-del-hub.md). */
class HubCard
{
    private const SYMBOLS = ['EUR' => '€', 'USD' => '$', 'GBP' => '£'];

    public function __construct(private FlowtOverview $overview) {}

    /** @return array<string, mixed> */
    public function forUser(string $userId): array
    {
        $overview = $this->overview->forUser($userId);
        $today = CarbonImmutable::parse($overview['today'], 'UTC')->locale('es');
        $base = $overview['base_currency'];
        $spent = array_column($overview['current_month']['totals'], 'expense_minor', 'currency')[$base] ?? 0;

        $card = [
            'version' => 1,
            'look' => ['background' => ['#e6eaff'], 'ink' => '#0f131b', 'button' => '#4338ca', 'button_ink' => '#ffffff',
                'title_font' => 'plain', 'size' => 'normal', 'art' => '/hub/flowt.webp'],
            'label' => 'Gastado en '.$today->monthName,
            'title' => $this->money($spent, $base),
            'title_private' => true,
        ];

        // Ya vienen ordenadas por fecha y limitadas a los próximos 7 días.
        $charge = $overview['subscriptions']['upcoming'][0] ?? null;
        if ($charge !== null) {
            $date = CarbonImmutable::parse($charge['next_charge_date'], 'UTC')->locale('es');
            $when = match ((int) $today->diffInDays($date)) {
                0 => 'Hoy',
                1 => 'Mañana',
                default => 'El '.$date->dayName,
            };
            $card['notes'] = [['text' => $when.', '.$charge['name'].': '.$this->money($charge['amount_minor'], $charge['currency']), 'private' => true]];
        }

        $emails = $overview['bank_emails_needing_review'];
        $card['action'] = $emails > 0
            ? ['label' => 'Revisar '.$emails.($emails === 1 ? ' correo' : ' correos'), 'path' => '/correos']
            : ['label' => 'Abrir', 'path' => '/'];

        return $card;
    }

    /** Formato español sin intl, que la imagen de producción no instala. */
    private function money(int $minor, string $currency): string
    {
        return number_format($minor / 100, 2, ',', '.').' '.(self::SYMBOLS[$currency] ?? $currency);
    }
}
