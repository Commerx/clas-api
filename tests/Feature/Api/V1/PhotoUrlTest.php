<?php

namespace Tests\Feature\Api\V1;

use App\Support\V1\PhotoUrl;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Where a listing's photos are served from.
 *
 * The API used to return bare file names and leave the clients to work out
 * that a thumbnail is `/uploads/photos/<land_id>/list_<name>` on whatever
 * host they took to be the website. That host is about to stop being the
 * one holding the files, so the knowledge has moved into the API: it hands
 * back whole URLs, built from `clas.uploads.photos_url`.
 *
 * What these tests are really pinning down is that the base is the only
 * thing that decides where a photo is fetched from, so moving the photos is
 * one configuration change and no client release.
 *
 * Read-only.
 */
class PhotoUrlTest extends TestCase
{
    private const KEY = 'test-site-key-for-photo-urls';

    private const BASE = 'https://photos.example.test/uploads/photos';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'clas.site_key' => self::KEY,
            'clas.uploads.photos_url' => self::BASE,
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
        ]);

        try {
            DB::table('land')->limit(1)->first();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }
    }

    /** A public listing that actually has photos, or null. */
    private function landWithPhotos(): ?int
    {
        $row = DB::table('land')
            ->join('photos', 'photos.land_id', '=', 'land.land_id')
            ->where('land.active', 'Y')
            ->where('land.visibility_status', 'public')
            ->first(['land.land_id']);

        return $row?->land_id;
    }

    private function detail(int $landId): array
    {
        $response = $this->withHeader('X-Clas-Site-Key', self::KEY)
            ->getJson('/v1/listings/public-detail?id='.$landId);

        $response->assertOk();

        return $response->json('data.item');
    }

    public function test_a_photo_carries_all_three_sizes(): void
    {
        $landId = $this->landWithPhotos();

        if ($landId === null) {
            $this->markTestSkipped('no public listing with photos in this database.');
        }

        $photos = $this->detail($landId)['photos'];

        $this->assertNotEmpty($photos, 'the listing was chosen for having photos.');

        foreach ($photos as $photo) {
            $this->assertArrayHasKey('name', $photo);

            foreach (['thumbnail_url', 'url', 'original_url'] as $key) {
                $this->assertStringStartsWith(self::BASE.'/'.$landId.'/', $photo[$key],
                    $key.' is built from the configured base and the land id.');
            }

            $this->assertStringContainsString('/list_', $photo['thumbnail_url']);
            $this->assertStringContainsString('/detail_', $photo['url']);
            $this->assertStringNotContainsString('/list_', $photo['original_url'],
                'the original is stored under its own name, with no size prefix.');
        }
    }

    /**
     * The point of the whole change: the host is configuration.
     *
     * If this ever fails, something has gone back to assembling paths
     * against a hostname of its own, and the move will break the clients.
     */
    public function test_the_base_url_is_the_only_thing_that_decides_the_host(): void
    {
        $landId = $this->landWithPhotos();

        if ($landId === null) {
            $this->markTestSkipped('no public listing with photos in this database.');
        }

        config(['clas.uploads.photos_url' => 'https://moved.example.test/photos']);

        foreach ($this->detail($landId)['photos'] as $photo) {
            $this->assertStringStartsWith('https://moved.example.test/photos/', $photo['url']);
        }
    }

    public function test_a_listing_with_no_photos_reports_an_empty_list(): void
    {
        $row = DB::table('land')
            ->leftJoin('photos', 'photos.land_id', '=', 'land.land_id')
            ->whereNull('photos.photo_id')
            ->where('land.active', 'Y')
            ->where('land.visibility_status', 'public')
            ->first(['land.land_id']);

        if ($row === null) {
            $this->markTestSkipped('every public listing in this database has photos.');
        }

        $this->assertSame([], $this->detail((int) $row->land_id)['photos']);
    }

    /** A name with a space in it has to survive being put in a URL. */
    public function test_names_are_escaped(): void
    {
        $photo = PhotoUrl::for(42, 'a name.jpg');

        $this->assertSame(self::BASE.'/42/list_a%20name.jpg', $photo['thumbnail_url']);
        $this->assertSame('a name.jpg', $photo['name'], 'the name itself is reported unescaped.');
    }

    /** The management rows keep identifying a photo by name, and add the URLs. */
    public function test_management_rows_carry_the_name_and_the_urls(): void
    {
        $urls = PhotoUrl::urls(42, 'x.jpg');

        $this->assertSame(['thumbnail_url', 'url', 'original_url'], array_keys($urls),
            'urls() is the addresses only — the name is already there as photo_name.');
        $this->assertSame(self::BASE.'/42/detail_x.jpg', $urls['url']);
    }
}
