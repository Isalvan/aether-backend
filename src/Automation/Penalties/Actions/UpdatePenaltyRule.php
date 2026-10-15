<?php

namespace Automation\Penalties\Actions;

use Automation\Penalties\Exceptions\InvalidPenaltyRule;
use Automation\Penalties\Models\PenaltyRule;
use Carbon\CarbonImmutable;
use Flowt\Contracts\WalletDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class UpdatePenaltyRule
{
    public function __construct(private WalletDirectory $wallets, private NotifyChange $notify) {}

    /** @param array{enabled?: bool, amount_minor?: int, currency?: string, source_wallet_id?: string|null, target_wallet_id?: string|null} $data */
    public function execute(User $user, array $data): PenaltyRule
    {
        return DB::transaction(function () use ($user, $data): PenaltyRule {
            // Serializa también la creación inicial y la evaluación de eventos de esta cuenta.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $rule = PenaltyRule::forUser($user->id);
            $wasEnabled = $rule->enabled;
            $rule->fill($data);
            $errors = [];
            if ($rule->amount_minor < 1 || $rule->amount_minor > 100000) {
                $errors['amount_minor'] = ['El importe debe estar entre 1 y 100000 unidades menores.'];
            }
            if (preg_match('/^[A-Z]{3}$/D', $rule->currency) !== 1) {
                $errors['currency'] = ['La divisa debe tener tres letras mayúsculas.'];
            }
            foreach (['source_wallet_id', 'target_wallet_id'] as $field) {
                $id = $rule->{$field};
                // Desactivar sigue siendo posible aunque una cartera configurada haya dejado de existir.
                if (! $rule->enabled && ! array_key_exists($field, $data) && ! array_key_exists('currency', $data)) {
                    continue;
                }
                if ($id === null && ! $rule->enabled) {
                    continue;
                }
                if ($id !== null && ! Str::isUuid($id)) {
                    $errors[$field] = ['La cartera debe tener un UUID válido.'];

                    continue;
                }
                if ($id !== null) {
                    $id = strtolower($id);
                    $rule->{$field} = $id;
                }
                $wallet = $id === null ? null : $this->wallets->findForUser($user->id, $id);
                if ($wallet === null || ! $wallet['is_active']) {
                    $errors[$field] = ['La cartera no existe o no está disponible.'];
                } elseif ($wallet['currency'] !== $rule->currency) {
                    $errors[$field] = ['La divisa de la cartera debe coincidir con la de la regla.'];
                }
            }
            if ($rule->source_wallet_id !== null && $rule->source_wallet_id === $rule->target_wallet_id) {
                $errors['target_wallet_id'] = ['Las carteras de origen y destino deben ser distintas.'];
            }
            if ($errors !== []) {
                throw new InvalidPenaltyRule($errors);
            }
            if ($rule->enabled && ! $wasEnabled) {
                $rule->fill(['activated_at' => now()->utc(),
                    'activation_week_start' => CarbonImmutable::now(UserPreference::forUser($user->id)->timezone)->startOfWeek()->toDateString()]);
            }
            $rule->save();
            $this->notify->execute($user->id, 'automation', 'penalty-rule', 'updated', [$rule->id]);

            return $rule;
        });
    }
}
