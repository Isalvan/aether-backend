<?php

namespace Platform\Identity\Enums;

enum UserRole: string
{
    case ADMIN = 'admin';
    case USER = 'user';
}
