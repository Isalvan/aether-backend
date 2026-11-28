<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class CompletePasswordReset
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(string $email, string $token, string $password, ?string $ipAddress = null): void
    {
        $email = strtolower(trim($email));

        // Mismo trabajo de hash incluso sin cuenta o token; nunca se devuelve el motivo del rechazo.
        $dummyHash = Hash::make(Str::random(64));

        DB::transaction(function () use ($email, $token, $password, $ipAddress, $dummyHash): void {
            $account = User::where('email', $email)->lockForUpdate()->first();
            $reset = DB::table(config('auth.passwords.users.table'))->where('email', $email)->lockForUpdate()->first();
            $matches = Hash::check($token, $reset->token ?? $dummyHash);

            // Comprobación propia: platform manda incluso si el broker ya está resuelto con otro TTL.
            $unexpired = isset($reset->created_at)
                && Carbon::parse($reset->created_at)
                    ->addMinutes((int) config('platform.auth.password_reset_ttl_minutes'))
                    ->isFuture();

            if ($account === null || ! $account->isActive() || ! $matches || ! $unexpired || ($reset->user_id ?? null) !== $account->getKey()) {
                throw ValidationException::withMessages([
                    'token' => ['Los datos de restablecimiento no son válidos.'],
                ]);
            }

            $account->password = $password;
            $account->remember_token = Str::random(60);
            $account->session_version++;
            $account->save();
            // Los tokens MCP no sobreviven a un cambio de credenciales ni a la baja de la cuenta.
            $account->tokens()->delete();

            Password::broker('users')->deleteToken($account);
            $this->audit->execute('identity.user.password_reset_completed', null, $account, ipAddress: $ipAddress);
        });
    }
}
