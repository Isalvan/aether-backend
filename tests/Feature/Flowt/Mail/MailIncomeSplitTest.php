<?php

use Carbon\CarbonImmutable;
use Flowt\Categories\Models\Category;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\Models\WalletExtraApplication;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10T19:30:00Z'));
    [$this->gmail, $this->parser] = mailDoubles();
    $this->owner = flowtUser();
    mailConfigure($this->owner);
    // Reglas y saldos previos sintéticos, con la misma forma que las huchas reales.
    $this->savings = flowtWallet($this->owner, ['name' => 'Ahorros', 'allocation_type' => 'remainder', 'sort_order' => 1]);
    $this->personal = flowtWallet($this->owner, ['name' => 'Personal', 'wallet_type' => 'primary', 'allocation_type' => 'fixed',
        'fixed_allocation_minor' => 20000, 'extra_allocation_minor' => 10000, 'extra_allocation_months' => [8, 12], 'sort_order' => 2]);
    $this->subscriptions = flowtWallet($this->owner, ['name' => 'Suscripciones', 'wallet_type' => 'subscriptions', 'allocation_type' => 'fixed',
        'fixed_allocation_minor' => 5000, 'goal_amount_minor' => 5000, 'cap_at_goal' => true, 'sort_order' => 3]);
    $this->reserve = flowtWallet($this->owner, ['name' => 'Intocable', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 50000,
        'goal_amount_minor' => 400000, 'cap_at_goal' => true, 'sort_order' => 4]);
    flowtPosted($this->owner, 'income', 360000, [$this->reserve->id => 360000]);
});

function incomeNotice(object $test, array $movements): void
{
    $amounts = implode(' y ', array_map(fn (array $movement): string => str_replace('.', ',', $movement['amount']).' EUR', $movements));
    $test->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', 'hilo', 'avisos@banco.example.test', 'Ingreso', CarbonImmutable::now('UTC'), 'Ha recibido '.$amounts.'.', true,
    );
    $test->parser->movements = array_map(fn (array $movement): array => mailExtraction(['kind' => 'income', ...$movement]), $movements);
    $test->artisan('flowt:mail:sync')->assertSuccessful();
}

/** @return array<string, int> */
function mailSplit(string $concept): array
{
    return Transaction::query()->where('source', 'email')->where('concept', $concept)->sole()->entries()->pluck('amount_minor', 'wallet_id')->all();
}

it('FLOWT-REPARTO-1: la nómina del correo se reparte entre las huchas, con su extra del mes', function (string $concept, ?string $code) {
    $category = $code === null ? null : Category::query()->whereNull('user_id')->where('code', $code)->sole()->id;
    incomeNotice($this, [['amount' => '1300.00', 'description' => $concept, 'category_id' => $category, 'category_confidence' => 'alta']]);

    expect(mailSplit($concept))->toEqual([
        $this->personal->id => 30000, $this->subscriptions->id => 5000, $this->reserve->id => 40000, $this->savings->id => 55000,
    ])->and(WalletExtraApplication::query()->sole()->only(['wallet_id', 'month']))->toBe(['wallet_id' => $this->personal->id, 'month' => '2026-12'])
        ->and(BankEmail::query()->sole()->status)->toBe('processed');
})->with([
    'por la categoría que propone el lector' => ['Abono mensual', 'nomina'],
    'por el concepto' => ['Nómina', null],
]);

it('FLOWT-REPARTO-1: otro ingreso se reparte sin la extra de nómina', function () {
    $category = Category::query()->whereNull('user_id')->where('code', 'reembolsos')->sole()->id;
    incomeNotice($this, [['amount' => '1300.00', 'description' => 'Nómina devuelta', 'category_id' => $category, 'category_confidence' => 'alta']]);

    expect(mailSplit('Nómina devuelta'))->toEqual([
        $this->personal->id => 20000, $this->subscriptions->id => 5000, $this->reserve->id => 40000, $this->savings->id => 65000,
    ])->and(WalletExtraApplication::query()->count())->toBe(0);
});

it('FLOWT-REPARTO-1: un ingreso pequeño se queda en Personal, la primera hucha con aportación fija', function () {
    incomeNotice($this, [['amount' => '43.47', 'description' => 'Bizum']]);
    expect(mailSplit('Bizum'))->toEqual([$this->personal->id => 4347]);
});

it('FLOWT-REPARTO-1: dos ingresos del mismo correo respetan juntos el tope y no repiten la extra', function () {
    incomeNotice($this, [['amount' => '1300.00', 'description' => 'Nómina'], ['amount' => '1000.00', 'description' => 'Nómina atrasos']]);
    expect(mailSplit('Nómina atrasos'))->toEqual([$this->personal->id => 20000, $this->subscriptions->id => 5000, $this->savings->id => 75000])
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $this->reserve->id))->toBe(400000);
});

it('FLOWT-REPARTO-1: una hucha con deuda devuelve primero, y se apunta', function () {
    $loan = flowtPosted($this->owner, 'transfer', 3000, [$this->savings->id => -3000, $this->personal->id => 3000]);
    WalletDebtEntry::query()->create(['user_id' => $this->owner->id, 'transaction_id' => $loan->id,
        'borrower_wallet_id' => $this->personal->id, 'lender_wallet_id' => $this->savings->id, 'amount_minor' => 3000]);
    incomeNotice($this, [['amount' => '100.00', 'description' => 'Bizum']]);
    expect(mailSplit('Bizum'))->toEqual([$this->savings->id => 3000, $this->personal->id => 7000])
        ->and((int) WalletDebtEntry::query()->sum('amount_minor'))->toBe(0);
});

it('FLOWT-REPARTO-1: al aprobar un correo a mano se reparte, salvo que elijas la hucha', function (bool $chosen) {
    $email = mailRecord($this->owner);
    mailLogin($this, $this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [
        mailCorrection(['kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => 130000, ...($chosen ? ['wallet_id' => $this->savings->id] : [])]),
    ]])->assertOk();
    expect(mailSplit('Nómina'))->toEqual($chosen ? [$this->savings->id => 130000] : [
        $this->personal->id => 30000, $this->subscriptions->id => 5000, $this->reserve->id => 40000, $this->savings->id => 55000,
    ]);
})->with(['sin hucha' => [false], 'con hucha' => [true]]);

it('FLOWT-REPARTO-1: no reparte entre las huchas de otra persona', function () {
    $other = flowtUser();
    $foreign = flowtWallet($other, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 1000]);
    incomeNotice($this, [['amount' => '1300.00', 'description' => 'Nómina']]);
    expect(app(WalletBalances::class)->forWallet($other->id, $foreign->id))->toBe(0)
        ->and(array_sum(mailSplit('Nómina')))->toBe(130000);
});

it('FLOWT-REPARTO-1: si los porcentajes pasan del 100 %, el correo queda en revisión y no apunta nada', function () {
    flowtWallet($this->owner, ['allocation_type' => 'percentage', 'allocation_basis_points' => 6000]);
    flowtWallet($this->owner, ['allocation_type' => 'percentage', 'allocation_basis_points' => 6000]);
    incomeNotice($this, [['amount' => '1300.00', 'description' => 'Nómina']]);
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review')->and($email->error_reason)->toContain('100 %')
        ->and(Transaction::query()->where('source', 'email')->count())->toBe(0);
});
