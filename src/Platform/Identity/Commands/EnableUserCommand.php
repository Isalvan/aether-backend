<?php

namespace Platform\Identity\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Platform\Identity\Actions\EnableUser;
use Platform\Identity\Models\User;

class EnableUserCommand extends Command
{
    /** @var string */
    protected $signature = 'aether:user:enable {email : El correo electrónico de la cuenta}';

    /** @var string */
    protected $description = 'Habilita una cuenta deshabilitada sin recuperar sus sesiones anteriores.';

    public function handle(EnableUser $action): int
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

        $this->info('Cuenta habilitada correctamente.');

        return self::SUCCESS;
    }
}
