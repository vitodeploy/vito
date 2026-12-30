<?php

namespace App\Enums;

use App\Contracts\VitoEnum;

enum ServerKeyState: string implements VitoEnum
{
    case INSTALLING = 'installing';
    case KEY_MISSING = 'key_missing';
    case INSTALLATION_FAILED = 'installation_failed';
    case HELD = 'held';
    case OFFLINE = 'offline';
    case FAILED = 'failed';
    case WAITING = 'waiting';
    case PREVIOUS_KEY = 'previous_key';
    case NEVER_ROTATED = 'never_rotated';
    case UP_TO_DATE = 'up_to_date';

    public function getColor(): string
    {
        return match ($this) {
            self::KEY_MISSING, self::HELD, self::FAILED => 'danger',
            self::INSTALLING, self::INSTALLATION_FAILED, self::OFFLINE, self::NEVER_ROTATED => 'gray',
            self::WAITING => 'info',
            self::PREVIOUS_KEY => 'warning',
            self::UP_TO_DATE => 'success',
        };
    }

    public function getText(): string
    {
        return match ($this) {
            self::INSTALLING => 'Installing',
            self::KEY_MISSING => 'Key file missing',
            self::INSTALLATION_FAILED => 'Installation failed',
            self::HELD => 'Held',
            self::OFFLINE => 'Offline',
            self::FAILED => 'Failed, tries again',
            self::WAITING => 'Waiting',
            self::PREVIOUS_KEY => 'Previous key not removed',
            self::NEVER_ROTATED => 'Never rotated',
            self::UP_TO_DATE => 'Up to date',
        };
    }
}
