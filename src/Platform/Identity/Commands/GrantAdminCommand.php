<?php

namespace Platform\Identity\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Platform\Identity\Actions\ChangeUserRole;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Models\User;

class GrantAdminCommand extends Command
{
    /** @var string */
    protected $signature = 'aether:admin:grant {email : El correo electrónico de la cuenta}';

    /** @var string */
    protected $description = 'Concede el rol de administrador de una cuenta existente y activa.';

    public function handle(ChangeUserRole $action): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $validator = Validator::make(['email' => $email], [
            'email' => ['required', 'email'],
        ]);

        if ($validator->fails()) {
            $this->error('El correo electrónico proporcionado no es válido.');

            return self::FAILURE;
        }

        $user = User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->first()
            ?? User::onlyTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first();

        if ($user === null) {
            $this->error('La cuenta no existe.');

            return self::FAILURE;
        }

        try {
            $action->execute($user, UserRole::ADMIN, requireActive: true);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Rol de administrador concedido correctamente.');

        return self::SUCCESS;
    }
}
