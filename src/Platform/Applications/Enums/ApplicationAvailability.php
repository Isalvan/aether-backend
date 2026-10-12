<?php

namespace Platform\Applications\Enums;

enum ApplicationAvailability: string
{
    case EVERYONE = 'everyone';
    case RESTRICTED = 'restricted';
}
