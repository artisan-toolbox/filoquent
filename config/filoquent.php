<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Filesystem disk
    |--------------------------------------------------------------------------
    |
    | Select a disk defined in your application's filesystems configuration.
    | Leave this unset or use null to follow Laravel's default disk. Existing
    | files keep the disk recorded in their saved metadata.
    |
    */

    'filesystem' => env('FILOQUENT_FILESYSTEM'),

    /*
    |--------------------------------------------------------------------------
    | Upload base path
    |--------------------------------------------------------------------------
    |
    | New uploads use this relative directory on the selected filesystem disk.
    | Changing this path does not move existing files or rewrite their saved
    | metadata. The default directory is "assets".
    |
    */

    'base_path' => env('FILOQUENT_BASE_PATH', 'assets'),

    'maintenance' => [
        'model_paths' => [],
        'models' => [],
        'aliases' => [],
        'revision' => env('FILOQUENT_MAINTENANCE_REVISION'),
        'signing_key' => env('FILOQUENT_SIGNING_KEY'),
        'recipients' => [],
        'queue' => 'filoquent',
        'allow_unversioned_s3_deletion' => false,
    ],
];
