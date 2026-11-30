<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Answering an invitation to manage somebody's listing, from the app.
 *
 * This replaces the Accept and Decline links in the invitation mail, which
 * pointed at a page on the Yii application that is being retired. No emailed
 * code is involved: the old page required the invited person to be signed in
 * as the account the invitation named, and being that person is the whole
 * authorisation.
 *
 * The case that matters most here is the one the old page could never handle.
 * `land_managers.user_id` is resolved when the invitation is sent, so an
 * invitation to an address with no account stored 0 — and stayed invisible to
 * that person even after they signed up. Four of the six pending invitations
 * in production are in that state. Matching on the address as well is what
 * makes those answerable, so it has a test of its own in both directions.
 */
class ManagerInvitationTest extends TestCase
{
    private object $user;

    private int $landId;

    private int $otherUserId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
        ]);

        try {
            $user = DB::table('user')->where('username', 'contract_fixture')->first();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }

        if ($user === null) {
            $this->markTestSkipped('Fixture account missing; see tests/Fixtures/v1/README.md.');
        }

        $landId = DB::table('land')->where('land_name', 'Contract Fixture Land')->value('land_id');

        if ($landId === null) {
            $this->markTestSkipped('Fixture listing missing; see tests/Fixtures/v1/README.md.');
        }

        $other = DB::table('user')->where('id', '!=', $user->id)->value('id');

        if ($other === null) {
            $this->markTestSkipped('Needs a second account to stand in for somebody else.');
        }

        $this->user = $user;
        $this->landId = (int) $landId;
        $this->otherUserId = (int) $other;

        $this->clear();

        Mail::fake();
    }

    protected function tearDown(): void
    {
        if (isset($this->user)) {
            $this->clear();
        }

        parent::tearDown();
    }

    /**
     * The legacy shape: an invitation sent before the account existed.
     *
     * user_id is 0, not NULL, so neither a null check nor an id match finds
     * it. The address is the only thing that does, and without this the
     * person it was sent to never sees it.
     */
    public function test_an_invitation_with_no_account_is_found_by_its_address(): void
    {
        $id = $this->invite(['user_id' => 0, 'user_email' => $this->user->email]);

        $response = $this->getJson('/v1/user/invitations?token='.$this->user->auth_key)
            ->assertOk();

        $this->assertSame([$id], array_column($response->json('data.invitations'), 'id'));
    }

    /** The ordinary shape: resolved to an account when it was sent. */
    public function test_an_invitation_linked_by_account_is_found(): void
    {
        $id = $this->invite([
            'user_id' => (int) $this->user->id,
            // A different address on purpose: the link is the account id, and
            // people do change the email on their account.
            'user_email' => 'invited-under-an-old-address@dev.invalid',
        ]);

        $response = $this->getJson('/v1/user/invitations?token='.$this->user->auth_key)
            ->assertOk();

        $this->assertSame([$id], array_column($response->json('data.invitations'), 'id'));
    }

    public function test_the_listing_carries_what_the_app_needs_to_show_it(): void
    {
        $this->invite(['user_id' => 0, 'user_email' => $this->user->email]);

        $invitation = $this->getJson('/v1/user/invitations?token='.$this->user->auth_key)
            ->assertOk()
            ->json('data.invitations.0');

        $this->assertSame($this->landId, $invitation['land_id']);
        $this->assertSame('Contract Fixture Land', $invitation['listing_name']);
        $this->assertSame('Dale Manager', $invitation['invited_as']);
        $this->assertArrayHasKey('owner_name', $invitation);
    }

    public function test_accepting_records_it_and_claims_the_row(): void
    {
        $id = $this->invite(['user_id' => 0, 'user_email' => $this->user->email]);

        $this->postJson('/v1/user/invitations/respond', [
            'token' => $this->user->auth_key,
            'id' => $id,
            'status' => 'accepted',
        ])->assertOk();

        $row = DB::table('land_managers')->where('id', $id)->first();

        $this->assertSame('accepted', $row->status);
        $this->assertSame(
            (int) $this->user->id,
            (int) $row->user_id,
            'An accepted invitation that still holds 0 is one every other lookup misses.'
        );
    }

    public function test_declining_records_it(): void
    {
        $id = $this->invite(['user_id' => 0, 'user_email' => $this->user->email]);

        $this->postJson('/v1/user/invitations/respond', [
            'token' => $this->user->auth_key,
            'id' => $id,
            'status' => 'declined',
        ])->assertOk();

        $this->assertSame('declined', DB::table('land_managers')->where('id', $id)->value('status'));
    }

    public function test_an_answered_invitation_leaves_the_pending_list(): void
    {
        $id = $this->invite(['user_id' => 0, 'user_email' => $this->user->email]);

        $this->postJson('/v1/user/invitations/respond', [
            'token' => $this->user->auth_key,
            'id' => $id,
            'status' => 'accepted',
        ])->assertOk();

        $this->assertSame([], $this->getJson('/v1/user/invitations?token='.$this->user->auth_key)
            ->assertOk()
            ->json('data.invitations'));
    }

    /**
     * Somebody else's invitation is reported missing, not forbidden.
     *
     * These ids are sequential. A 403 would confirm that an invitation with
     * that id exists, which is enough to count them and to learn that a
     * given listing has one outstanding.
     */
    public function test_somebody_elses_invitation_cannot_be_answered(): void
    {
        $id = $this->invite([
            'user_id' => $this->otherUserId,
            'user_email' => 'somebody-else@dev.invalid',
        ]);

        $this->postJson('/v1/user/invitations/respond', [
            'token' => $this->user->auth_key,
            'id' => $id,
            'status' => 'accepted',
        ])->assertStatus(404);

        $this->assertSame(
            'pending',
            DB::table('land_managers')->where('id', $id)->value('status'),
            'It was answered despite belonging to another account.'
        );
    }

    public function test_an_invitation_cannot_be_answered_twice(): void
    {
        $id = $this->invite([
            'user_id' => 0,
            'user_email' => $this->user->email,
            'status' => 'accepted',
        ]);

        $this->postJson('/v1/user/invitations/respond', [
            'token' => $this->user->auth_key,
            'id' => $id,
            'status' => 'declined',
        ])->assertStatus(409);

        $this->assertSame('accepted', DB::table('land_managers')->where('id', $id)->value('status'));
    }

    public function test_a_status_other_than_accept_or_decline_is_refused(): void
    {
        $id = $this->invite(['user_id' => 0, 'user_email' => $this->user->email]);

        $this->postJson('/v1/user/invitations/respond', [
            'token' => $this->user->auth_key,
            'id' => $id,
            'status' => 'pending',
        ])->assertStatus(422);

        $this->assertSame('pending', DB::table('land_managers')->where('id', $id)->value('status'));
    }

    public function test_the_endpoints_need_a_token(): void
    {
        $this->getJson('/v1/user/invitations')->assertStatus(401);
        $this->postJson('/v1/user/invitations/respond', ['id' => 1, 'status' => 'accepted'])
            ->assertStatus(401);
    }

    // ---- helpers ---------------------------------------------------------

    /** @param array<string, mixed> $overrides */
    private function invite(array $overrides = []): int
    {
        return (int) DB::table('land_managers')->insertGetId(array_merge([
            'land_id' => $this->landId,
            'first_name' => 'Dale',
            'last_name' => 'Manager',
            'user_email' => 'invited@dev.invalid',
            'user_id' => 0,
            'status' => 'pending',
        ], $overrides));
    }

    private function clear(): void
    {
        DB::table('land_managers')
            ->where('land_id', $this->landId)
            ->where(function ($mine) {
                $mine->where('user_email', 'like', '%@dev.invalid')
                    ->orWhere('user_email', $this->user->email);
            })
            ->delete();
    }
}
