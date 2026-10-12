<?php

namespace Platform\Identity\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Models\User;

class DisableUserCommand extends Command
{
    /** @var string */
    protected $signature = 'aether:user:disable {email : El correo electrónico de la cuenta}';

    /** @var string */
    protected $description = 'Deshabilita una cuenta e invalida sus sesiones.';

    public function handle(DisableUser $action): int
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
            $action->execute($user);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Cuenta deshabilitada correctamente.');

        return self::SUCCESS;
    }
}
