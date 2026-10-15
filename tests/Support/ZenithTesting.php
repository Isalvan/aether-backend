<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;

/**
 * Ayudas compartidas por las pruebas de Zenith. Crean datos directamente en la base, sin pasar por la API.
 */

/** Crea (una vez por prueba) la aplicación Zenith en el catálogo, activa y restringida a quien tenga acceso concedido. */
function zenithApplication(): Application
{
    return Application::query()->where('key', 'zenith')->first()
        ?? ApplicationFactory::new()->create(['key' => 'zenith', 'name' => 'Zenith', 'status' => 'active', 'availability' => 'restricted']);
}

/** Cuenta activa con acceso concedido y activado a Zenith. */
function zenithUser(array $attributes = []): User
{
    $user = UserFactory::new()->create($attributes);
    UserApplicationFactory::new()->activated()->create([
        'user_id' => $user->id,
        'application_id' => zenithApplication()->id,
        'granted_at' => now(),
    ]);

    return $user;
}

/** Cuenta activa que existe pero no tiene acceso a Zenith. */
function userWithoutZenith(array $attributes = []): User
{
    zenithApplication();

    return UserFactory::new()->create($attributes);
}
