<?php

namespace Tests\Feature\Api\V1;

use App\Services\PipedriveSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pushing accounts into the CRM.
 *
 * Every request is faked; nothing here touches the real Pipedrive.
 *
 * The assertions that matter are about **shape**, because this is a port
 * across an API version. The old body is v1, and v2 moved the ground
 * underneath it: `email` became `emails`, `label` became `label_ids`, custom
 * fields left the root for `custom_fields`, and a monetary field became an
 * object rather than a value with a `_currency` sibling. Posting the v1 body
 * to v2 is accepted in parts and silently drops the rest, so a person would
 * arrive with no address, no membership status and no subscription — and
 * nothing would look wrong from this side.
 */
class PipedriveSyncTest extends TestCase
{
    /** @var array<int, int> */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => env('CONTRACT_DB', 'clas'),
            'services.pipedrive.api_token' => 'probe-token',
            'services.pipedrive.company_domain' => 'clas',
        ]);

        try {
            DB::table('user')->limit(1)->get();
        } catch (\Throwable $e) {
            $this->markTestSkipped('clas database not reachable: '.$e->getMessage());
        }

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if ($this->made !== []) {
            // Subscriptions first: `user_subscription` carries a foreign key
            // onto `user`, so the parent cannot go until its children have.
            DB::table('user_subscription')->whereIn('user_id', $this->made)->delete();
            DB::table('profile')->whereIn('user_id', $this->made)->delete();
            DB::table('user')->whereIn('id', $this->made)->delete();
        }

        parent::tearDown();
    }

    public function test_it_is_off_without_a_token(): void
    {
        config(['services.pipedrive.api_token' => '']);
        $this->account();

        $this->assertSame([], app(PipedriveSync::class)->due());
    }

    public function test_an_account_with_no_crm_id_is_pushed_and_recorded(): void
    {
        $this->fakeOk();
        $id = $this->account();

        $tally = app(PipedriveSync::class)->run();

        $this->assertGreaterThanOrEqual(1, $tally['created']);
        $this->assertSame(
            9911,
            (int) DB::table('profile')->where('user_id', $id)->value('pipedrive_person_id'),
        );
    }

    public function test_an_account_already_in_the_crm_is_left_alone(): void
    {
        $id = $this->account(['pipedrive_person_id' => 4242]);

        $this->assertNotContains($id, $this->dueIds());
    }

    /** A zero means not synced, the same as null. */
    public function test_a_zero_crm_id_counts_as_unsynced(): void
    {
        $id = $this->account(['pipedrive_person_id' => 0]);

        $this->assertContains($id, $this->dueIds());
    }

    /** Persons goes to v2 — v1 Persons is out of support. */
    public function test_the_person_is_created_on_v2(): void
    {
        $this->fakeOk();
        $this->account();

        app(PipedriveSync::class)->run();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v2/persons'));
    }

    /** The note stays on v1, because v2 has no Notes endpoint. */
    public function test_the_note_is_created_on_v1(): void
    {
        $this->fakeOk();
        $id = $this->account();
        $this->subscriptionFor($id);

        app(PipedriveSync::class)->run();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/notes'));
    }

    /**
     * The token travels in a header, not the URL.
     *
     * v1 took `?api_token=`, which put a live credential into every access
     * log and error report that recorded the URL.
     */
    public function test_the_token_is_sent_as_a_header(): void
    {
        $this->fakeOk();
        $this->account();

        app(PipedriveSync::class)->run();

        Http::assertSent(function ($request) {
            $this->assertSame('probe-token', $request->header('x-api-token')[0] ?? null);
            $this->assertStringNotContainsString('api_token=', $request->url());

            return true;
        });
    }

    /** The v2 body, field for field. */
    public function test_the_payload_is_in_v2_shape(): void
    {
        $id = $this->account(['phone' => '555-0100', 'occupation' => 'Guide']);
        $this->subscriptionFor($id);

        $person = app(PipedriveSync::class)->person(
            (object) ((array) DB::table('user as u')
                ->join('profile as p', 'p.user_id', '=', 'u.id')
                ->where('u.id', $id)
                ->first([
                    'u.id', 'u.username', 'u.email', 'p.name', 'p.first_name', 'p.last_name',
                    'p.phone', 'p.occupation', 'p.street', 'p.city', 'p.province',
                    'p.postal_code', 'p.country',
                ]))
        );

        // Renamed collections.
        $this->assertArrayHasKey('emails', $person);
        $this->assertArrayNotHasKey('email', $person);
        $this->assertArrayHasKey('phones', $person);
        $this->assertArrayNotHasKey('phone', $person);

        // label became label_ids, an array.
        $this->assertArrayHasKey('label_ids', $person);
        $this->assertIsArray($person['label_ids']);
        $this->assertArrayNotHasKey('label', $person);

        // Custom fields nest; nothing hash-like is left at the root.
        $this->assertArrayHasKey('custom_fields', $person);

        foreach (array_keys($person) as $key) {
            $this->assertDoesNotMatchRegularExpression(
                '/^[0-9a-f]{40}$/',
                (string) $key,
                'A custom field is still at the root, where v2 ignores it.'
            );
        }

        $fields = config('services.pipedrive.fields');

        // Multiple-option fields are arrays of numbers, not a joined string.
        $this->assertIsArray($person['custom_fields'][$fields['contact_type']]);
        $this->assertIsArray($person['custom_fields'][$fields['member_status']]);

        // Money is one object, not a value plus a _currency sibling.
        $amount = $person['custom_fields'][$fields['subscription_amount']];
        $this->assertSame(['value', 'currency'], array_keys($amount));
        $this->assertSame('CAD', $amount['currency']);
        $this->assertArrayNotHasKey(
            $fields['subscription_amount'].'_currency',
            $person['custom_fields'],
        );
    }

    /**
     * A refusal must not mark the account synced.
     *
     * Writing the id first would leave a person who is not in the CRM and
     * which nothing ever retries.
     */
    public function test_a_refusal_leaves_the_account_unsynced(): void
    {
        Http::fake(['*/api/v2/persons' => Http::response(['error' => 'nope'], 422)]);

        $id = $this->account();

        $tally = app(PipedriveSync::class)->run();

        $this->assertSame(1, $tally['failed']);
        $this->assertSame(0, $tally['created']);
        $this->assertNull(DB::table('profile')->where('user_id', $id)->value('pipedrive_person_id'));
    }

    /** A note that fails does not undo the person. */
    public function test_a_failed_note_does_not_lose_the_person(): void
    {
        Http::fake([
            '*/api/v2/persons' => Http::response(['data' => ['id' => 9911]]),
            '*/api/v1/notes' => Http::response(['error' => 'nope'], 500),
        ]);

        $id = $this->account();
        $this->subscriptionFor($id);

        $tally = app(PipedriveSync::class)->run();

        $this->assertSame(1, $tally['created']);
        $this->assertSame(0, $tally['noted']);
        $this->assertSame(
            9911,
            (int) DB::table('profile')->where('user_id', $id)->value('pipedrive_person_id'),
        );
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $id = $this->account();

        $tally = app(PipedriveSync::class)->run(dryRun: true);

        $this->assertGreaterThanOrEqual(1, $tally['due']);
        $this->assertSame(0, $tally['created']);
        $this->assertNull(DB::table('profile')->where('user_id', $id)->value('pipedrive_person_id'));
        Http::assertNothingSent();
    }

    // ---- helpers ---------------------------------------------------------

    /**
     * The happy path.
     *
     * Set per test rather than in setUp: `Http::fake()` merges its stubs
     * rather than replacing them, so a failure stub declared in a test would
     * lose to a success stub declared earlier — and the test would pass for
     * the wrong reason.
     */
    private function fakeOk(): void
    {
        Http::fake([
            '*/api/v2/persons' => Http::response(['data' => ['id' => 9911]]),
            '*/api/v1/notes' => Http::response(['data' => ['id' => 55]]),
        ]);
    }

    /** @param array<string, mixed> $profile */
    private function account(array $profile = []): int
    {
        $now = time();
        $suffix = Str::random(10);

        $id = (int) DB::table('user')->insertGetId([
            'username' => 'crm_probe_'.$suffix,
            'email' => 'crm_probe_'.$suffix.'@dev.invalid',
            'password_hash' => bcrypt('probe'),
            'auth_key' => Str::random(32),
            'role' => 'LANDOWNER',
            'confirmed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
            'flags' => 0,
        ]);

        DB::table('profile')->insert(array_merge([
            'user_id' => $id,
            'name' => 'Crm Probe',
            'first_name' => 'Crm',
            'last_name' => 'Probe',
        ], $profile));

        $this->made[] = $id;

        return $id;
    }

    private function subscriptionFor(int $userId): void
    {
        DB::table('user_subscription')->insert([
            'user_id' => $userId,
            'subscription_type' => 5,
            'start_date' => now()->subYear()->format('Y-m-d'),
            'expiration_date' => now()->addYear()->format('Y-m-d'),
            'status' => 'Active',
            'auto_renew' => 0,
            'subscription_amount' => '9.99',
            'amount_paid' => '9.99',
        ]);
    }

    /** @return array<int, int> */
    private function dueIds(): array
    {
        return array_map(
            static fn (object $row): int => (int) $row->id,
            app(PipedriveSync::class)->due(),
        );
    }
}
