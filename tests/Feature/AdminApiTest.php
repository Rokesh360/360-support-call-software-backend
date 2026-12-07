<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_login_issues_a_token_and_logout_revokes_it(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->forceFill(['is_admin' => true])->save();

        $response = $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'password',
        ])->assertOk()->assertJsonStructure(['token', 'token_type', 'expires_at', 'user']);

        $token = $response->json('token');

        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_non_admin_and_unauthenticated_users_cannot_access_call_records(): void
    {
        User::factory()->create(['email' => 'agent@example.com']);

        $this->getJson('/api/calls')->assertUnauthorized();
        $this->postJson('/api/login', [
            'email' => 'agent@example.com',
            'password' => 'password',
        ])->assertUnauthorized();
    }

    public function test_admin_can_update_client_query_status(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $call = Call::create([
            'direction' => 'outbound',
            'customer_number' => '+919876543210',
            'status' => 'completed',
        ]);

        $this->withToken($this->loginToken($admin->email))
            ->patchJson("/api/calls/{$call->id}", ['query_status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('query_status', 'completed')
            ->assertJsonPath('status', 'completed');

        $this->assertDatabaseHas('calls', [
            'id' => $call->id,
            'query_status' => 'completed',
        ]);
    }

    public function test_admin_can_list_failed_calls_and_manage_diversion_settings(): void
    {
        config([
            'exotel.sid' => 'test-account',
            'exotel.api_key' => 'test-key',
            'exotel.api_token' => 'test-token',
            'exotel.subdomain' => 'api.in.exotel.com',
        ]);
        Http::fake([
            'https://api.in.exotel.com/v1/Accounts/test-account/Calls.json*' => Http::response([
                'Metadata' => ['NextPageUri' => null],
                'Calls' => [],
            ]),
        ]);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->withToken($this->loginToken($admin->email))
            ->putJson('/api/call-diversion', [
                'enabled' => true,
                'destination_number' => '+919876543210',
            ])
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('destination_number', '+919876543210');

        Call::create([
            'direction' => 'outbound',
            'customer_number' => '+919876543211',
            'status' => 'no-answer',
        ]);
        Call::create([
            'direction' => 'inbound',
            'customer_number' => '+919876543212',
            'status' => 'completed',
        ]);

        $this->getJson('/api/calls/failed')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'no-answer')
            ->assertJsonCount(1, 'data');
    }

    public function test_failed_call_list_includes_failed_inbound_exotel_calls(): void
    {
        config([
            'exotel.sid' => 'test-account',
            'exotel.api_key' => 'test-key',
            'exotel.api_token' => 'test-token',
            'exotel.subdomain' => 'api.in.exotel.com',
        ]);
        Http::fake([
            'https://api.in.exotel.com/v1/Accounts/test-account/Calls.json*' => Http::response([
                'Metadata' => ['NextPageUri' => null],
                'Calls' => [[
                    'Sid' => 'exotel-failed-inbound',
                    'Direction' => 'inbound',
                    'From' => '+919876543210',
                    'To' => '+919876543211',
                    'Status' => 'busy',
                ]],
            ]),
        ]);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->withToken($this->loginToken($admin->email))
            ->getJson('/api/calls/failed')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.call_sid', 'exotel-failed-inbound')
            ->assertJsonPath('data.0.direction', 'inbound')
            ->assertJsonPath('data.0.status', 'busy');
    }

    public function test_exotel_webhook_requires_the_configured_secret_and_records_inbound_calls(): void
    {
        config(['exotel.webhook_secret' => 'test-webhook-secret']);

        $payload = [
            'CallSid' => 'exotel-inbound-123',
            'Direction' => 'inbound',
            'From' => '+919876543210',
            'To' => '+919876543211',
            'CallStatus' => 'not_answered',
            'ConversationDuration' => '00:02:30',
            'RecordingUrl' => 'https://cdn.example.com/recording.mp3',
            'StartTime' => '2026-11-24 10:00:00',
            'EndTime' => '2026-11-24 10:02:30',
        ];

        $this->postJson('/api/webhooks/exotel/status', $payload)->assertForbidden();

        $this->withHeader('X-Exotel-Webhook-Secret', 'test-webhook-secret')
            ->postJson('/api/webhooks/exotel/status', $payload)
            ->assertOk();

        $this->assertDatabaseHas('calls', [
            'call_sid' => 'exotel-inbound-123',
            'direction' => 'inbound',
            'customer_number' => '+919876543210',
            'status' => 'no-answer',
            'duration' => 150,
            'recording_url' => 'https://cdn.example.com/recording.mp3',
        ]);
    }

    public function test_exotel_webhook_maps_outbound_numbers_and_status_aliases(): void
    {
        config(['exotel.webhook_secret' => 'test-webhook-secret']);

        $payload = [
            'Sid' => 'exotel-outbound-123',
            'CustomField' => '42',
            'Direction' => 'outbound-api',
            'CallFrom' => '+919876543211',
            'CallTo' => '+919876543210',
            'Status' => 'cancelled',
        ];

        $existing = new Call([
            'direction' => 'outbound',
            'customer_number' => '+919876543210',
            'status' => 'queued',
        ]);
        $existing->id = 42;
        $existing->save();

        $this->withHeader('X-Exotel-Webhook-Secret', 'test-webhook-secret')
            ->postJson('/api/webhooks/exotel/status', $payload)
            ->assertOk();

        $this->assertDatabaseHas('calls', [
            'id' => 42,
            'call_sid' => 'exotel-outbound-123',
            'direction' => 'outbound',
            'agent_number' => '+919876543211',
            'customer_number' => '+919876543210',
            'status' => 'canceled',
        ]);
    }

    public function test_admin_call_list_imports_and_returns_calls_from_exotel(): void
    {
        config([
            'exotel.sid' => 'test-account',
            'exotel.api_key' => 'test-key',
            'exotel.api_token' => 'test-token',
            'exotel.subdomain' => 'api.in.exotel.com',
        ]);

        Http::fake([
            'https://api.in.exotel.com/v1/Accounts/test-account/Calls.json*' => Http::response([
                'Metadata' => ['Total' => 1, 'PageSize' => 100],
                'Calls' => [[
                    'Sid' => 'exotel-listed-call-123',
                    'Direction' => 'outbound-api',
                    'From' => '+919876543211',
                    'To' => '+919876543210',
                    'Status' => 'completed',
                    'Duration' => '45',
                    'RecordingUrl' => 'https://cdn.example.com/call.mp3',
                    'DateCreated' => '2026-11-24 10:00:00',
                    'StartTime' => '2026-11-24 10:00:00',
                    'EndTime' => '2026-11-24 10:00:45',
                ]],
            ]),
        ]);

        $admin = User::factory()->create([
            'phone' => '+919876543211',
        ]);
        $admin->forceFill(['is_admin' => true])->save();

        $this->withToken($this->loginToken($admin->email))
            ->getJson('/api/calls')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('exotel.reported_total', 1)
            ->assertJsonPath('exotel.fetched', 1)
            ->assertJsonPath('exotel.synced', 1)
            ->assertJsonPath('data.0.exotel_sid', 'exotel-listed-call-123')
            ->assertJsonPath('data.0.customer_number', '+919876543210')
            ->assertJsonPath('data.0.agent_number', '+919876543211')
            ->assertJsonPath('data.0.agent.id', $admin->id)
            ->assertJsonPath('data.0.latest_log.call_sid', 'exotel-listed-call-123')
            ->assertJsonPath('data.0.latest_log.duration', 45)
            ->assertJsonPath('data.0.latest_log.recording_url', 'https://cdn.example.com/call.mp3');

        $this->assertDatabaseHas('calls', [
            'exotel_sid' => 'exotel-listed-call-123',
            'from_number' => '+919876543211',
            'to_number' => '+919876543210',
            'user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('call_logs', [
            'call_sid' => 'exotel-listed-call-123',
            'status' => 'completed',
            'direction' => 'outbound',
        ]);
    }

    public function test_admin_call_history_resolves_employee_and_contact_by_phone_when_ids_are_missing(): void
    {
        config([
            'exotel.sid' => 'test-account',
            'exotel.api_key' => 'test-key',
            'exotel.api_token' => 'test-token',
            'exotel.subdomain' => 'api.in.exotel.com',
        ]);
        Http::fake([
            'https://api.in.exotel.com/v1/Accounts/test-account/Calls.json*' => Http::response([
                'Metadata' => ['NextPageUri' => null],
                'Calls' => [],
            ]),
        ]);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $call = Call::create([
            'from_number' => '09876543211',
            'to_number' => '09876543210',
        ]);
        $call->logs()->create([
            'event_type' => 'call_status',
            'direction' => 'outbound',
            'status' => 'completed',
        ]);

        $employee = User::factory()->create([
            'name' => 'Call Employee',
            'phone' => '+919876543211',
        ]);
        $contact = Contact::create([
            'name' => 'Call Customer',
            'phone' => '+919876543210',
            'created_by' => $admin->id,
        ]);

        $this->withToken($this->loginToken($admin->email))
            ->getJson('/api/calls')
            ->assertOk()
            ->assertJsonPath('data.0.id', $call->id)
            ->assertJsonPath('data.0.user_id', $employee->id)
            ->assertJsonPath('data.0.agent.id', $employee->id)
            ->assertJsonPath('data.0.agent.name', $employee->name)
            ->assertJsonPath('data.0.agent_name', $employee->name)
            ->assertJsonPath('data.0.contact_id', $contact->id)
            ->assertJsonPath('data.0.contact.id', $contact->id)
            ->assertJsonPath('data.0.customer_name', $contact->name);
    }

    public function test_call_history_returns_local_calls_and_exposes_exotel_sync_failure(): void
    {
        config([
            'exotel.sid' => 'test-account',
            'exotel.api_key' => 'test-key',
            'exotel.api_token' => 'test-token',
            'exotel.subdomain' => 'api.in.exotel.com',
        ]);
        Http::fake([
            'https://api.in.exotel.com/v1/Accounts/test-account/Calls.json*' => Http::response([], 401),
        ]);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $call = Call::create([
            'from_number' => '08040269589',
            'to_number' => '08925927110',
        ]);

        $this->withToken($this->loginToken($admin->email))
            ->getJson('/api/calls')
            ->assertOk()
            ->assertJsonPath('data.0.id', $call->id)
            ->assertJsonPath('exotel.sync_status', 'failed')
            ->assertJsonPath('exotel.error', 'Exotel rejected the request (HTTP 401). Check the API key, token, and account SID.');
    }

    public function test_admin_call_list_imports_all_exotel_pages_and_call_statuses(): void
    {
        config([
            'exotel.sid' => 'test-account',
            'exotel.api_key' => 'test-key',
            'exotel.api_token' => 'test-token',
            'exotel.subdomain' => 'api.in.exotel.com',
        ]);

        Http::fakeSequence()
            ->push([
                'Metadata' => ['NextPageUri' => '/v1/Accounts/test-account/Calls.json?After=next-cursor'],
                'Calls' => [[
                    'Sid' => 'exotel-failed-call',
                    'Direction' => 'outbound-api',
                    'From' => '+919876543211',
                    'To' => '+919876543210',
                    'Status' => 'failed',
                ]],
            ])
            ->push([
                'Metadata' => ['NextPageUri' => null],
                'Calls' => [
                    [
                        'Sid' => 'exotel-inbound-call',
                        'Direction' => 'inbound',
                        'From' => '+919876543210',
                        'To' => '+919876543211',
                        'Status' => 'completed',
                    ],
                    [
                        'Sid' => 'exotel-active-call',
                        'Direction' => 'outbound-api',
                        'From' => '+919876543211',
                        'To' => '+919876543212',
                        'Status' => 'in-progress',
                    ],
                ],
            ]);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $employee = User::factory()->create([
            'phone' => '+919876543211',
        ]);
        $contact = Contact::create([
            'name' => 'Synced Customer',
            'phone' => '+919876543210',
            'created_by' => $admin->id,
        ]);

        $this->withToken($this->loginToken($admin->email))
            ->getJson('/api/calls')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('exotel.fetched', 3)
            ->assertJsonPath('exotel.synced', 3);

        $this->assertDatabaseHas('calls', [
            'exotel_sid' => 'exotel-failed-call',
            'from_number' => '+919876543211',
            'to_number' => '+919876543210',
            'user_id' => $employee->id,
            'contact_id' => $contact->id,
        ]);
        $this->assertDatabaseHas('calls', [
            'exotel_sid' => 'exotel-inbound-call',
            'from_number' => '+919876543210',
            'to_number' => '+919876543211',
            'user_id' => $employee->id,
            'contact_id' => $contact->id,
        ]);
        $this->assertDatabaseHas('calls', [
            'exotel_sid' => 'exotel-active-call',
            'from_number' => '+919876543211',
            'to_number' => '+919876543212',
        ]);

        $this->assertDatabaseHas('call_logs', [
            'call_sid' => 'exotel-failed-call',
            'direction' => 'outbound',
            'status' => 'failed',
        ]);
        $this->assertDatabaseHas('call_logs', [
            'call_sid' => 'exotel-inbound-call',
            'direction' => 'inbound',
            'status' => 'completed',
        ]);
        $this->assertDatabaseHas('call_logs', [
            'call_sid' => 'exotel-active-call',
            'direction' => 'outbound',
            'status' => 'in-progress',
        ]);
    }

    public function test_answered_exotel_webhook_marks_call_in_progress(): void
    {
        config(['exotel.webhook_secret' => 'test-webhook-secret']);

        $call = Call::create([
            'customer_number' => '+919876543210',
            'agent_number' => '+919876543211',
        ]);

        $this->withHeader('X-Exotel-Webhook-Secret', 'test-webhook-secret')
            ->postJson('/api/webhooks/exotel/status', [
                'CallSid' => 'exotel-active-webhook',
                'CustomField' => (string) $call->id,
                'EventType' => 'answered',
                'Status' => 'in-progress',
                'Direction' => 'outbound-api',
                'From' => '+919876543211',
                'To' => '+919876543210',
            ])
            ->assertOk();

        $this->assertDatabaseHas('calls', [
            'id' => $call->id,
            'exotel_sid' => 'exotel-active-webhook',
        ]);

        $this->assertDatabaseHas('call_logs', [
            'call_id' => $call->id,
            'call_sid' => 'exotel-active-webhook',
            'direction' => 'outbound',
            'status' => 'in-progress',
        ]);
    }

    public function test_inbound_webhook_retries_keep_one_call_and_log_each_distinct_status_once(): void
    {
        config(['exotel.webhook_secret' => 'test-webhook-secret']);

        $payload = [
            'CallSid' => 'exotel-inbound-unique',
            'Direction' => 'inbound',
            'From' => '+919876543210',
            'To' => '+919876543211',
            'EventType' => 'call_status',
            'Status' => 'ringing',
        ];

        $this->withHeader('X-Exotel-Webhook-Secret', 'test-webhook-secret')
            ->postJson('/api/webhooks/exotel/status', $payload)
            ->assertOk();
        $this->postJson('/api/webhooks/exotel/status', $payload)->assertOk();

        $payload['Status'] = 'completed';
        $this->postJson('/api/webhooks/exotel/status', $payload)->assertOk();
        $this->postJson('/api/webhooks/exotel/status', $payload)->assertOk();

        $this->assertDatabaseCount('calls', 1);
        $this->assertDatabaseCount('call_logs', 2);
        $this->assertDatabaseHas('calls', [
            'exotel_sid' => 'exotel-inbound-unique',
            'customer_number' => '+919876543210',
            'agent_number' => '+919876543211',
        ]);
        $this->assertDatabaseHas('call_logs', [
            'call_sid' => 'exotel-inbound-unique',
            'direction' => 'inbound',
            'status' => 'ringing',
        ]);
        $this->assertDatabaseHas('call_logs', [
            'call_sid' => 'exotel-inbound-unique',
            'direction' => 'inbound',
            'status' => 'completed',
        ]);
    }

    public function test_outbound_webhook_attaches_to_the_existing_dial_record(): void
    {
        config(['exotel.webhook_secret' => 'test-webhook-secret']);

        $employee = User::factory()->create();
        $repository = app(\App\Repositories\CallRepository::class);
        $call = $repository->createOutgoing($employee->id, [
            'agent_number' => '+919876543211',
            'customer_number' => '+919876543210',
        ]);

        $payload = [
            'Sid' => 'exotel-outbound-unique',
            'CustomField' => (string) $call->id,
            'Direction' => 'outbound-api',
            'CallFrom' => '+919876543211',
            'CallTo' => '+919876543210',
            'EventType' => 'answered',
            'Status' => 'in-progress',
        ];

        $this->withHeader('X-Exotel-Webhook-Secret', 'test-webhook-secret')
            ->postJson('/api/webhooks/exotel/status', $payload)
            ->assertOk();
        $this->postJson('/api/webhooks/exotel/status', $payload)->assertOk();

        $this->assertDatabaseCount('calls', 1);
        $this->assertDatabaseCount('call_logs', 2);
        $this->assertDatabaseHas('calls', [
            'id' => $call->id,
            'exotel_sid' => 'exotel-outbound-unique',
        ]);
        $this->assertDatabaseHas('call_logs', [
            'call_id' => $call->id,
            'call_sid' => 'exotel-outbound-unique',
            'direction' => 'outbound',
            'status' => 'in-progress',
            'old_status' => 'queued',
        ]);
    }

    private function loginToken(string $email): string
    {
        return $this->postJson('/api/login', [
            'email' => $email,
            'password' => 'password',
        ])->assertOk()->json('token');
    }
}
