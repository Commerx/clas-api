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
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        /*
         * Listing photos.
         *
         * Local today because that is the only reason this API can write
         * them at all: the files sit in the old site's document root and the
         * two applications share a host. That ends when this API moves to
         * its own subdomain.
         *
         * Point `PHOTOS_DISK` at an S3-compatible disk when they move and
         * nothing in the application changes. `PHOTOS_URL` is what clients
         * are told, and it is read here too so the disk agrees with the URLs
         * the API hands out.
         */
        'photos' => [
            'driver' => 'local',
            'root' => env('PHOTOS_PATH', 'D:/laragon/www/clas/web/uploads/photos'),
            'url' => rtrim((string) env(
                'PHOTOS_URL',
                rtrim((string) env('LEGACY_WEB_URL', 'https://canadianlandaccess.com'), '/').'/uploads/photos',
            ), '/'),
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        /*
         * Listing photos on an S3-compatible store: AWS, Cloudflare R2,
         * DigitalOcean Spaces, MinIO. Select it with PHOTOS_DISK=photos_s3.
         *
         * Separate keys from the generic `s3` disk below, because the photos
         * may well live in an account or bucket of their own — but each one
         * falls back to the AWS_* value, so a single-bucket setup needs no
         * duplication.
         *
         * Three things to get right when this is switched on:
         *
         * - `PHOTOS_URL` has to name the bucket's public base, not the Yii
         *   host. That is what clients are handed; this disk only writes.
         * - `visibility` sends an ACL. Buckets with ACLs disabled, which is
         *   now the AWS default and the only R2 behaviour, reject it: drop
         *   the line and make the bucket readable with a policy instead.
         * - R2 and MinIO need `PHOTOS_S3_ENDPOINT`, and MinIO also
         *   `PHOTOS_S3_PATH_STYLE=true`.
         *
         * Requires league/flysystem-aws-s3-v3, which is not installed yet.
         */
        'photos_s3' => [
            'driver' => 's3',
            'key' => env('PHOTOS_S3_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('PHOTOS_S3_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('PHOTOS_S3_REGION', env('AWS_DEFAULT_REGION')),
            'bucket' => env('PHOTOS_S3_BUCKET', env('AWS_BUCKET')),
            'url' => env('PHOTOS_S3_URL', env('PHOTOS_URL')),
            'endpoint' => env('PHOTOS_S3_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('PHOTOS_S3_PATH_STYLE', false),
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
