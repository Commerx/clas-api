<?php

namespace App\Support\V1;

/**
 * Where a listing's photos can be fetched.
 *
 * The API used to return bare file names and leave every client to build
 * `/uploads/photos/<land_id>/list_<name>` for itself, against whatever it
 * believed "the website" to be. That worked while this API and the Yii
 * application shared a host and a hostname. They are about to stop: the API
 * moves to `api.canadianlandaccess.com` and the name it is reading from
 * becomes the new site, which holds no photos.
 *
 * Returning the URLs from here makes that one configuration value instead
 * of a change in every client. Whether the photos end up on a surviving
 * hostname, an object store or this application, `PHOTOS_URL` names it and
 * nothing else moves.
 *
 * Three sizes exist for each upload, written by `ListingPhotos`: the
 * original under its own name, and the two derived sizes named for the
 * prefixes in `clas.uploads.photo_sizes`.
 */
class PhotoUrl
{
    /**
     * One photo, as a listing reports it.
     *
     * `name` is kept alongside the URLs because the management endpoints
     * identify a photo by it — deleting one takes the name, not a URL.
     *
     * @return array{name: string, thumbnail_url: string, url: string, original_url: string}
     */
    public static function for(int $landId, string $name): array
    {
        return ['name' => $name] + self::urls($landId, $name);
    }

    /**
     * Just the addresses, for the management endpoints, whose photo rows
     * already carry the name as `photo_name`.
     *
     * @return array{thumbnail_url: string, url: string, original_url: string}
     */
    public static function urls(int $landId, string $name): array
    {
        return [
            'thumbnail_url' => self::at($landId, 'list_'.$name),
            'url' => self::at($landId, 'detail_'.$name),
            'original_url' => self::at($landId, $name),
        ];
    }

    private static function at(int $landId, string $file): string
    {
        return rtrim((string) config('clas.uploads.photos_url'), '/')
            .'/'.$landId.'/'.rawurlencode($file);
    }
}
