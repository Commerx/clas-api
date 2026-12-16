<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Where a listing's published boundary is served from.
 *
 * The originals — First Nations KML, Alberta grazing GeoJSON — sit in the
 * Yii application's web root. At the cutover that hostname becomes the new
 * website, which does not have them, so anything still reading them from
 * there stops working on the day we go live.
 *
 * They are converted ahead of time and served by the website instead, and
 * `boundary_url` is what points at the converted file. It replaced
 * `kml_url`, which is gone: the app reads this now.
 *
 * Read-only.
 */
class BoundaryUrlTest extends TestCase
{
    private const KEY = 'test-site-key-for-boundary-url';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'clas.site_key' => self::KEY,
            'clas.web_url' => 'https://example-site.test',
            'clas.legacy_web_url' => 'https://example-legacy.test',
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
        ]);

        try {
            DB::table('land')->limit(1)->first();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }
    }

    private function detail(int $landId): array
    {
        $response = $this->withHeader('X-Clas-Site-Key', self::KEY)
            ->getJson('/v1/listings/public-detail?id='.$landId);

        $response->assertOk();

        return $response->json('data.item');
    }

    private function firstWhere(callable $query): ?int
    {
        $row = $query(
            DB::table('land')->where('active', 'Y')->where('visibility_status', 'public')
        )->first(['land_id']);

        return $row?->land_id;
    }

    public function test_a_first_nations_boundary_points_at_the_website(): void
    {
        $landId = $this->firstWhere(fn ($q) => $q
            ->where('is_first_nations', 1)
            ->where('kml_file_exists', 1)
            ->whereNotNull('fn_land_code'));

        if ($landId === null) {
            $this->markTestSkipped('no public First Nations listing with a published KML');
        }

        $item = $this->detail($landId);

        $this->assertStringStartsWith(
            'https://example-site.test/map/fn/',
            (string) $item['boundary_url'],
            'The boundary must be read from the website, not the old host.'
        );
        $this->assertStringEndsWith('.geojson', (string) $item['boundary_url']);
    }

    public function test_a_grazing_boundary_points_at_the_website(): void
    {
        $landId = $this->firstWhere(fn ($q) => $q->where('source', 'GrazingLandsAB'));

        if ($landId === null) {
            $this->markTestSkipped('no public Alberta grazing listing');
        }

        $item = $this->detail($landId);

        $this->assertStringStartsWith(
            'https://example-site.test/map/grazing/',
            (string) $item['boundary_url']
        );
    }

    /**
     * A listing with nothing published says so, rather than offering a URL
     * that would 404 on every open.
     */
    public function test_a_listing_with_no_published_boundary_has_none(): void
    {
        $landId = $this->firstWhere(fn ($q) => $q
            ->where('is_first_nations', 0)
            ->where(fn ($w) => $w->whereNull('source')->orWhere('source', '!=', 'GrazingLandsAB')));

        if ($landId === null) {
            $this->markTestSkipped('no public listing without a published boundary');
        }

        $this->assertNull($this->detail($landId)['boundary_url']);
    }

}
