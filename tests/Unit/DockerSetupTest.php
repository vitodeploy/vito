<?php

test('docker supervisor programs run as the web user', function () {
    $config = parse_ini_file(dirname(__DIR__, 2).'/docker/supervisord.conf', true, INI_SCANNER_RAW);
    $programs = array_filter($config, fn (string $section): bool => str_starts_with($section, 'program:'), ARRAY_FILTER_USE_KEY);

    expect($programs)->not->toBeEmpty();
    foreach ($programs as $name => $program) {
        expect($program['user'] ?? null)->toBe('www-data', "$name must run as www-data");
    }
});

test('docker scheduler cron runs as the web user', function () {
    expect(file_get_contents(dirname(__DIR__, 2).'/docker/Dockerfile'))
        ->toContain('schedule:run')
        ->toMatch('/schedule:run[^\n]*\| crontab -u www-data -/');
});

test('docker start script runs artisan as the web user', function () {
    preg_match_all('/^[^#\n]*\bphp\b[^\n]*\bartisan\b.*$/m', file_get_contents(dirname(__DIR__, 2).'/docker/start.sh'), $lines);

    expect($lines[0])->not->toBeEmpty();
    foreach ($lines[0] as $line) {
        expect($line)->toContain('gosu www-data php ');
    }
});

test('docker start script has no default password', function () {
    expect(file_get_contents(dirname(__DIR__, 2).'/docker/start.sh'))
        ->toContain('artisan user:create-first ')
        ->not->toMatch('/^PASSWORD=/m')
        ->not->toContain('artisan user:create ');
});
