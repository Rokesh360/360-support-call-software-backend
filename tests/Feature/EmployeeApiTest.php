<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmployeeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_can_escalate_call_to_another_employee(): void
    {
        $employee = User::factory()->create([
            'email' => 'escalating-agent@example.com',
            'phone' => '+919876543210',
        ]);
        $targetEmployee = User::factory()->create([
            'email' => 'target-agent@example.com',
            'phone' => '+919876543211',
        ]);

        $token = $this->postJson('/api/employee/login', [
            'email' => 'escalating-agent@example.com',
            'password' => 'password',
        ])->assertOk()->json('token');

        $repository = app(\App\Repositories\CallRepository::class);
        $call = $repository->createOutgoing($employee->id, [
            'agent_number' => '+919876543210',
            'customer_number' => '+919876543212',
        ]);
        $call->latestLog()->update(['status' => 'completed']);

        $this->withToken($token)
            ->patchJson("/api/employee/calls/{$call->id}", [
                'disposition' => 'escalated',
                'disposition_reason' => 'Customer requires billing review.',
                'escalated_to' => $targetEmployee->id,
                'notes' => 'Escalated for follow-up.',
            ])
            ->assertOk()
            ->assertJsonPath('latest_log.disposition', 'escalated')
            ->assertJsonPath('latest_log.escalated_to_user_id', $targetEmployee->id)
            ->assertJsonPath('latest_log.escalated_to.id', $targetEmployee->id);

        $this->assertDatabaseHas('call_logs', [
            'call_id' => $call->id,
            'disposition' => 'escalated',
            'escalated_to_user_id' => $targetEmployee->id,
        ]);

        $logCount = $call->logs()->count();
        app(\App\Repositories\CallRepository::class)->updateFromExotel($call, [
            'Sid' => 'employee-escalation-sync',
            'Status' => 'completed',
            'Direction' => 'outbound',
            'From' => '+919876543210',
            'To' => '+919876543212',
            'EventType' => 'call_status',
        ]);

        $this->assertSame($logCount, $call->fresh()->logs()->count());
        $this->assertDatabaseHas('call_logs', [
            'call_id' => $call->id,
            'disposition' => 'escalated',
            'escalated_to_user_id' => $targetEmployee->id,
        ]);

        $this->withToken($token)
            ->getJson('/api/employee/escalation-options')
            ->assertOk()
            ->assertJsonMissing(['id' => $employee->id])
            ->assertJsonFragment(['id' => $targetEmployee->id]);
    }

    public function test_admin_can_create_employee_and_employee_can_log_in(): void
    {
        config([
            'exotel.sid' => 'test-account',
            'exotel.api_key' => 'test-key',
            'exotel.api_token' => 'test-token',
        ]);
        Http::fake([
            'https://ccm-api.exotel.com/v2/accounts/test-account/users' => Http::response(['id' => 'exotel-user-1'], 201),
        ]);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $response = $this->withToken($this->loginToken($admin->email))
            ->postJson('/api/employees', [
                'name' => 'Call Agent',
                'email' => 'agent@example.com',
                'phone' => '+919876543210',
                'password' => 'agent-password',
            ])
            ->assertCreated()
            ->assertJsonPath('employee.email', 'agent@example.com')
            ->assertJsonPath('employee.phone', '+919876543210')
            ->assertJsonPath('exotel_role', 'user');

        $this->assertDatabaseHas('users', [
            'id' => $response->json('employee.id'),
            'is_admin' => false,
        ]);
        $this->assertNotNull($response->json('employee.exotel_synced_at'));
        $this->assertTrue(Hash::check('agent-password', User::find($response->json('employee.id'))->password));
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://ccm-api.exotel.com/v2/accounts/test-account/users'
            && $request->method() === 'POST'
            && $request['first_name'] === 'Call'
            && $request['last_name'] === 'Agent'
            && $request['email'] === 'agent@example.com'
            && $request['mobile'] === '+919876543210'
            && $request['role'] === 'user');

        $employeeToken = $this->postJson('/api/employee/login', [
            'email' => 'agent@example.com',
            'password' => 'agent-password',
        ])->assertOk()->assertJsonStructure(['token', 'token_type', 'expires_at', 'user' => ['id', 'name', 'email', 'phone']])
            ->json('token');

        $this->withToken($employeeToken)->getJson('/api/employee/me')->assertOk();
        $this->withToken($employeeToken)->getJson('/api/employees')->assertUnauthorized();
        $this->postJson('/api/employee/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertUnauthorized();
    }

    public function test_existing_employee_can_retry_exotel_sync_after_provider_failure(): void
    {
        config([
            'exotel.sid' => 'test-account',
            'exotel.api_key' => 'test-key',
            'exotel.api_token' => 'test-token',
        ]);
        Http::fakeSequence()
            ->push(['message' => 'Insufficient user-management permission'], 403)
            ->push(['id' => 'exotel-user-2'], 201);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $adminToken = $this->loginToken($admin->email);

        $this->withToken($adminToken)->postJson('/api/employees', [
            'name' => 'Retry Agent',
            'email' => 'retry@example.com',
            'phone' => '+919876543210',
            'password' => 'agent-password',
        ])->assertStatus(502)
            ->assertJsonPath('exotel_error', 'Exotel co-worker creation failed with HTTP 403: Insufficient user-management permission.');

        $employee = User::query()->where('email', 'retry@example.com')->firstOrFail();
        $this->assertNull($employee->exotel_synced_at);

        $this->withToken($adminToken)
            ->postJson("/api/employees/{$employee->id}/exotel-sync")
            ->assertOk()
            ->assertJsonPath('exotel_synced', true)
            ->assertJsonPath('exotel_role', 'user');

        $this->assertNotNull($employee->fresh()->exotel_synced_at);
        Http::assertSentCount(2);
    }

    public function test_employee_call_lists_and_details_are_scoped_to_their_id_or_phone(): void
    {
        $employee = User::factory()->create([
            'email' => 'agent@example.com',
            'phone' => '+919876543210',
        ]);
        $contact = Contact::create([
            'name' => 'Customer One',
            'phone' => '+919876543212',
            'email' => 'customer@example.com',
            'company' => 'Example Co',
            'created_by' => $employee->id,
        ]);
        $anotherEmployee = User::factory()->create(['phone' => '+919876543211']);
        $token = $this->postJson('/api/employee/login', [
            'email' => 'agent@example.com',
            'password' => 'password',
        ])->assertOk()->json('token');

        $ownedCall = Call::create([
            'agent_id' => $employee->id,
            'direction' => 'outbound',
            'agent_number' => '+919876543210',
            'customer_number' => $contact->phone,
            'status' => 'completed',
        ]);
        $importedCall = Call::create([
            'direction' => 'inbound',
            'agent_number' => '+919876543210',
            'customer_number' => '+919876543213',
            'status' => 'busy',
        ]);
        $otherCall = Call::create([
            'agent_id' => $anotherEmployee->id,
            'direction' => 'outbound',
            'agent_number' => '+919876543211',
            'customer_number' => '+919876543214',
            'status' => 'completed',
        ]);

        $history = $this->withToken($token)
            ->getJson('/api/employee/calls');

        $history->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $ownedCall->id])
            ->assertJsonFragment(['id' => $importedCall->id]);

        $ownedHistory = collect($history->json('data'))->firstWhere('id', $ownedCall->id);
        $this->assertNotNull($ownedHistory);
        $this->assertSame($employee->id, $ownedHistory['agent']['id']);
        $this->assertSame($employee->name, $ownedHistory['agent']['name']);
        $this->assertSame($employee->email, $ownedHistory['agent']['email']);
        $this->assertSame($contact->id, $ownedHistory['contact']['id']);
        $this->assertSame($contact->name, $ownedHistory['contact']['name']);
        $this->assertSame($contact->phone, $ownedHistory['contact']['phone']);
        $this->assertSame($contact->name, $ownedHistory['customer_name']);

        $this->withToken($token)
            ->getJson('/api/employee/calls/failed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $importedCall->id);

        $this->withToken($token)->getJson("/api/employee/calls/{$ownedCall->id}")->assertOk();
        $this->withToken($token)->getJson("/api/employee/calls/{$otherCall->id}")->assertNotFound();
        $this->withToken($token)->getJson("/api/employee/calls/{$otherCall->id}/recording")->assertNotFound();
        $this->withToken($token)->getJson('/api/calls')->assertUnauthorized();
    }

    public function test_employee_can_complete_query_only_after_their_call_is_completed(): void
    {
        $employee = User::factory()->create(['email' => 'agent@example.com']);
        $token = $this->postJson('/api/employee/login', [
            'email' => 'agent@example.com',
            'password' => 'password',
        ])->assertOk()->json('token');

        $completedCall = Call::create([
            'agent_id' => $employee->id,
            'direction' => 'outbound',
            'customer_number' => '+919876543210',
            'status' => 'completed',
        ]);
        $activeCall = Call::create([
            'agent_id' => $employee->id,
            'direction' => 'outbound',
            'customer_number' => '+919876543211',
            'status' => 'in-progress',
        ]);
        $otherEmployeeCall = Call::create([
            'direction' => 'outbound',
            'customer_number' => '+919876543212',
            'status' => 'completed',
        ]);

        $this->withToken($token)
            ->patchJson("/api/employee/calls/{$completedCall->id}", [
                'query_status' => 'completed',
                'notes' => 'Client query resolved.',
            ])
            ->assertOk()
            ->assertJsonPath('query_status', 'completed')
            ->assertJsonPath('status', 'completed');

        $this->withToken($token)
            ->patchJson("/api/employee/calls/{$activeCall->id}", ['query_status' => 'completed'])
            ->assertStatus(422);

        $this->withToken($token)
            ->patchJson("/api/employee/calls/{$otherEmployeeCall->id}", ['query_status' => 'completed'])
            ->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/employee/calls?query_status=completed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $completedCall->id);

        $this->assertDatabaseHas('calls', [
            'id' => $completedCall->id,
            'query_status' => 'completed',
            'status' => 'completed',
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
