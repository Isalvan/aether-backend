<?php

namespace Flowt\Mail\Http\Controllers;

use Flowt\Mail\Actions\WatchGmailMailbox;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\Models\MailConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;

class GmailConnectionController
{
    #[OA\Post(
        path: '/api/v1/flowt/mail/gmail/connect', operationId: 'flowtMailGmailConnect', summary: 'Obtener URL OAuth de Gmail readonly con consentimiento y acceso offline',
        description: 'Guarda state, usuario y caducidad de diez minutos en la sesión; flujo independiente del inicio de sesión. Primera conexión: lee avisos desde ese momento, sin importar el histórico. Sin argumentos. Requiere CSRF.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        responses: [new OA\Response(response: 200, description: 'URL de autorización', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', properties: [new OA\Property(property: 'url', type: 'string', format: 'uri')], type: 'object')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 503, description: 'Google no configurado')],
    )]
    public function connect(Request $request, GmailClient $gmail): JsonResponse
    {
        $state = Str::random(64);
        try {
            $url = $gmail->authorizationUrl($state);
        } catch (Throwable $exception) {
            return response()->json(['message' => 'No se pudo iniciar la conexión de Gmail.'], 503);
        }
        $request->session()->put('flowt.gmail', ['state' => $state, 'user_id' => (string) $request->user()->getAuthIdentifier(), 'expires_at' => now()->timestamp + 600]);

        return response()->json(['data' => ['url' => $url]])->header('Cache-Control', 'no-store');
    }

    #[OA\Get(
        path: '/api/v1/flowt/mail/gmail/callback', operationId: 'flowtMailGmailCallback', summary: 'Completar conexión Gmail para la misma cuenta y sesión',
        description: 'Consume el state una sola vez. Retorna a FLOWT_GMAIL_RETURN_URL o a la URL de retorno del login con gmail=connected|error. Nunca devuelve tokens. Requiere sesión activa y acceso a Flowt.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        parameters: [new OA\Parameter(name: 'state', in: 'query', schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'code', in: 'query', schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'error', in: 'query', schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 302, description: 'Retorno configurado con resultado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')],
    )]
    public function callback(Request $request, GmailClient $gmail, NotifyChange $notify, WatchGmailMailbox $watch): RedirectResponse
    {
        $intent = $request->session()->pull('flowt.gmail');
        $state = $request->query('state');
        $code = $request->query('code');
        $userId = (string) $request->user()->getAuthIdentifier();
        if (! is_array($intent) || ! is_string($state) || ! is_string($intent['state'] ?? null)
            || ! hash_equals($intent['state'], $state) || ($intent['user_id'] ?? null) !== $userId
            || ($intent['expires_at'] ?? 0) < now()->timestamp || $request->has('error') || ! is_string($code) || $code === '') {
            return $this->returnToFrontend('error');
        }
        try {
            $grant = $gmail->exchangeCode($code);
            $previousAccount = null;
            $connection = DB::transaction(function () use ($grant, $userId, $notify, $gmail, &$previousAccount): MailConnection {
                User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
                // Conservar el cursor solo si se reconecta la misma cuenta Gmail.
                $connection = MailConnection::query()->where('user_id', $userId)->lockForUpdate()->first();
                $sameAccount = $connection !== null && strcasecmp($connection->gmail_account, $grant['account']) === 0;
                if (! $sameAccount && $connection !== null && $connection->status === 'active' && $connection->token !== null
                    && filled(config('flowt.mail.pubsub_topic'))) {
                    $previousAccount = $connection->gmail_account;
                    try {
                        $gmail->stop($connection);
                    } catch (Throwable) {
                        Log::warning('No se pudo detener la vigilancia anterior de Gmail.');
                    }
                }
                $connection ??= new MailConnection(['user_id' => $userId]);
                $connection->fill(['gmail_account' => $grant['account'], 'token' => $grant['token'], 'status' => 'active', 'last_history_id' => $grant['history_id']]);
                if (! $sameAccount) {
                    // Empezar al conectar: no duplicar movimientos históricos introducidos por otros medios.
                    $connection->read_from_at = now()->utc()->startOfSecond();
                    $connection->last_read_at = null;
                }
                $connection->watch_history_id = null;
                $connection->watch_expires_at = null;
                $connection->save();
                $notify->execute($userId, 'flowt', 'mail_connection', 'connected');

                return $connection;
            });
            try {
                // Gmail publica un aviso inicial: la conexión debe estar confirmada antes de watch.
                $watch->execute($connection, force: true);
            } catch (Throwable) {
                // La conexión sigue sirviendo para el sondeo; la tarea diaria reintentará watch.
                Log::warning('No se pudo activar la vigilancia de Gmail; se mantiene el sondeo.');
            }
            if ($previousAccount !== null) {
                $watch->restartMailbox($previousAccount);
            }

            return $this->returnToFrontend('connected');
        } catch (Throwable $exception) {
            return $this->returnToFrontend('error');
        }
    }

    #[OA\Delete(
        path: '/api/v1/flowt/mail/gmail', operationId: 'flowtMailGmailDisconnect', summary: 'Desconectar Gmail y borrar el token cifrado local',
        description: 'Conserva historial e idempotencia. Solicita detener la vigilancia push si está configurada y elimina el token local sin revocar el cliente compartido de inicio de sesión.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        responses: [new OA\Response(response: 204, description: 'Token eliminado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')],
    )]
    public function disconnect(Request $request, NotifyChange $notify, GmailClient $gmail, WatchGmailMailbox $watch): Response
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $previousAccount = null;
        DB::transaction(function () use ($userId, $notify, $gmail, &$previousAccount): void {
            User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $connection = MailConnection::query()->where('user_id', $userId)->lockForUpdate()->first();
            if ($connection !== null && $connection->status === 'active' && $connection->token !== null
                && filled(config('flowt.mail.pubsub_topic'))) {
                $previousAccount = $connection->gmail_account;
                try {
                    $gmail->stop($connection);
                } catch (Throwable) {
                    // Una caída de Google no debe impedir borrar las credenciales locales.
                    Log::warning('No se pudo detener la vigilancia de Gmail al desconectar.');
                }
            }
            $connection?->update(['status' => 'disconnected', 'token' => null, 'watch_history_id' => null, 'watch_expires_at' => null]);
            $notify->execute($userId, 'flowt', 'mail_connection', 'disconnected');
        });
        if ($previousAccount !== null) {
            $watch->restartMailbox($previousAccount);
        }
        $request->session()->forget('flowt.gmail');

        return response()->noContent();
    }

    private function returnToFrontend(string $result): RedirectResponse
    {
        $url = (string) (config('flowt.mail.return_url') ?? config('platform.auth.google_return_url'));
        $fragmentPosition = strpos($url, '#');
        $fragment = $fragmentPosition === false ? '' : substr($url, $fragmentPosition);
        $url = $fragmentPosition === false ? $url : substr($url, 0, $fragmentPosition);
        $queryPosition = strpos($url, '?');
        $base = $queryPosition === false ? $url : substr($url, 0, $queryPosition);
        parse_str($queryPosition === false ? '' : substr($url, $queryPosition + 1), $query);
        $query['gmail'] = $result;

        return redirect()->away($base.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986).$fragment)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
