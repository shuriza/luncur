<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            /*
             * This disk holds every tenant's snapshots, backups, staging
             * directories and parked uploads, and nothing reads it over HTTP:
             * the application streams content through its own controllers,
             * which apply the ownership and revision rules. Leaving the
             * framework's signed-URL route enabled would add a second, weaker
             * way to reach the same bytes for no benefit.
             */
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        /*
         * An S3-compatible store used only by the tests that prove the content
         * layer works without a local filesystem. It reads the same keys as the
         * `s3` disk so pointing it at a local mock is a matter of env, and it
         * is not the default so nothing reaches it by accident.
         */
        'luncur-object-test' => [
            'driver' => 's3',
            'key' => env('S3_OBJECT_TEST_KEY', 'test'),
            'secret' => env('S3_OBJECT_TEST_SECRET', 'test'),
            'region' => env('S3_OBJECT_TEST_REGION', 'us-east-1'),
            'bucket' => env('S3_OBJECT_TEST_BUCKET', 'luncur-object-test'),
            'endpoint' => env('S3_OBJECT_TEST_ENDPOINT', 'http://127.0.0.1:5000'),
            'use_path_style_endpoint' => true,
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
