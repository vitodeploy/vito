<?php

namespace App\SiteTypes;

use App\Models\Site;
use App\RuntimePresets\LaravelGo as LaravelGoPreset;
use App\Tooling\GoTooling;

class LaravelGo extends AbstractLaravelBinarySiteType
{
    public static function id(): string
    {
        return 'laravel-go';
    }

    public static function make(): self
    {
        return new self(new Site(['type' => self::id()]));
    }

    protected static function preset(): LaravelGoPreset
    {
        return new LaravelGoPreset;
    }

    protected static function languageTooling(): string
    {
        return GoTooling::class;
    }

    protected function binary(): string
    {
        return './app';
    }
}
