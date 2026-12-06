<?php

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('freezes time in the screenshots environment', function () {
    app()['env'] = 'screenshots';
    config(['app.screenshots_now' => '2026-01-15 10:00:00']);

    (new AppServiceProvider(app()))->freezeScreenshotTime();

    expect(now()->toDateTimeString())->toBe('2026-01-15 10:00:00');
});

test('does not freeze time outside the screenshots environment', function () {
    config(['app.screenshots_now' => '2026-01-15 10:00:00']);

    (new AppServiceProvider(app()))->freezeScreenshotTime();

    expect(now()->toDateTimeString())->not->toBe('2026-01-15 10:00:00');
});
