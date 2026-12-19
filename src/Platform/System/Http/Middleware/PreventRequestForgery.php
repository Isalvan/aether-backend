<?php

namespace Platform\System\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as BasePreventRequestForgery;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Igual que la protección CSRF de Laravel, pero con el nombre de la cookie XSRF configurable (session.xsrf_cookie).
 *
 * Prod y el sandbox comparten el dominio padre (.aetherhub.es): con el mismo nombre, sus cookies XSRF se pisarían
 * en el navegador. La cabecera de vuelta sigue siendo X-XSRF-TOKEN.
 */
class PreventRequestForgery extends BasePreventRequestForgery
{
    protected function newCookie($request, $config)
    {
        $cookie = parent::newCookie($request, $config);
        $name = config('session.xsrf_cookie');

        if (! is_string($name) || $name === '' || $name === $cookie->getName()) {
            return $cookie;
        }

        return new Cookie($name, $cookie->getValue(), $cookie->getExpiresTime(), $cookie->getPath(), $cookie->getDomain(),
            $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->isRaw(), $cookie->getSameSite(), $cookie->isPartitioned());
    }
}
