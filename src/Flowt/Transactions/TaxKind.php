<?php

namespace Flowt\Transactions;

use Flowt\Transactions\Models\Transaction;

/**
 * Tipos de la marca «Renta»: lo que importa de un movimiento para la declaración del IRPF.
 * El mismo catálogo que usa Flowt (tracker-backend/prompts/renta.json), con identificadores en inglés.
 */
enum TaxKind: string
{
    case Interest = 'interest';
    case Dividends = 'dividends';
    case InvestmentSale = 'investment_sale';
    case InvestmentPurchase = 'investment_purchase';
    case Pension = 'pension';
    case Donation = 'donation';
    case UnionFee = 'union_fee';
    case ProfessionalFee = 'professional_fee';
    case Rent = 'rent';
    case Other = 'other';

    /** Valor de la marca del usuario que descarta la propuesta de la IA. */
    public const NONE = 'none';

    public function label(): string
    {
        return match ($this) {
            self::Interest => 'Intereses de cuentas',
            self::Dividends => 'Dividendos',
            self::InvestmentSale => 'Venta de acciones, fondos o cripto',
            self::InvestmentPurchase => 'Compra de acciones, fondos o cripto',
            self::Pension => 'Aportación a plan de pensiones',
            self::Donation => 'Donativo a ONG o fundación',
            self::UnionFee => 'Cuota sindical',
            self::ProfessionalFee => 'Cuota de colegio profesional',
            self::Rent => 'Alquiler de tu vivienda',
            self::Other => 'Otro dato para la Renta',
        };
    }

    /** Apartado de la declaración donde va. */
    public function section(): string
    {
        return match ($this) {
            self::Interest, self::Dividends => 'Rendimientos del capital mobiliario',
            self::InvestmentSale => 'Ganancias y pérdidas patrimoniales',
            self::InvestmentPurchase => 'Ganancias y pérdidas patrimoniales (precio de compra)',
            self::Pension => 'Reducciones de la base imponible',
            self::Donation => 'Deducción por donativos',
            self::UnionFee, self::ProfessionalFee => 'Gastos deducibles del trabajo',
            self::Rent => 'Deducciones autonómicas',
            self::Other => 'Otros',
        };
    }

    /** Descripción en inglés para el prompt de Gemini. */
    public function hint(): string
    {
        return match ($this) {
            self::Interest => 'interest paid on bank accounts, savings or deposits',
            self::Dividends => 'dividends or fund distributions received',
            self::InvestmentSale => 'money received from selling shares, ETFs, funds or crypto',
            self::InvestmentPurchase => 'purchases of shares, ETFs, funds or crypto, including savings plans',
            self::Pension => 'contributions to a pension plan',
            self::Donation => 'donations or membership fees to NGOs, foundations or charities',
            self::UnionFee => 'trade union fees',
            self::ProfessionalFee => 'mandatory professional association fees (colegio profesional)',
            self::Rent => "rent paid for the user's own home",
            self::Other => 'other clearly tax-relevant items: public grants or benefits, unemployment benefit, prizes, rental income received, energy-efficiency home works, electric vehicle or charger purchases',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $kind): string => $kind->value, self::cases());
    }

    /** Instrucción común a la extracción de correos y a la revisión del histórico. */
    public static function prompt(): string
    {
        $kinds = implode('; ', array_map(fn (self $kind): string => $kind->value.' ('.$kind->hint().')', self::cases()));

        return 'tax_kind: lo que importa del movimiento para la declaración del IRPF español, o none. Tipos: '.$kinds.'. '
            .'Úsalo solo si el comercio, el pagador o el concepto lo muestran claramente. Compras corrientes, nómina, Bizum entre personas, '
            .'reembolsos, traspasos y todo lo dudoso son none: el usuario revisa cada marca y puede añadir las que falten.';
    }

    /** Lo que cuenta el movimiento para la Renta: la marca del usuario manda; si no hay, la propuesta de la IA. */
    public static function effective(Transaction $transaction): ?self
    {
        if ($transaction->tax_kind !== null) {
            return self::tryFrom($transaction->tax_kind);
        }
        if (! in_array($transaction->kind, [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE], true)) {
            return null;
        }

        return $transaction->suggested_tax_kind === null ? null : self::tryFrom($transaction->suggested_tax_kind);
    }
}
