<?php

namespace Platform\Applications\Enums;

enum ApplicationImageKind: string
{
    case ICON = 'icon';
    case BACKGROUND = 'background';

    public function maxKilobytes(): int
    {
        return match ($this) {
            self::ICON => 1024,
            self::BACKGROUND => 3072,
        };
    }

    public function maxMegabytes(): int
    {
        return match ($this) {
            self::ICON => 1,
            self::BACKGROUND => 3,
        };
    }
}
