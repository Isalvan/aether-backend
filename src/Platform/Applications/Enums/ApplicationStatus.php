<?php

namespace Platform\Applications\Enums;

enum ApplicationStatus: string
{
    case ACTIVE = 'active';
    case DEVELOPMENT = 'development';
    case DISABLED = 'disabled';
}
