<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ExotelService
{
    private function baseUrl(): string
    {
        $c = config('exotel');

        return "https://{$c['subdomain']}/v1/Accounts/{$c['sid']}";
    }

    private function client()
    {
        return Http::withBasicAuth(config('exotel.api_key'), config('exotel.api_token'))
            ->acceptJson()
            ->timeout(15);
    }

    /**
     * Click-to-call: Exotel rings the agent first (From), then connects the customer (To).
     * The customer sees CallerId (your ExoPhone).
     */
    public function connectCall(string $agentNumber, string $customerNumber, string $customCallId): array
    {
        $callbackUrl = url('/api/webhooks/exotel/status') . '?secret=' . config('exotel.webhook_secret');

        $res = $this->client()->asForm()->post($this->baseUrl() . '/Calls/connect.json', [
            'From' => $agentNumber,
            'To' => $customerNumber,
            'CallerId' => config('exotel.caller_id'),
            'CallType' => 'trans',
            'Record' => 'true',
            'StatusCallback' => $callbackUrl,
            'StatusCallbackEvents[0]' => 'answered',
            'StatusCallbackEvents[1]' => 'terminal',
            'StatusCallbackContentType' => 'application/json',
            'CustomField' => $customCallId, // our calls.id, returned in callback
        ]);

        if ($res->failed()) {
            throw new RuntimeException('Exotel error: ' . $res->body());
        }

        $call = $res->json('Call');

        return is_array($call) ? $call : ($res->json() ?? []);
    }

    public function getCallDetails(string $callSid): array
    {
        $res = $this->client()->get($this->baseUrl() . "/Calls/{$callSid}.json", ['details' => 'true']);
        if ($res->failed()) {
            throw new RuntimeException('Exotel error: ' . $res->body());
        }
        $call = $res->json('Call');

        return is_array($call) ? $call : ($res->json() ?? []);
    }

    public function createCoworker(User $employee): void
    {
        foreach (['sid', 'api_key', 'api_token'] as $setting) {
            if (blank(config("exotel.{$setting}"))) {
                throw new RuntimeException("Exotel configuration is missing {$setting}.");
            }
        }

        [$firstName, $lastName] = array_pad(
            preg_split('/\s+/', trim($employee->name), 2) ?: [],
            2,
            ''
        );

        $url = 'https://ccm-api.exotel.com/v2/accounts/' . rawurlencode((string) config('exotel.sid')) . '/users';
        try {
            $response = $this->client()->post($url, [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $employee->email,
                'mobile' => $employee->phone,
                'role' => 'user',
            ]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Could not connect to Exotel to create the co-worker.', previous: $exception);
        }

        if ($response->failed()) {
            Log::error('Exotel co-worker request failed', [
                'url'    => $url,
                'status' => $response->status(),
                'body'   => \Illuminate\Support\Str::limit($response->body(), 800),
            ]);

            $providerMessage = $response->json('response.error_data.description')
                ?? $response->json('message')
                ?? $response->json('error')
                ?? $response->json('detail');

            $detail = is_string($providerMessage) && trim($providerMessage) !== ''
                ? ': ' . mb_substr(trim($providerMessage), 0, 300)
                : '';

            throw new RuntimeException(
                'Exotel co-worker creation failed with HTTP ' . $response->status() . $detail . '.'
            );
        }
    }

    public function getCallList(): array
    {
        foreach (['sid', 'api_key', 'api_token'] as $setting) {
            if (blank(config("exotel.{$setting}"))) {
                throw new RuntimeException("Exotel configuration is missing {$setting}.");
            }
        }

        $calls = [];
        $metadata = null;
        $after = null;
        $seenCursors = [];

        do {
            $query = [
                'PageSize' => 100,
                'SortBy' => 'DateCreated:desc',
            ];
            if ($after !== null) {
                $query['After'] = $after;
            }

            $response = $this->client()->get($this->baseUrl() . '/Calls.json', $query);
            if ($response->failed()) {
                throw new RuntimeException('Exotel call-list request failed with HTTP ' . $response->status() . '.');
            }

            $page = $response->json('Calls');
            if (is_array($page) && isset($page['Call'])) {
                $page = $page['Call'];
            } elseif (is_array($page) && isset($page['Sid'])) {
                $page = [$page];
            }
            if (! is_array($page)) {
                throw new RuntimeException('Exotel returned an invalid call-list response.');
            }
            foreach ($page as $call) {
                $calls[] = $call;
            }

            $nextPageUri = $response->json('Metadata.NextPageUri');
            if ($metadata === null) {
                $metadata = $response->json('Metadata', []);
            }
            $after = $this->cursorFromUri($nextPageUri);
            if ($after !== null) {
                if (isset($seenCursors[$after])) {
                    throw new RuntimeException('Exotel repeated a call-list pagination cursor.');
                }
                $seenCursors[$after] = true;
            }
        } while ($after !== null);

        $reportedTotal = $metadata['Total'] ?? null;
        if (is_numeric($reportedTotal) && (int) $reportedTotal > count($calls)) {
            throw new RuntimeException('Exotel reported more calls than it returned across its pagination pages.');
        }

        return [
            'calls' => $calls,
            'metadata' => is_array($metadata) ? $metadata : [],
        ];
    }

    private function cursorFromUri(mixed $uri): ?string
    {
        if (! is_string($uri) || $uri === '') {
            return null;
        }

        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $cursor = $query['After'] ?? null;

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }
}
