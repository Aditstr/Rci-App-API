<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\ChatMessageSent;
use App\Events\ConsultationMessageSent;
use App\Models\AuditEvent;
use App\Models\ChatMessage;
use App\Models\ConsultationAssignment;
use App\Models\ConsultationHonorarium;
use App\Models\ExpertProfile;
use App\Models\LegalCase;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ConsultationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConsultationChatTest extends TestCase
{
    use RefreshDatabase;

    // ─── Authorization: read ────────────────────────────────────

    public function test_owner_client_can_read_a_queued_consultation_room(): void
    {
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($client)
            ->getJson("/api/v1/cases/{$case->id}/messages")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(0, 'data');
    }

    public function test_active_paralegal_can_read_the_room(): void
    {
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($this->clientWithMembership());
        $this->acceptAs($paralegal, $case);

        $this->actingAs($paralegal)
            ->getJson("/api/v1/expert/cases/{$case->id}/messages")
            ->assertOk();
    }

    public function test_completed_paralegal_can_read_but_not_send_or_mark_read(): void
    {
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($this->clientWithMembership());
        $this->completeFor($paralegal, $case);

        $this->actingAs($paralegal)
            ->getJson("/api/v1/expert/cases/{$case->id}/messages")
            ->assertOk();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Halo'])
            ->assertForbidden();

        $this->actingAs($paralegal)
            ->putJson("/api/v1/expert/cases/{$case->id}/messages/read")
            ->assertForbidden();

        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_released_paralegal_cannot_read_or_send(): void
    {
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($this->clientWithMembership());
        $this->acceptAs($paralegal, $case);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", [
                'reason' => 'unavailable',
            ])
            ->assertOk();

        $this->actingAs($paralegal)
            ->getJson("/api/v1/expert/cases/{$case->id}/messages")
            ->assertForbidden();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Halo'])
            ->assertForbidden();
    }

    public function test_unassigned_paralegal_and_lawyer_cannot_read_or_send(): void
    {
        $case = $this->createConsultation($this->clientWithMembership());

        foreach ([$this->paralegal(), $this->lawyer()] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/expert/cases/{$case->id}/messages")
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Halo'])
                ->assertForbidden();
        }
    }

    // ─── Authorization: send ────────────────────────────────────

    public function test_owner_client_can_send_when_assigned_and_when_in_progress(): void
    {
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);
        $this->acceptAs($this->paralegal(), $case);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Pertanyaan pertama'])
            ->assertCreated();

        $this->assertSame(LegalCase::CONSULTATION_IN_PROGRESS, $case->fresh()->consultation_status);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Pertanyaan kedua'])
            ->assertCreated();

        $this->assertSame(2, ChatMessage::count());
    }

    public function test_client_cannot_send_while_queued_or_completed_or_cancelled(): void
    {
        $client = $this->clientWithMembership();

        $queued = $this->createConsultation($client);
        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$queued->id}/messages", ['message' => 'Halo'])
            ->assertForbidden();

        $completed = $this->createConsultation($client);
        $completed->forceFill(['consultation_status' => LegalCase::CONSULTATION_COMPLETED])->save();
        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$completed->id}/messages", ['message' => 'Halo'])
            ->assertForbidden();

        $cancelled = $this->createConsultation($client);
        $cancelled->forceFill(['consultation_status' => LegalCase::CONSULTATION_CANCELLED])->save();
        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$cancelled->id}/messages", ['message' => 'Halo'])
            ->assertForbidden();

        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_active_paralegal_can_send_and_mark_read(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Saya siap membantu'])
            ->assertCreated()
            ->assertJsonPath('data.is_mine', true);

        $this->actingAs($client)
            ->putJson("/api/v1/cases/{$case->id}/messages/read")
            ->assertOk();

        $this->assertNotNull(ChatMessage::firstOrFail()->read_at);
    }

    // ─── First message lifecycle ────────────────────────────────

    public function test_first_message_starts_the_consultation_once(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Halo'])
            ->assertCreated();

        $case->refresh();
        $this->assertSame(LegalCase::CONSULTATION_IN_PROGRESS, $case->consultation_status);
        $this->assertNotNull($case->consultation_started_at);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Halo juga'])
            ->assertCreated();

        $this->assertSame(
            1,
            AuditEvent::where('action', 'consultation.started')->count(),
        );
    }

    public function test_opening_the_room_does_not_start_the_consultation(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($client)
            ->getJson("/api/v1/cases/{$case->id}/messages")
            ->assertOk();

        $case->refresh();
        $this->assertSame(LegalCase::CONSULTATION_ASSIGNED, $case->consultation_status);
        $this->assertNull($case->consultation_started_at);
        $this->assertSame(0, AuditEvent::where('action', 'consultation.started')->count());
    }

    public function test_failed_message_insert_rolls_back_status_and_audit(): void
    {
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);
        $this->acceptAs($this->paralegal(), $case);

        DB::statement("CREATE TRIGGER fail_chat_insert BEFORE INSERT ON chat_messages BEGIN SELECT RAISE(ABORT, 'forced failure'); END");

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Halo'])
            ->assertStatus(500);

        $case->refresh();
        $this->assertSame(LegalCase::CONSULTATION_ASSIGNED, $case->consultation_status);
        $this->assertNull($case->consultation_started_at);
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertSame(0, AuditEvent::where('action', 'consultation.started')->count());
    }

    // ─── Membership expiry ──────────────────────────────────────

    public function test_membership_expired_before_first_message_cancels_and_commits(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        Subscription::where('user_id', $client->id)->update(['ends_at' => now()->subDay()]);

        Event::fake([ConsultationMessageSent::class, ChatMessageSent::class]);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Halo'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'MEMBERSHIP_EXPIRED');

        $case->refresh();
        $assignment = ConsultationAssignment::firstOrFail();

        $this->assertSame(LegalCase::CONSULTATION_CANCELLED, $case->consultation_status);
        $this->assertSame('released', $assignment->status);
        $this->assertNull($assignment->active_case_id);
        $this->assertSame('membership_expired', $assignment->release_reason);
        $this->assertSame('void', ConsultationHonorarium::firstOrFail()->status);
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'consultation.cancelled',
            'reason_code' => 'membership_expired',
            'subject_id' => $case->id,
        ]);

        Event::assertNotDispatched(ConsultationMessageSent::class);
        Event::assertNotDispatched(ChatMessageSent::class);
    }

    public function test_in_progress_consultation_survives_membership_expiry(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $case->forceFill([
            'consultation_status' => LegalCase::CONSULTATION_IN_PROGRESS,
            'consultation_started_at' => now(),
        ])->save();

        Subscription::where('user_id', $client->id)->update(['ends_at' => now()->subDay()]);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Lanjut'])
            ->assertCreated();

        $this->assertSame(LegalCase::CONSULTATION_IN_PROGRESS, $case->fresh()->consultation_status);
    }

    // ─── Attachments and documents ──────────────────────────────

    public function test_non_empty_attachments_are_rejected_for_consultations(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", [
                'message' => 'Dokumen',
                'attachments' => ['https://example.com/file.pdf'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ATTACHMENT_NOT_ALLOWED');

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", [
                'message' => 'Dokumen',
                'attachments' => ['https://example.com/file.pdf'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ATTACHMENT_NOT_ALLOWED');

        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_empty_attachments_do_not_break_consultation_messages(): void
    {
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);
        $this->acceptAs($this->paralegal(), $case);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", [
                'message' => 'Tanpa lampiran',
                'attachments' => [],
            ])
            ->assertCreated()
            ->assertJsonPath('data.attachments', []);
    }

    public function test_document_upload_is_rejected_for_consultations(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $file = UploadedFile::fake()->create('bukti.pdf', 100, 'application/pdf');

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/documents", ['file' => $file])
            ->assertForbidden();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/documents", ['file' => $file])
            ->assertForbidden();

        $this->assertDatabaseCount('case_documents', 0);
    }

    // ─── Paid regression ────────────────────────────────────────

    public function test_paid_chat_keeps_attachments_and_paid_document_upload(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $client = User::factory()->create(['role' => 'client']);
        $lawyer = $this->lawyer();
        $case = $this->paidCase($client, $lawyer);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", [
                'message' => 'Pesan paid',
                'attachments' => ['https://example.com/file.pdf'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.attachments.0', 'https://example.com/file.pdf')
            ->assertJsonPath('data.sender_id', $client->id);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/documents", [
                'file' => UploadedFile::fake()->create('bukti.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated();
    }

    public function test_paid_detail_endpoint_still_rejects_consultations(): void
    {
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($client)
            ->getJson("/api/v1/cases/{$case->id}")
            ->assertNotFound();
    }

    // ─── Resource and privacy ───────────────────────────────────

    public function test_consultation_resource_hides_identity_and_account_fields(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Dari paralegal'])
            ->assertCreated();

        $response = $this->actingAs($client)
            ->getJson("/api/v1/cases/{$case->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.attachments', [])
            ->assertJsonPath('data.0.is_mine', false)
            ->assertJsonPath('data.0.sender.name', $paralegal->name)
            ->assertJsonPath('data.0.sender.role', 'paralegal')
            ->assertJsonMissingPath('data.0.sender_id')
            ->assertJsonMissingPath('data.0.case_id')
            ->assertJsonMissingPath('data.0.sender.email')
            ->assertJsonMissingPath('data.0.sender.phone')
            ->assertJsonMissingPath('data.0.sender.bank_account_number');

        $this->assertSame(
            ['name', 'role'],
            array_keys($response->json('data.0.sender')),
        );

        $this->assertSame(
            ['id', 'message', 'attachments', 'is_read', 'read_at', 'created_at', 'is_mine', 'sender', 'reported_by_me', 'can_report'],
            array_keys($response->json('data.0')),
        );
    }

    public function test_messages_eager_load_senders_without_n_plus_one(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Satu'])
            ->assertCreated();
        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Dua'])
            ->assertCreated();
        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Tiga'])
            ->assertCreated();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($client)
            ->getJson("/api/v1/cases/{$case->id}/messages")
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $userQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'from "users"'))
            ->count();

        DB::disableQueryLog();

        $this->assertSame(1, $userQueries);
    }

    // ─── Broadcast ──────────────────────────────────────────────

    public function test_consultation_message_broadcasts_the_minimal_payload(): void
    {
        Event::fake([ConsultationMessageSent::class, ChatMessageSent::class]);

        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Halo'])
            ->assertCreated();

        Event::assertDispatched(ConsultationMessageSent::class, function (ConsultationMessageSent $event) use ($case): bool {
            $this->assertSame(
                'private-consultation.'.$case->public_ref,
                $event->broadcastOn()[0]->name,
            );

            $payload = $event->broadcastWith();

            $this->assertSame(
                ['id', 'sender_name', 'sender_role', 'message', 'attachments', 'created_at'],
                array_keys($payload),
            );
            $this->assertSame([], $payload['attachments']);
            $this->assertArrayNotHasKey('case_id', $payload);
            $this->assertArrayNotHasKey('sender_id', $payload);
            $this->assertArrayNotHasKey('client_id', $payload);
            $this->assertArrayNotHasKey('paralegal_id', $payload);

            return true;
        });

        Event::assertNotDispatched(ChatMessageSent::class);
    }

    public function test_no_event_is_dispatched_when_the_message_is_rejected(): void
    {
        Event::fake([ConsultationMessageSent::class, ChatMessageSent::class]);

        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        Subscription::where('user_id', $client->id)->update(['ends_at' => now()->subDay()]);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", [
                'message' => 'Halo',
                'attachments' => ['https://example.com/file.pdf'],
            ])
            ->assertStatus(422);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Halo'])
            ->assertStatus(409);

        Event::assertNotDispatched(ConsultationMessageSent::class);
        Event::assertNotDispatched(ChatMessageSent::class);
    }

    // ─── Channel authorization ──────────────────────────────────

    public function test_consultation_channel_uses_the_policy(): void
    {
        $client = $this->clientWithMembership();
        $active = $this->paralegal();
        $completed = $this->paralegal();
        $unassigned = $this->paralegal();
        $lawyer = $this->lawyer();

        $case = $this->createConsultation($client);
        $this->acceptAs($active, $case);

        $this->assertTrue($this->channelAllows('consultation.{publicRef}', $client, $case->public_ref));
        $this->assertTrue($this->channelAllows('consultation.{publicRef}', $active, $case->public_ref));
        $this->assertFalse($this->channelAllows('consultation.{publicRef}', $unassigned, $case->public_ref));
        $this->assertFalse($this->channelAllows('consultation.{publicRef}', $lawyer, $case->public_ref));

        $this->assertFalse(Gate::forUser($completed)->allows('message', $case));

        $this->actingAs($active)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", [
                'reason' => 'unavailable',
            ])
            ->assertOk();

        $this->assertFalse($this->channelAllows('consultation.{publicRef}', $active, $case->public_ref));

        $completedCase = $this->createConsultation($client);
        $this->completeFor($completed, $completedCase);

        $this->assertTrue($this->channelAllows('consultation.{publicRef}', $completed, $completedCase->public_ref));
    }

    public function test_paid_case_channel_rejects_consultations_and_allows_paid_cases(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->assertFalse($this->channelAllows('case.{id}', $client, $case->id));
        $this->assertFalse($this->channelAllows('case.{id}', $paralegal, $case->id));

        $paidClient = User::factory()->create(['role' => 'client']);
        $paidLawyer = $this->lawyer();
        $paid = $this->paidCase($paidClient, $paidLawyer);

        $this->assertTrue($this->channelAllows('case.{id}', $paidClient, $paid->id));
        $this->assertTrue($this->channelAllows('case.{id}', $paidLawyer, $paid->id));
    }

    // ─── Helpers ────────────────────────────────────────────────

    private function channelAllows(string $name, User $user, int|string $parameter): bool
    {
        $callback = Broadcast::driver()->getChannels()->get($name);

        $this->assertNotNull($callback, "Channel [{$name}] is not registered.");

        return (bool) $callback($user, $parameter);
    }

    private function paralegal(array $profileOverrides = []): User
    {
        return $this->expertWithRole('paralegal', $profileOverrides);
    }

    private function lawyer(array $profileOverrides = []): User
    {
        return $this->expertWithRole('lawyer', $profileOverrides);
    }

    private function expertWithRole(string $role, array $profileOverrides): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
        ]);

        ExpertProfile::create(array_merge([
            'user_id' => $user->id,
            'license_number' => 'PL-'.strtoupper(bin2hex(random_bytes(3))),
            'experience_years' => 3,
            'verification_status' => 'approved',
            'is_verified' => true,
        ], $profileOverrides));

        return $user;
    }

    private function clientWithMembership(): User
    {
        $user = User::factory()->create([
            'role' => 'client',
            'email_verified_at' => now(),
        ]);

        Subscription::create([
            'user_id' => $user->id,
            'plan_name' => 'pro',
            'price' => '20000.00',
            'currency' => 'IDR',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
        ]);

        return $user;
    }

    private function createConsultation(User $client, string $title = 'Konsultasi'): LegalCase
    {
        return app(ConsultationService::class)->create($client, [
            'title' => $title,
            'description' => 'Deskripsi konsultasi.',
            'category' => 'general',
        ]);
    }

    private function acceptAs(User $paralegal, LegalCase $case): void
    {
        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();
    }

    private function completeFor(User $paralegal, LegalCase $case): void
    {
        ConsultationAssignment::create([
            'case_id' => $case->id,
            'paralegal_id' => $paralegal->id,
            'active_case_id' => null,
            'status' => 'completed',
            'assigned_at' => now()->subDay(),
        ]);

        $case->forceFill([
            'consultation_status' => LegalCase::CONSULTATION_COMPLETED,
            'consultation_completed_at' => now(),
        ])->save();
    }

    private function paidCase(User $client, User $expert): LegalCase
    {
        return LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'expert_id' => $expert->id,
            'title' => 'Kasus paid',
            'description' => 'Deskripsi kasus paid.',
            'category' => 'general',
            'status' => 'in_progress',
        ]);
    }
}
