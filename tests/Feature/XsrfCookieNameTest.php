<?php

/** @return list<string> */
function xsrfCookieNames($response): array
{
    return array_map(fn ($cookie): string => $cookie->getName(), $response->headers->getCookies());
}

it('usa XSRF-TOKEN por defecto', function () {
    $names = xsrfCookieNames($this->get('/sanctum/csrf-cookie'));

    expect($names)->toContain('XSRF-TOKEN');
});

it('usa el nombre configurado para que prod y sandbox no se pisen en el mismo dominio padre', function () {
    config(['session.xsrf_cookie' => 'AETHER-SANDBOX-XSRF']);

    $names = xsrfCookieNames($this->get('/sanctum/csrf-cookie'));

    expect($names)->toContain('AETHER-SANDBOX-XSRF')->not->toContain('XSRF-TOKEN');
});
