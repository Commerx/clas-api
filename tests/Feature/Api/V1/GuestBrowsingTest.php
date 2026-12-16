<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Browsing without signing in.
 *
 * The old site has never required an account to look at the map or open a
 * property: its Yii access filter guards only `request`. The rebuilt
 * website has to match that, and while a visitor is signed out it has no
 * user token to present, so it authenticates as itself.
 *
 * What these cover is the boundary that creates: the key is required, a
 * listing its owner has taken off the map stays off it, and landowners'
 * contact details are not handed to an anonymous caller.
 *
 * Read-only apart from the fixture row, which is removed again.
 */
class GuestBrowsingTest extends TestCase
{
    private const KEY = 'test-site-key-for-guest-browsing';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'clas.site_key' => self::KEY,
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
        ]);

        try {
            DB::table('land')->limit(1)->first();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }
    }

    public function test_the_site_key_is_required(): void
    {
        $this->getJson('/v1/listings/public?limit=1')
            ->assertStatus(401);

        $this->getJson('/v1/listings/public?limit=1', ['X-Clas-Site-Key' => 'wrong'])
            ->assertStatus(401);
    }

    public function test_no_configured_key_refuses_rather_than_opens(): void
    {
        config(['clas.site_key' => '']);

        $this->getJson('/v1/listings/public?limit=1', ['X-Clas-Site-Key' => self::KEY])
            ->assertStatus(401);
    }

    public function test_the_key_alone_returns_listings(): void
    {
        $this->getJson('/v1/listings/public?limit=2', ['X-Clas-Site-Key' => self::KEY])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['items']]);
    }

    public function test_an_anonymous_caller_is_not_given_contact_details(): void
    {
        $withContact = DB::table('land')
            ->where('active', 'Y')
            ->where('visibility_status', 'public')
            ->where(function ($q) {
                $q->whereNotNull('contact_email')->where('contact_email', '!=', '');
            })
            ->first();

        if ($withContact === null) {
            $this->markTestSkipped('No public listing carries a contact address.');
        }

        $body = $this->getJson(
            '/v1/listings/public-detail?id='.$withContact->land_id,
            ['X-Clas-Site-Key' => self::KEY],
        )->assertStatus(200)->json('data.item');

        $this->assertNull($body['contact_email'], 'An anonymous caller was given a landowner address.');
        $this->assertNull($body['contact_phone'], 'An anonymous caller was given a landowner number.');

        // The flag that decides the button's wording still comes through.
        $this->assertArrayHasKey('has_public_contact', $body);
    }

    public function test_a_listing_that_is_not_public_is_not_served(): void
    {
        $id = DB::table('land')->max('land_id') + 1;

        // land.owner is a foreign key, so the fixture borrows a real one.
        $owner = DB::table('land')->value('owner');

        DB::table('land')->insert([
            'land_id' => $id,
            'land_name' => 'Guest browsing fixture',
            'owner' => $owner,
            'active' => 'Y',
            'visibility_status' => 'private',
            'people_allowed' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        try {
            $this->getJson('/v1/listings/public-detail?id='.$id, ['X-Clas-Site-Key' => self::KEY])
                ->assertStatus(404);
        } finally {
            DB::table('land')->where('land_id', $id)->delete();
        }
    }
}
