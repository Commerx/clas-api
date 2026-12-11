<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Talking to Pipedrive, across two API versions at once.
 *
 * Not a preference. Pipedrive deprecated the v1 Persons endpoints in April
 * 2025 and put them out of support on 1 August 2026 — still answering, but
 * with no guarantee and no fixes. Persons therefore goes to **v2**.
 *
 * Notes cannot follow. There is no v2 Notes endpoint: it is absent from the
 * v2 availability list and from the migration guide, and equally absent from
 * the deprecation list, which makes v1 its supported home rather than a
 * lingering one. Notes stays on **v1**. Checked 2026-12-10; worth asking
 * Pipedrive directly whether that is changing.
 *
 * The token moves too. v1 took it as a query parameter, which put a
 * credential in every URL and therefore in every access log and error
 * report. v2 documents the `x-api-token` header, and the header works for
 * both, so both use it here.
 */
class PipedriveClient
{
    public function isConfigured(): bool
    {
        return $this->token() !== '';
    }

    /**
     * Create a person, on v2.
     *
     * @param  array<string, mixed>  $person  already in v2 shape
     * @return int|null the new person's id, or null if Pipedrive refused
     */
    public function createPerson(array $person): ?int
    {
        $response = $this->request()->post($this->url('v2', 'persons'), $person);

        /*
         * Removing this check leaves every test passing: a refusal carries
         * no `data.id`, so the `is_numeric` guard below returns null on its
         * own. What this adds is the log line — and not trusting an id that
         * arrives on a non-2xx response, which is the case the id check
         * alone would wave through.
         */
        if (! $response->successful()) {
            Log::warning('Pipedrive refused a person.', [
                'status' => $response->status(),
                // The body carries Pipedrive's own error text and no
                // credential: the token is in a header, not the URL.
                'body' => mb_substr($response->body(), 0, 300),
            ]);

            return null;
        }

        $id = $response->json('data.id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Attach a note to a person, on v1.
     *
     * Returns whether it landed. A missing note is not worth failing the
     * sync over — the person is in the CRM either way, and that is the part
     * the next run cannot redo.
     */
    public function createNote(int $personId, string $content): bool
    {
        $response = $this->request()->post($this->url('v1', 'notes'), [
            'person_id' => $personId,
            'content' => $content,
        ]);

        if (! $response->successful()) {
            Log::warning('Pipedrive refused a note.', [
                'person_id' => $personId,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300),
            ]);

            return false;
        }

        return true;
    }

    private function request(): PendingRequest
    {
        return Http::withHeaders(['x-api-token' => $this->token()])
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.pipedrive.timeout', 15));
    }

    private function url(string $version, string $resource): string
    {
        return sprintf(
            'https://%s.pipedrive.com/api/%s/%s',
            trim((string) config('services.pipedrive.company_domain')),
            $version,
            $resource,
        );
    }

    private function token(): string
    {
        return trim((string) config('services.pipedrive.api_token'));
    }
}
