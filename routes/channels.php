<?php

use Illuminate\Support\Facades\Broadcast;
use Platform\Identity\Models\User;

// Canal privado de cada cuenta: solo su dueño puede suscribirse.
Broadcast::channel('users.{id}', fn (User $user, string $id): bool => $user->getKey() === $id);
