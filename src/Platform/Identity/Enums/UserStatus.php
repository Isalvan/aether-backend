<?php

namespace Platform\Identity\Enums;

enum UserStatus: string
{
    case ACTIVE = 'active';
    case DISABLED = 'disabled';
    case DELETED = 'deleted';
}
