<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\FiloquentServiceProvider;

it('loads environment settings while preserving defaults and application overrides', function (array $environment, array $overrides, array $expected): void {
    $keys = ['FILOQUENT_FILESYSTEM', 'FILOQUENT_BASE_PATH', 'FILOQUENT_MAINTENANCE_REVISION', 'FILOQUENT_SIGNING_KEY'];
    $original = [];
    $originalEnvironment = $_ENV;
    $originalServer = $_SERVER;
    $configuration = config('filoquent');

    foreach ($keys as $key) {
        $original[$key] = getenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);
    }

    try {
        foreach ($environment as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }

        config(['filoquent' => $overrides]);
        (new FiloquentServiceProvider(app()))->register();

        expect(config('filoquent'))->toEqual($expected + [
            'maintenance' => ['model_paths' => [], 'models' => [], 'aliases' => [], 'revision' => null, 'signing_key' => null, 'recipients' => [], 'queue' => 'filoquent', 'allow_unversioned_s3_deletion' => false],
        ]);
    } finally {
        $_ENV = $originalEnvironment;
        $_SERVER = $originalServer;

        foreach ($original as $key => $process) {
            putenv($process === false ? $key : $key.'='.$process);
        }

        config(['filoquent' => $configuration]);
    }
})->with([
    'default settings' => [[], [], [
        'filesystem' => null,
        'base_path' => 'assets',
    ]],
    'filesystem settings' => [[
        'FILOQUENT_FILESYSTEM' => 'media',
        'FILOQUENT_BASE_PATH' => 'uploads',
    ], [], [
        'filesystem' => 'media',
        'base_path' => 'uploads',
    ]],
    'explicit null fallback' => [[
        'FILOQUENT_FILESYSTEM' => 'null',
    ], [], [
        'filesystem' => null,
        'base_path' => 'assets',
    ]],
    'application settings take precedence' => [[
        'FILOQUENT_FILESYSTEM' => 'media',
        'FILOQUENT_BASE_PATH' => 'uploads',
    ], [
        'filesystem' => null,
        'base_path' => 'application-assets',
    ], [
        'filesystem' => null,
        'base_path' => 'application-assets',
    ]],
]);

it('loads the maintenance revision and signing key from the environment', function (): void {
    $keys = ['FILOQUENT_MAINTENANCE_REVISION' => 'release-42', 'FILOQUENT_SIGNING_KEY' => 'testing-key'];
    $originalEnvironment = $_ENV;
    $originalServer = $_SERVER;

    try {
        foreach ($keys as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        $configuration = require __DIR__.'/../../config/filoquent.php';

        expect($configuration['maintenance']['revision'])->toBe('release-42')
            ->and($configuration['maintenance']['signing_key'])->toBe('testing-key');
    } finally {
        $_ENV = $originalEnvironment;
        $_SERVER = $originalServer;
    }
});
