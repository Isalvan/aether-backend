<?php

namespace Platform\Identity\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Platform\Applications\Models\Application;
use Platform\Identity\Actions\CreateInvitation;

class InviteUserCommand extends Command
{
    /**
     * El nombre y firma del comando Artisan.
     *
     * @var string
     */
    protected $signature = 'aether:invite 
                            {email : El correo electrónico a invitar} 
                            {--days= : Días hasta la expiración de la invitación (por defecto 7)}
                            {--app=* : Clave de una aplicación que se concede al aceptarla (repetible)}';

    /**
     * Descripción del comando.
     *
     * @var string
     */
    protected $description = 'Genera una invitación de un solo uso vinculada a un correo electrónico sin crear cuenta de usuario.';

    public function handle(CreateInvitation $createInvitation): int
    {
        $email = (string) $this->argument('email');
        $daysInput = $this->option('days');
        $days = $daysInput !== null ? (int) $daysInput : null;

        $validator = Validator::make(['email' => $email], [
            'email' => ['required', 'email'],
        ]);

        if ($validator->fails()) {
            $this->error('El correo electrónico proporcionado no es válido.');

            return self::FAILURE;
        }

        $keys = array_values(array_unique(array_map('strval', (array) $this->option('app'))));
        $applications = Application::whereIn('key', $keys)->pluck('id', 'key');
        $unknown = array_diff($keys, $applications->keys()->all());

        if ($unknown !== []) {
            $this->error('Aplicaciones desconocidas: '.implode(', ', $unknown).'.');

            return self::FAILURE;
        }

        $result = $createInvitation->execute(
            email: $email,
            invitedByUserId: null,
            expirationDays: $days,
            applicationIds: $applications->values()->all(),
        );

        $invitation = $result['invitation'];
        $token = $result['token'];

        $this->info("✓ Invitación creada correctamente para {$invitation->email}.");
        $this->warn('TOKEN DE INVITACIÓN (Sólo se mostrará una vez):');
        $this->line("<fg=black;bg=yellow;options=bold> {$token} </>");
        $this->comment("Expiración: {$invitation->expires_at->toDateTimeString()} UTC");

        return self::SUCCESS;
    }
}
