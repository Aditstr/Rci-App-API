<?php

namespace Tests\Feature\Api;

use App\Models\ChatMessage;
use App\Models\ComplianceFlag;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChatRoomTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $expert;
    private User $unauthorizedUser;
    private LegalCase $case;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = User::factory()->create(['role' => 'client']);
        $this->expert = User::factory()->create(['role' => 'lawyer']);
        
        // Create verified expert profile for the lawyer so they can bypass middleware
        \App\Models\ExpertProfile::create([
            'user_id' => $this->expert->id,
            'license_number' => 'L-98765',
            'experience_years' => 5,
            'verification_status' => 'approved',
            'is_verified' => true,
        ]);

        $this->unauthorizedUser = User::factory()->create(['role' => 'client']);

        $this->case = LegalCase::factory()->create([
            'client_id' => $this->client->id,
            'expert_id' => $this->expert->id,
            'status' => 'in_progress',
        ]);
    }

    public function test_unauthorized_user_cannot_view_messages()
    {
        $response = $this->actingAs($this->unauthorizedUser)->getJson("/api/v1/cases/{$this->case->id}/messages");

        $response->assertStatus(403)
                 ->assertJsonPath('success', false);
    }

    public function test_unauthorized_user_cannot_send_messages()
    {
        $response = $this->actingAs($this->unauthorizedUser)->postJson("/api/v1/cases/{$this->case->id}/messages", [
            'message' => 'Hello!',
        ]);

        $response->assertStatus(403)
                 ->assertJsonPath('success', false);
    }

    public function test_client_can_send_and_view_messages()
    {
        // Send
        $response = $this->actingAs($this->client)->postJson("/api/v1/cases/{$this->case->id}/messages", [
            'message' => 'Hello from client!',
        ]);

        $response->assertStatus(201)
                 ->assertJsonPath('success', true)
                 ->assertJsonPath('data.message', 'Hello from client!')
                 ->assertJsonPath('data.sender_id', $this->client->id);

        // View
        $response = $this->actingAs($this->client)->getJson("/api/v1/cases/{$this->case->id}/messages");

        $response->assertStatus(200)
                 ->assertJsonPath('success', true)
                 ->assertJsonCount(1, 'data')
                 ->assertJsonPath('data.0.message', 'Hello from client!');
    }

    public function test_expert_can_send_and_view_messages()
    {
        // Send
        $response = $this->actingAs($this->expert)->postJson("/api/v1/expert/cases/{$this->case->id}/messages", [
            'message' => 'Hello from expert!',
        ]);

        $response->assertStatus(201)
                 ->assertJsonPath('success', true)
                 ->assertJsonPath('data.message', 'Hello from expert!')
                 ->assertJsonPath('data.sender_id', $this->expert->id);

        // View
        $response = $this->actingAs($this->expert)->getJson("/api/v1/expert/cases/{$this->case->id}/messages");

        $response->assertStatus(200)
                 ->assertJsonPath('success', true)
                 ->assertJsonCount(1, 'data')
                 ->assertJsonPath('data.0.message', 'Hello from expert!');
    }

    public function test_user_can_mark_messages_as_read()
    {
        // Expert sends a message
        $this->actingAs($this->expert)->postJson("/api/v1/expert/cases/{$this->case->id}/messages", [
            'message' => 'Hello from expert!',
        ]);

        // Client marks messages as read
        $response = $this->actingAs($this->client)->putJson("/api/v1/cases/{$this->case->id}/messages/read");

        $response->assertStatus(200)
                 ->assertJsonPath('success', true);

        // Verify it was marked as read
        $this->assertDatabaseHas('chat_messages', [
            'message' => 'Hello from expert!',
            'is_read' => 0, // is_read is false by default in DB but we update read_at
        ]);
        
        $message = ChatMessage::where('message', 'Hello from expert!')->first();
        $this->assertNotNull($message->read_at);
    }

    public function test_high_risk_expert_payment_request_is_blocked_and_flagged(): void
    {
        $response = $this->actingAs($this->expert)->postJson("/api/v1/expert/cases/{$this->case->id}/messages", [
            'message' => 'Transfer langsung ke rekening pribadi saya BCA 1234567890.',
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'OFF_PLATFORM_PAYMENT_BLOCKED');

        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertDatabaseHas('compliance_flags', [
            'case_id' => $this->case->id,
            'subject_user_id' => $this->expert->id,
            'source' => ComplianceFlag::SOURCE_AUTOMATIC,
            'severity' => 'high',
            'status' => 'pending',
        ]);
    }

    public function test_client_can_report_expert_message_once(): void
    {
        $message = ChatMessage::create([
            'case_id' => $this->case->id,
            'sender_id' => $this->expert->id,
            'message' => 'Silakan lanjutkan pembahasan biaya.',
            'attachments' => [],
        ]);

        $endpoint = "/api/v1/cases/{$this->case->id}/messages/{$message->id}/report";

        $this->actingAs($this->client)->postJson($endpoint, [
            'notes' => 'Saya juga diminta menghubungi nomor pribadi.',
        ])->assertCreated()
            ->assertJsonPath('success', true);

        $this->actingAs($this->client)->postJson($endpoint)
            ->assertStatus(409);

        $this->assertDatabaseHas('compliance_flags', [
            'message_id' => $message->id,
            'reporter_id' => $this->client->id,
            'subject_user_id' => $this->expert->id,
            'source' => ComplianceFlag::SOURCE_USER_REPORT,
            'status' => 'pending',
        ]);
    }

    public function test_suspended_user_is_denied_and_all_tokens_are_revoked(): void
    {
        $token = $this->client->createToken('suspended-test')->plainTextToken;
        $this->client->update(['is_active' => false]);

        $this->getJson('/api/v1/auth/me', [
            'Authorization' => "Bearer {$token}",
        ])->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_completed_and_cancelled_cases_block_chat_and_uploads_while_keeping_history_readable(): void
    {
        Storage::fake('local');

        foreach (['completed', 'cancelled'] as $terminalStatus) {
            $this->case->update(['status' => $terminalStatus]);

            // Reading history remains allowed
            $this->actingAs($this->expert)->getJson("/api/v1/expert/cases/{$this->case->id}/messages")->assertOk();
            $this->actingAs($this->client)->getJson("/api/v1/cases/{$this->case->id}/messages")->assertOk();

            // Sending new chat messages is forbidden for both sides
            $this->actingAs($this->expert)
                ->postJson("/api/v1/expert/cases/{$this->case->id}/messages", ['message' => 'Masih bisa?'])
                ->assertForbidden();
            $this->actingAs($this->client)
                ->postJson("/api/v1/cases/{$this->case->id}/messages", ['message' => 'Masih bisa?'])
                ->assertForbidden();

            // Uploading new documents is forbidden for both sides
            $this->actingAs($this->expert)
                ->postJson("/api/v1/expert/cases/{$this->case->id}/documents", [
                    'file' => UploadedFile::fake()->create('susulan.pdf', 50, 'application/pdf'),
                ])
                ->assertForbidden();
            $this->actingAs($this->client)
                ->postJson("/api/v1/cases/{$this->case->id}/documents", [
                    'file' => UploadedFile::fake()->create('susulan.pdf', 50, 'application/pdf'),
                ])
                ->assertForbidden();
        }
    }
}
