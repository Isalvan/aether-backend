<?php

namespace Platform\Mcp\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Sanctum\NewAccessToken;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Mcp\McpScopes;

class IssueMcpToken
{
    public const PREFIX = 'mcp:';

    public const MAX_DAYS = 90;

    public const MAX_ACTIVE = 10;

    public function __construct(private RecordAuditEntry $audit) {}

    /** El texto del token solo existe en el valor devuelto; la base guarda su hash. */
    public function execute(User $user, string $application, string $name, bool $write, int $days, ?string $ipAddress = null): NewAccessToken
    {
        if (! in_array($application, McpScopes::APPLICATIONS, true)) {
            throw new InvalidArgumentException('La aplicación debe ser flowt o zenith.');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('El nombre es obligatorio y no puede superar los 80 caracteres.');
        }
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('La caducidad debe estar entre 1 y '.self::MAX_DAYS.' días.');
        }

        return DB::transaction(function () use ($user, $application, $name, $write, $days, $ipAddress): NewAccessToken {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $active = $user->tokens()->where('name', 'like', self::PREFIX.'%')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();
            if ($active >= self::MAX_ACTIVE) {
                throw new InvalidArgumentException('Ya tienes '.self::MAX_ACTIVE.' tokens MCP activos; revoca alguno antes de crear otro.');
            }
            $abilities = $write ? [McpScopes::read($application), McpScopes::write($application)] : [McpScopes::read($application)];
            $token = $user->createToken(self::PREFIX.$application.':'.$name, $abilities, now()->addDays($days));
            $this->audit->execute('platform.mcp_token.created', $user, $user,
                ['credential_id' => $token->accessToken->getKey(), 'application' => $application, 'write' => $write, 'days' => $days], ipAddress: $ipAddress);

            return $token;
        });
    }
}
