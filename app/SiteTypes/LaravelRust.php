<?php

namespace App\SiteTypes;

use App\Models\Site;
use App\RuntimePresets\LaravelRust as LaravelRustPreset;
use App\Tooling\RustTooling;

class LaravelRust extends AbstractLaravelBinarySiteType
{
    public static function id(): string
    {
        return 'laravel-rust';
    }

    public static function make(): self
    {
        return new self(new Site(['type' => self::id()]));
    }

    protected static function preset(): LaravelRustPreset
    {
        return new LaravelRustPreset;
    }

    protected static function languageTooling(): string
    {
        return RustTooling::class;
    }

    protected function binary(): string
    {
        return './target/release/app';
    }
}
