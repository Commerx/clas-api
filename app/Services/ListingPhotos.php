<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Storing and removing a listing's photos.
 *
 * The old endpoint did this:
 *
 *     $image = UploadedFile::getInstanceByName('image');
 *     $imageName = Yii::$app->security->generateRandomString() . '.' . $image->getExtension();
 *     $image->saveAs($uploadPath . '/' . $imageName);
 *
 * `getExtension()` is `pathinfo($name, PATHINFO_EXTENSION)` on the *client's*
 * filename, and `$uploadPath` is under the document root. So the extension of
 * a file written into a web-served directory was whatever the caller chose,
 * before anything looked at the contents — and the thumbnail step that would
 * have failed on a non-image runs afterwards, so its failure does not remove
 * what was already saved. Verified against the running old API: a text file
 * posted as `probe.txt` was written to
 * `web/uploads/photos/<id>/<random>.txt` and served at that URL with HTTP 200.
 * On a host where PHP is handled across the document root, which is the
 * normal configuration, that is remote code execution for any caller who owns
 * or manages a listing.
 *
 * There was also no null check on the file, so a request with no `image` part
 * reached `$image->getExtension()` on null.
 *
 * Here: the upload must be a real image of an allowed type, the extension
 * comes from what the bytes actually are rather than from the name, the size
 * is capped, and nothing is written until all of that holds.
 *
 * Everything is written through a filesystem disk rather than to a path. The
 * photos sit in the old site's document root today, which works only because
 * the two applications share a host; when they move to an object store it is
 * `PHOTOS_DISK` that changes and nothing here. The derived sizes are made in
 * memory for the same reason — GD can only read and write local paths, and on
 * a remote disk there are none.
 */
class ListingPhotos
{
    /** GD's type constant for each extension this accepts. */
    private const IMAGE_TYPES = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_GIF => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];

    /**
     * Store an upload and return the names written.
     *
     * @return array{name: string, type: string, size: int}
     *
     * @throws RuntimeException when the upload is not a usable image
     */
    public function store(UploadedFile $file, int $landId): array
    {
        $size = (int) $file->getSize();

        if ($size <= 0 || $size > (int) config('clas.uploads.photo_max_bytes')) {
            throw new RuntimeException('That image is too large.');
        }

        // What the bytes are, not what the name claims. getimagesize returns
        // false for anything it cannot read as an image, which is the check
        // the old endpoint never made.
        $info = @getimagesize($file->getRealPath());

        if ($info === false || ! isset(self::IMAGE_TYPES[$info[2]])) {
            throw new RuntimeException('That file is not an image this API accepts.');
        }

        $extension = self::IMAGE_TYPES[$info[2]];

        if (! in_array($extension, (array) config('clas.uploads.photo_types'), true)) {
            throw new RuntimeException('That file is not an image this API accepts.');
        }

        $name = bin2hex(random_bytes(16)).'.'.$extension;
        $source = (string) $file->getRealPath();
        $original = @file_get_contents($source);

        if ($original === false) {
            throw new RuntimeException('The photo could not be stored.');
        }

        if ($this->disk()->put($this->path($landId, $name), $original) === false) {
            throw new RuntimeException('The photo could not be stored.');
        }

        // After the original is safely stored: a failure deriving the sizes
        // leaves it in place rather than losing the upload.
        $this->writeDerivedSizes($source, $landId, $name, $info[2]);

        return ['name' => $name, 'type' => $info['mime'], 'size' => $size];
    }

    /**
     * Remove a photo and the sizes derived from it.
     *
     * The old endpoint refused to delete the row when the original was
     * missing from disk, so a row whose file had already gone could not be
     * cleared through the API at all. Here the row is the thing being
     * removed and a missing file is not an error.
     */
    public function remove(string $photoName, int $landId): void
    {
        foreach (array_merge([''], array_keys((array) config('clas.uploads.photo_sizes'))) as $prefix) {
            // `delete` reports false for a file that was not there, which is
            // not a failure: the row is the thing being removed.
            $this->disk()->delete($this->path($landId, $prefix.$photoName));
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('clas.uploads.photos_disk'));
    }

    /** Photos are grouped by listing, as every client's URLs expect. */
    private function path(int $landId, string $file): string
    {
        return $landId.'/'.$file;
    }

    /**
     * The list and detail sizes the app expects beside each original.
     *
     * GD rather than a library, because this is the only image work in the
     * application. No `imagedestroy` calls: they are deprecated as of PHP
     * 8.5 and have done nothing since 8.0, when GD images became objects
     * that the garbage collector frees. A failure here leaves the original in place and is not
     * reported: the app falls back to the original, which is what the old
     * behaviour amounted to whenever Imagine could not read the file.
     */
    private function writeDerivedSizes(string $source, int $landId, string $name, int $type): void
    {
        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
            IMAGETYPE_PNG => @imagecreatefrompng($source),
            IMAGETYPE_GIF => @imagecreatefromgif($source),
            IMAGETYPE_WEBP => @imagecreatefromwebp($source),
            default => false,
        };

        if ($image === false) {
            return;
        }

        $sourceWidth = imagesx($image);
        $sourceHeight = imagesy($image);

        foreach ((array) config('clas.uploads.photo_sizes') as $prefix => [$width, $height]) {
            // Fit inside the box rather than stretch to it, which is what
            // Imagine's thumbnail() did, and never scale up.
            $scale = min($width / $sourceWidth, $height / $sourceHeight, 1);

            $scaled = @imagescale(
                $image,
                max(1, (int) round($sourceWidth * $scale)),
                max(1, (int) round($sourceHeight * $scale)),
            );

            if ($scaled === false) {
                continue;
            }

            $bytes = $this->encode($scaled, $type);

            if ($bytes !== null) {
                $this->disk()->put($this->path($landId, $prefix.$name), $bytes);
            }
        }
    }

    /**
     * The encoded image, in the original's format since the name keeps its
     * extension, or null if GD could not encode it.
     *
     * Captured from the output buffer rather than written to a path: the
     * disk may not be a local one, and GD's writers only take paths.
     */
    private function encode(\GdImage $image, int $type): ?string
    {
        ob_start();

        $written = match ($type) {
            IMAGETYPE_JPEG => @imagejpeg($image, null, 90),
            IMAGETYPE_PNG => @imagepng($image),
            IMAGETYPE_GIF => @imagegif($image),
            IMAGETYPE_WEBP => @imagewebp($image, null, 90),
            default => false,
        };

        $bytes = (string) ob_get_clean();

        return $written && $bytes !== '' ? $bytes : null;
    }
}
