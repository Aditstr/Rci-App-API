<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\AuditEvent;
use App\Models\ConsultationAssignment;
use App\Models\ConsultationHonorarium;
use App\Models\ExpertProfile;
use App\Models\LegalCase;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ConsultationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConsultationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    // ─── Cancellation ───────────────────────────────────────────

    public function test_owner_can_cancel_a_queued_consultation(): void
    {
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($client)
            ->postJson("/api/v1/rci/consultations/{$case->public_ref}/cancel")
            ->assertOk()
            ->assertJsonPath('data.consultation_status', LegalCase::CONSULTATION_CANCELLED);

        $case->refresh();

        $this->assertSame(LegalCase::CONSULTATION_CANCELLED, $case->consultation_status);
        $this->assertDatabaseCount('consultation_assignments', 0);
        $this->assertDatabaseCount('consultation_honoraria', 0);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'consultation.cancelled',
            'reason_code' => 'client_cancelled',
            'subject_id' => $case->id,
            'actor_id' => $client->id,
        ]);
    }

    public function test_cancelling_an_assigned_consultation_releases_the_assignment(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $assignment = ConsultationAssignment::firstOrFail();
        $honorarium = ConsultationHonorarium::firstOrFail();

        $this->actingAs($client)
            ->postJson("/api/v1/rci/consultations/{$case->public_ref}/cancel")
            ->assertOk();

        $case->refresh();
        $assignment->refresh();
        $honorarium->refresh();

        $this->assertSame(LegalCase::CONSULTATION_CANCELLED, $case->consultation_status);
        $this->assertSame('released', $assignment->status);
        $this->assertSame('client_cancelled', $assignment->release_reason);
        $this->assertNotNull($assignment->released_at);
        $this->assertNull($assignment->active_case_id);
        $this->assertSame('void', $honorarium->status);
        $this->assertNull($honorarium->amount);

        // No refund, invoice, wallet, or escrow row is created.
        $this->assertDatabaseCount('consultation_honoraria', 1);
        $this->assertDatabaseCount('honorarium_invoices', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('audit_events', 3);
    }

    public function test_other_actors_cannot_cancel_a_consultation(): void
    {
        $client = $this->clientWithMembership();
        $otherClient = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $lawyer = $this->lawyer();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->postJson("/api/v1/rci/consultations/{$case->public_ref}/cancel")
            ->assertForbidden();

        $this->actingAs($otherClient)
            ->postJson("/api/v1/rci/consultations/{$case->public_ref}/cancel")
            ->assertNotFound();

        foreach ([$paralegal, $lawyer] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/rci/consultations/{$case->public_ref}/cancel")
                ->assertForbidden();
        }

        $this->assertSame(LegalCase::CONSULTATION_ASSIGNED, $case->fresh()->consultation_status);
        $this->assertSame('active', ConsultationAssignment::firstOrFail()->status);
        $this->assertSame(0, AuditEvent::where('action', 'consultation.cancelled')->count());
    }

    public function test_cancellation_is_rejected_after_start_and_when_repeated(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();

        $started = $this->createConsultation($client);
        $this->acceptAs($paralegal, $started);
        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$started->id}/messages", ['message' => 'Mulai'])
            ->assertCreated();

        $this->actingAs($client)
            ->postJson("/api/v1/rci/consultations/{$started->public_ref}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('code', 'CANCELLATION_NOT_ALLOWED');

        $queued = $this->createConsultation($client);
        $this->actingAs($client)
            ->postJson("/api/v1/rci/consultations/{$queued->public_ref}/cancel")
            ->assertOk();

        $this->actingAs($client)
            ->postJson("/api/v1/rci/consultations/{$queued->public_ref}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('code', 'CANCELLATION_NOT_ALLOWED');

        $this->assertSame(1, AuditEvent::where('action', 'consultation.cancelled')
            ->where('subject_id', $queued->id)
            ->count());

        // A cancelled consultation cannot be accepted again.
        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$queued->public_ref}/accept")
            ->assertStatus(409);
    }

    public function test_cancellation_rolls_back_when_the_audit_row_fails(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        DB::statement("CREATE TRIGGER fail_cancel_audit BEFORE INSERT ON audit_events BEGIN SELECT RAISE(ABORT, 'forced failure'); END");

        $this->actingAs($client)
            ->postJson("/api/v1/rci/consultations/{$case->public_ref}/cancel")
            ->assertStatus(500);

        $this->assertSame(LegalCase::CONSULTATION_ASSIGNED, $case->fresh()->consultation_status);
        $this->assertSame('active', ConsultationAssignment::firstOrFail()->status);
        $this->assertSame('pending_amount', ConsultationHonorarium::firstOrFail()->status);
    }

    public function test_cancellation_preserves_earlier_assignment_history(): void
    {
        $client = $this->clientWithMembership();
        $first = $this->paralegal();
        $second = $this->paralegal();
        $case = $this->createConsultation($client);

        $this->acceptAs($first, $case);
        $this->actingAs($first)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", ['reason' => 'unavailable'])
            ->assertOk();
        $this->acceptAs($second, $case);

        $this->actingAs($client)
            ->postJson("/api/v1/rci/consultations/{$case->public_ref}/cancel")
            ->assertOk();

        $this->assertDatabaseCount('consultation_assignments', 2);
        $this->assertDatabaseCount('consultation_honoraria', 2);

        $this->assertDatabaseHas('consultation_assignments', [
            'paralegal_id' => $first->id,
            'status' => 'released',
            'release_reason' => 'unavailable',
        ]);
        $this->assertDatabaseHas('consultation_assignments', [
            'paralegal_id' => $second->id,
            'status' => 'released',
            'release_reason' => 'client_cancelled',
        ]);

        $this->assertSame(2, ConsultationHonorarium::where('status', 'void')->count());
    }

    // ─── Completion ─────────────────────────────────────────────

    public function test_active_paralegal_can_complete_a_running_consultation(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);
        $this->startConsultation($client, $case);

        $honorarium = ConsultationHonorarium::firstOrFail();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/complete")
            ->assertOk()
            ->assertJsonPath('data.consultation_status', LegalCase::CONSULTATION_COMPLETED);

        $case->refresh();
        $assignment = ConsultationAssignment::firstOrFail();
        $honorarium->refresh();

        $this->assertSame(LegalCase::CONSULTATION_COMPLETED, $case->consultation_status);
        $this->assertNotNull($case->consultation_completed_at);
        $this->assertSame('completed', $assignment->status);
        $this->assertNull($assignment->active_case_id);
        $this->assertNull($assignment->released_at);
        $this->assertSame($paralegal->id, $assignment->paralegal_id);
        $this->assertSame('pending_amount', $honorarium->status);
        $this->assertNull($honorarium->amount);
        $this->assertDatabaseCount('honorarium_invoices', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame(1, AuditEvent::where('action', 'consultation.completed')->count());

        $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations?filter=completed')
            ->assertOk()
            ->assertJsonPath('data.data.0.public_ref', $case->public_ref);

        // Completed consultations are read-only in chat.
        $this->actingAs($client)
            ->getJson("/api/v1/cases/{$case->id}/messages")
            ->assertOk();
        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Lagi'])
            ->assertForbidden();
        $this->actingAs($paralegal)
            ->getJson("/api/v1/expert/cases/{$case->id}/messages")
            ->assertOk();
        $this->actingAs($paralegal)
            ->postJson("/api/v1/expert/cases/{$case->id}/messages", ['message' => 'Lagi'])
            ->assertForbidden();
    }

    public function test_completion_requires_an_in_progress_consultation(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/complete")
            ->assertStatus(409)
            ->assertJsonPath('code', 'COMPLETION_NOT_ALLOWED');

        $this->assertSame(LegalCase::CONSULTATION_ASSIGNED, $case->fresh()->consultation_status);
        $this->assertSame('active', ConsultationAssignment::firstOrFail()->status);
        $this->assertSame(0, AuditEvent::where('action', 'consultation.completed')->count());
    }

    public function test_unassigned_paralegal_cannot_complete(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);
        $this->startConsultation($client, $case);

        $this->actingAs($this->paralegal())
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/complete")
            ->assertForbidden()
            ->assertJsonPath('code', 'COMPLETION_NOT_ALLOWED');

        $this->assertSame(LegalCase::CONSULTATION_IN_PROGRESS, $case->fresh()->consultation_status);
    }

    public function test_client_and_lawyer_cannot_invoke_completion(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);
        $this->startConsultation($client, $case);

        foreach ([$client, $this->lawyer()] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/complete")
                ->assertForbidden();
        }
    }

    public function test_released_assignment_cannot_complete(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", ['reason' => 'unavailable'])
            ->assertOk();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/complete")
            ->assertForbidden()
            ->assertJsonPath('code', 'COMPLETION_NOT_ALLOWED');

        $this->assertSame(LegalCase::CONSULTATION_QUEUED, $case->fresh()->consultation_status);
        $this->assertSame(0, AuditEvent::where('action', 'consultation.completed')->count());
    }

    public function test_completed_consultation_cannot_be_completed_again(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);
        $this->startConsultation($client, $case);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/complete")
            ->assertOk();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/complete")
            ->assertForbidden();

        $this->assertSame(1, AuditEvent::where('action', 'consultation.completed')->count());
        $this->assertSame(LegalCase::CONSULTATION_COMPLETED, $case->fresh()->consultation_status);
    }

    public function test_completion_rolls_back_when_the_audit_row_fails(): void
    {
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);
        $this->startConsultation($client, $case);

        DB::statement("CREATE TRIGGER fail_complete_audit BEFORE INSERT ON audit_events BEGIN SELECT RAISE(ABORT, 'forced failure'); END");

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/complete")
            ->assertStatus(500);

        $this->assertSame(LegalCase::CONSULTATION_IN_PROGRESS, $case->fresh()->consultation_status);
        $this->assertNull($case->fresh()->consultation_completed_at);
        $this->assertSame('active', ConsultationAssignment::firstOrFail()->status);
        $this->assertSame(0, AuditEvent::where('action', 'consultation.completed')->count());
    }

    // ─── Helpers ────────────────────────────────────────────────

    private function paralegal(): User
    {
        return $this->expertWithRole('paralegal');
    }

    private function lawyer(): User
    {
        return $this->expertWithRole('lawyer');
    }

    private function expertWithRole(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
        ]);

        ExpertProfile::create([
            'user_id' => $user->id,
            'license_number' => 'PL-'.strtoupper(bin2hex(random_bytes(3))),
            'experience_years' => 3,
            'verification_status' => 'approved',
            'is_verified' => true,
        ]);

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

    private function createConsultation(User $client): LegalCase
    {
        return app(ConsultationService::class)->create($client, [
            'title' => 'Konsultasi',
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

    private function startConsultation(User $client, LegalCase $case): void
    {
        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Mulai konsultasi'])
            ->assertCreated();

        $this->assertSame(
            LegalCase::CONSULTATION_IN_PROGRESS,
            $case->fresh()->consultation_status,
        );
    }
}
