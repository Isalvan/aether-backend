<?php

it('sirve la política de privacidad sin iniciar sesión', function () {
    $this->get('/privacidad')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=utf-8')
        ->assertSee('Política de privacidad')
        ->assertSee('gmail.readonly')
        ->assertSee('uso limitado');
});
