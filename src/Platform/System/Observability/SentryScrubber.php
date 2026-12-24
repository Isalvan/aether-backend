<?php

namespace Platform\System\Observability;

use Illuminate\Support\Facades\Context;
use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * Filtro previo al envío a Sentry. A Sentry solo llega lo necesario para localizar un fallo:
 * nunca cuerpos de petición, cookies, cabeceras de sesión, correos ni datos de negocio.
 */
final class SentryScrubber
{
    private const SAFE_HEADERS = ['accept', 'content-type', 'content-length', 'user-agent', 'x-correlation-id'];

    private const MASK = '[filtrado]';

    public static function beforeSend(Event $event): Event
    {
        self::scrubRequest($event);
        self::scrubUser($event);
        self::scrubExceptions($event);

        if ($event->getMessage() !== null) {
            $event->setMessage(self::maskText($event->getMessage()));
        }

        $event->setBreadcrumb(array_map(self::scrubBreadcrumb(...), $event->getBreadcrumbs()));
        // Los datos adicionales y contextos libres pueden contener modelos o payloads completos.
        $event->setExtra([]);

        $correlationId = Context::get('correlation_id');
        if (is_string($correlationId)) {
            $event->setTag('correlation_id', $correlationId);
        }

        return $event;
    }

    public static function beforeSendTransaction(Event $event): Event
    {
        self::scrubRequest($event);
        self::scrubUser($event);
        $event->setExtra([]);

        return $event;
    }

    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        return self::scrubBreadcrumb($breadcrumb);
    }

    /**
     * Sustituye correos, cifras, textos entrecomillados y cadenas con aspecto de secreto (tokens, claves, hashes).
     */
    public static function maskText(string $text): string
    {
        // Laravel añade la consulta con sus valores, y PostgreSQL la fila que falla.
        $text = preg_replace('/\s*(?:\(Connection: |\b(?:DETAIL|CONTEXT|HINT|QUERY):\s).*/s', '', $text) ?? self::MASK;
        // De lo entrecomillado solo se conservan los nombres del código: tablas, restricciones y clases.
        $text = preg_replace_callback(
            '/"([^"]*)"|«([^»]*)»|(?<!\w)\'([^\']*)\'/u',
            fn (array $match): string => preg_match('/^(?:[a-z0-9]+(?:_[a-z0-9]+)+|\w+(?:(?:\\\\|::)\w+)+)$/', end($match)) === 1 ? $match[0] : self::MASK,
            $text,
        ) ?? self::MASK;
        $text = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu', self::MASK, $text) ?? self::MASK;
        // Los UUID se conservan: son identificadores, no secretos, y hacen falta para investigar.
        $text = preg_replace_callback(
            '/[A-Za-z0-9+\/_=-]{32,}/',
            fn (array $match): string => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $match[0]) === 1 ? $match[0] : self::MASK,
            $text,
        ) ?? self::MASK;
        // Cualquier cifra puede ser un importe o un dato de salud.
        $text = preg_replace(
            '/(?:SQLSTATE\[\w+\]|\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b)(*SKIP)(*FAIL)|(?<![A-Za-z_])\d+(?:[.,]\d+)*/i',
            '#',
            $text,
        ) ?? self::MASK;

        return mb_substr($text, 0, 1000);
    }

    private static function scrubRequest(Event $event): void
    {
        $request = $event->getRequest();
        if ($request === []) {
            return;
        }

        $clean = [];
        if (isset($request['method'])) {
            $clean['method'] = $request['method'];
        }
        if (isset($request['url']) && is_string($request['url'])) {
            // Sin cadena de consulta: puede llevar códigos de OAuth u otros parámetros sensibles.
            $clean['url'] = strtok($request['url'], '?') ?: $request['url'];
        }
        if (isset($request['headers']) && is_array($request['headers'])) {
            $clean['headers'] = array_filter(
                $request['headers'],
                fn (string|int $name): bool => in_array(strtolower((string) $name), self::SAFE_HEADERS, true),
                ARRAY_FILTER_USE_KEY,
            );
        }

        $event->setRequest($clean);
    }

    private static function scrubUser(Event $event): void
    {
        $user = $event->getUser();
        if ($user === null) {
            return;
        }

        // Solo el identificador interno: ni correo, ni nombre, ni dirección IP.
        $user->setEmail(null);
        $user->setUsername(null);
        $user->setIpAddress(null);
        $user->setSegment(null);
        foreach (array_keys($user->getMetadata()) as $key) {
            $user->removeMetadata($key);
        }
    }

    private static function scrubExceptions(Event $event): void
    {
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::maskText($exception->getValue()));
            $stacktrace = $exception->getStacktrace();
            if ($stacktrace === null) {
                continue;
            }
            foreach ($stacktrace->getFrames() as $frame) {
                // Los valores de variables locales y argumentos pueden ser contraseñas o modelos completos.
                $frame->setVars([]);
            }
        }
    }

    private static function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $message = $breadcrumb->getMessage();

        // Los metadatos de una traza (enlaces SQL, cuerpos HTTP, argumentos) no se envían.
        return new Breadcrumb(
            $breadcrumb->getLevel(),
            $breadcrumb->getType(),
            $breadcrumb->getCategory(),
            $message === null ? null : self::maskText($message),
            [],
            $breadcrumb->getTimestamp(),
        );
    }
}
