<?php

use App\Providers\AppServiceProvider;

it('disables framework base config merging to avoid loading vendor database.php', function () {
    expect(app()->shouldMergeFrameworkConfiguration())->toBeFalse();
});

it('retains all Laravel 11 framework configuration namespaces and defaults', function () {
    $expectedNamespaces = [
        'app',
        'auth',
        'broadcasting',
        'cache',
        'concurrency',
        'cors',
        'database',
        'filesystems',
        'hashing',
        'logging',
        'mail',
        'queue',
        'services',
        'session',
        'view',
    ];

    foreach ($expectedNamespaces as $namespace) {
        expect(config($namespace))->toBeArray();
    }

    expect(config('app.providers'))->toContain(AppServiceProvider::class)
        ->and(config('app.aliases'))->toBeArray()->not->toBeEmpty()
        ->and(config('app.frontend_url'))->toBeString()->not->toBe('')
        ->and(config('mail.markdown.theme'))->toBe('default')
        ->and(config('mail.markdown.paths'))->toBe([resource_path('views/vendor/mail')])
        ->and(config('view.paths'))->toBe([resource_path('views')])
        ->and(config('hashing.driver'))->toBeString()->not->toBe('')
        ->and(config('cors.paths'))->toBe(['api/*', 'sanctum/csrf-cookie'])
        ->and(config('broadcasting'))->toHaveKeys(['default', 'connections'])
        ->and(config('broadcasting.connections'))->toHaveKey('null')
        ->and(config('concurrency.default'))->toBeString()->not->toBe('')
        ->and(config('database.connections.pgsql.driver'))->toBe('pgsql')
        ->and(config('database.connections.mysql.driver'))->toBe('mysql');
});

it('loads application database config without emitting deprecation notices', function () {
    $deprecations = [];

    set_error_handler(static function (int $severity, string $message) use (&$deprecations): bool {
        if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
            $deprecations[] = $message;

            return true;
        }

        return false;
    });

    try {
        require config_path('database.php');
    } finally {
        restore_error_handler();
    }

    expect($deprecations)->toBe([]);
});
