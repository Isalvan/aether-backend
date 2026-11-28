<?php

namespace Platform\Mcp\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Platform\Identity\Models\User;
use Platform\Mcp\Actions\IssueMcpToken;

class IssueMcpTokenCommand extends Command
{
    protected $signature = 'aether:mcp:token {user : UUID o correo de la cuenta} {application : flowt o zenith} {--name=Asistente : Nombre para reconocerlo} {--write : Permitir cambios, no solo consultas} {--days=90 : Caducidad en días (1 a 90)}';

    protected $description = 'Crea un token personal para el servidor MCP de Flowt o Zenith';

    public function handle(IssueMcpToken $issue): int
    {
        $identifier = trim((string) $this->argument('user'));
        $user = User::query()->where(Str::isUuid($identifier) ? 'id' : 'email', strtolower($identifier))->first();
        if ($user === null || ! $user->isActive()) {
            $this->error('No existe una cuenta activa con ese identificador.');

            return self::FAILURE;
        }
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
        try {
            $token = $issue->execute($user, (string) $this->argument('application'), (string) $this->option('name'), (bool) $this->option('write'), $days === false ? 0 : $days);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }
        $this->info('Token creado. Guárdalo ahora: no se vuelve a mostrar.');
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
