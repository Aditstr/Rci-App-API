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
use Tests\TestCase;

class ParalegalConsultationTest extends TestCase
{
    use RefreshDatabase;

    // ─── Queue ──────────────────────────────────────────────────

    public function test_queue_lists_only_queued_consultations(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();

        $queued = $this->createConsultation($client, 'Konsultasi antre');
        $this->createConsultation($client, 'Konsultasi antre kedua');

        $paid = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => 'Kasus berbayar',
            'description' => 'Deskripsi kasus berbayar.',
            'category' => 'general',
            'status' => 'submitted',
        ]);

        $response = $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations/queue')
            ->assertOk()
            ->assertJsonCount(2, 'data.data')
            ->assertJsonPath('data.meta.total', 2);

        $refs = collect($response->json('data.data'))->pluck('public_ref')->all();

        $this->assertContains($queued->public_ref, $refs);
        $this->assertNotContains($paid->public_ref, $refs);
    }

    public function test_queue_payload_has_no_case_or_client_data(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client, 'Konsultasi rahasia');

        $response = $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations/queue')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'data' => [
                        ['public_ref', 'category', 'waiting_since'],
                    ],
                ],
            ])
            ->assertJsonPath('data.data.0.public_ref', $case->public_ref)
            ->assertJsonMissingPath('data.data.0.case_id')
            ->assertJsonMissingPath('data.data.0.case_number')
            ->assertJsonMissingPath('data.data.0.title')
            ->assertJsonMissingPath('data.data.0.description')
            ->assertJsonMissingPath('data.data.0.client_id')
            ->assertJsonMissingPath('data.data.0.client');

        $this->assertSame(
            ['public_ref', 'category', 'waiting_since'],
            array_keys($response->json('data.data.0')),
        );
    }

    public function test_client_and_lawyer_cannot_access_the_queue(): void
    {
        $client = $this->clientWithMembership();
        $lawyer = User::factory()->create(['role' => 'lawyer']);

        $this->actingAs($client)
            ->getJson('/api/v1/paralegal/consultations/queue')
            ->assertForbidden();

        $this->actingAs($lawyer)
            ->getJson('/api/v1/paralegal/consultations/queue')
            ->assertForbidden();
    }

    public function test_paralegal_without_approved_profile_cannot_access_the_queue(): void
    {
        $paralegal = User::factory()->create(['role' => 'paralegal']);

        $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations/queue')
            ->assertForbidden();

        ExpertProfile::create([
            'user_id' => $paralegal->id,
            'license_number' => 'PL-PENDING',
            'experience_years' => 2,
            'verification_status' => 'pending',
        ]);

        $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations/queue')
            ->assertForbidden();
    }

    // ─── Accept ─────────────────────────────────────────────────

    public function test_paralegal_can_accept_a_queued_consultation(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client, 'Konsultasi diterima');

        $response = $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk()
            ->assertJsonPath('data.public_ref', $case->public_ref)
            ->assertJsonPath('data.case_id', $case->id)
            ->assertJsonPath('data.consultation_status', LegalCase::CONSULTATION_ASSIGNED)
            ->assertJsonPath('data.permissions.can_release', true);

        $this->assertNotNull($response->json('data.assigned_at'));
        $this->assertSame(LegalCase::CONSULTATION_ASSIGNED, $case->fresh()->consultation_status);

        $assignment = ConsultationAssignment::firstOrFail();

        $this->assertSame($case->id, $assignment->case_id);
        $this->assertSame($paralegal->id, $assignment->paralegal_id);
        $this->assertSame($case->id, $assignment->active_case_id);
        $this->assertSame('active', $assignment->status);

        $this->assertDatabaseHas('audit_events', [
            'action' => 'consultation.assigned',
            'subject_id' => $case->id,
            'actor_id' => $paralegal->id,
        ]);

        $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations/queue')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');
    }

    public function test_second_accept_returns_conflict_and_creates_nothing_extra(): void
    {
        $first = $this->paralegal();
        $second = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($first)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();

        $this->actingAs($second)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertStatus(409)
            ->assertJsonPath('code', 'ASSIGNMENT_CONFLICT')
            ->assertJsonMissingPath('data.case_id');

        $this->assertDatabaseCount('consultation_assignments', 1);
        $this->assertDatabaseCount('consultation_honoraria', 1);
        $this->assertSame(1, AuditEvent::where('action', 'consultation.assigned')->count());
    }

    public function test_paralegal_cannot_accept_own_consultation(): void
    {
        $paralegal = $this->paralegal();
        $this->subscribe($paralegal);
        $case = $this->createConsultation($paralegal);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertForbidden();

        $this->assertDatabaseCount('consultation_assignments', 0);
    }

    public function test_unapproved_paralegal_cannot_accept(): void
    {
        $paralegal = $this->paralegal(['verification_status' => 'pending']);
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertForbidden();

        $this->assertDatabaseCount('consultation_assignments', 0);
    }

    public function test_expired_client_membership_cancels_and_commits_before_409(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        Subscription::where('user_id', $client->id)->update(['ends_at' => now()->subDay()]);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertStatus(409)
            ->assertJsonPath('code', 'MEMBERSHIP_EXPIRED')
            ->assertJsonMissingPath('data.case_id');

        $this->assertSame(LegalCase::CONSULTATION_CANCELLED, $case->fresh()->consultation_status);
        $this->assertDatabaseCount('consultation_assignments', 0);
        $this->assertDatabaseCount('consultation_honoraria', 0);

        $this->assertDatabaseHas('audit_events', [
            'action' => 'consultation.cancelled',
            'reason_code' => 'membership_expired',
            'subject_id' => $case->id,
        ]);
    }

    // ─── Honorarium ─────────────────────────────────────────────

    public function test_accept_creates_one_pending_honorarium(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();

        $honorarium = ConsultationHonorarium::firstOrFail();

        $this->assertSame($case->id, $honorarium->case_id);
        $this->assertSame($paralegal->id, $honorarium->paralegal_id);
        $this->assertNull($honorarium->amount);
        $this->assertNull($honorarium->period);
        $this->assertSame('pending_amount', $honorarium->status);
        $this->assertSame('membership', $honorarium->funding_source);
        $this->assertNull($honorarium->honorarium_invoice_id);

        $this->assertDatabaseCount('honorarium_invoices', 0);
        $this->assertDatabaseCount('commission_items', 0);
        $this->assertDatabaseCount('service_payments', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('escrow_reconciliation_items', 0);
    }

    // ─── Release and reassignment ───────────────────────────────

    public function test_paralegal_can_release_before_the_consultation_starts(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", [
                'reason' => 'unavailable',
            ])
            ->assertOk()
            ->assertJsonPath('data.public_ref', $case->public_ref)
            ->assertJsonPath('data.consultation_status', LegalCase::CONSULTATION_QUEUED)
            ->assertJsonMissingPath('data.case_id');

        $assignment = ConsultationAssignment::firstOrFail();

        $this->assertSame('released', $assignment->status);
        $this->assertNull($assignment->active_case_id);
        $this->assertNotNull($assignment->released_at);
        $this->assertSame('unavailable', $assignment->release_reason);
        $this->assertSame(LegalCase::CONSULTATION_QUEUED, $case->fresh()->consultation_status);
        $this->assertSame('void', ConsultationHonorarium::firstOrFail()->status);

        $this->assertDatabaseHas('audit_events', [
            'action' => 'consultation.released',
            'reason_code' => 'unavailable',
            'subject_id' => $case->id,
        ]);
    }

    public function test_release_by_another_paralegal_is_rejected(): void
    {
        $owner = $this->paralegal();
        $other = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($owner)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();

        $this->actingAs($other)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", [
                'reason' => 'conflict',
            ])
            ->assertForbidden();

        $this->assertSame('active', ConsultationAssignment::firstOrFail()->status);
    }

    public function test_release_is_rejected_after_the_consultation_starts(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();

        $case->forceFill([
            'consultation_status' => LegalCase::CONSULTATION_IN_PROGRESS,
            'consultation_started_at' => now(),
        ])->save();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", [
                'reason' => 'unavailable',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'RELEASE_NOT_ALLOWED');

        $this->assertSame('active', ConsultationAssignment::firstOrFail()->status);
    }

    public function test_release_rejects_unknown_reason(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();

        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", [
                'reason' => 'bored',
            ])
            ->assertUnprocessable();
    }

    public function test_released_case_can_be_reassigned_with_a_new_honorarium(): void
    {
        $first = $this->paralegal();
        $second = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($first)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();

        $this->actingAs($first)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", [
                'reason' => 'out_of_scope',
            ])
            ->assertOk();

        $this->actingAs($second)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();

        $this->assertSame(2, ConsultationAssignment::count());
        $this->assertSame(2, ConsultationHonorarium::count());
        $this->assertSame(LegalCase::CONSULTATION_ASSIGNED, $case->fresh()->consultation_status);

        $oldAssignment = ConsultationAssignment::where('paralegal_id', $first->id)->firstOrFail();
        $newAssignment = ConsultationAssignment::where('paralegal_id', $second->id)->firstOrFail();

        $this->assertSame('released', $oldAssignment->status);
        $this->assertNull($oldAssignment->active_case_id);
        $this->assertSame('active', $newAssignment->status);
        $this->assertSame($case->id, $newAssignment->active_case_id);

        $this->assertSame('void', ConsultationHonorarium::where('paralegal_id', $first->id)->firstOrFail()->status);
        $this->assertSame('pending_amount', ConsultationHonorarium::where('paralegal_id', $second->id)->firstOrFail()->status);
    }

    // ─── History ────────────────────────────────────────────────

    public function test_active_history_only_contains_the_paralegals_active_assignments(): void
    {
        $paralegal = $this->paralegal();
        $other = $this->paralegal();
        $client = $this->clientWithMembership();

        $own = $this->createConsultation($client, 'Milik saya');
        $this->acceptAs($paralegal, $own);

        $foreign = $this->createConsultation($client, 'Milik orang lain');
        $this->acceptAs($other, $foreign);

        $released = $this->createConsultation($client, 'Sudah dilepas');
        $this->acceptAs($paralegal, $released);
        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/{$released->public_ref}/release", [
                'reason' => 'unavailable',
            ])
            ->assertOk();

        $response = $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations?filter=active')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.public_ref', $own->public_ref)
            ->assertJsonPath('data.data.0.permissions.can_release', true)
            ->assertJsonStructure([
                'data' => [
                    'data' => [
                        [
                            'public_ref',
                            'case_id',
                            'title',
                            'category',
                            'consultation_status',
                            'assigned_at',
                            'consultation_completed_at',
                            'client' => ['name'],
                            'permissions' => ['can_release'],
                        ],
                    ],
                ],
            ])
            ->assertJsonMissingPath('data.data.0.description')
            ->assertJsonMissingPath('data.data.0.client.email')
            ->assertJsonMissingPath('data.data.0.client.phone');

        $this->assertSame('Milik saya', $response->json('data.data.0.title'));
    }

    public function test_default_history_filter_is_active(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.public_ref', $case->public_ref);
    }

    public function test_completed_history_only_contains_completed_assignments(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();

        $completed = $this->createConsultation($client, 'Selesai');
        ConsultationAssignment::create([
            'case_id' => $completed->id,
            'paralegal_id' => $paralegal->id,
            'active_case_id' => null,
            'status' => 'completed',
            'assigned_at' => now()->subDays(2),
        ]);
        $completed->forceFill([
            'consultation_status' => LegalCase::CONSULTATION_COMPLETED,
            'consultation_completed_at' => now(),
        ])->save();

        $active = $this->createConsultation($client, 'Masih aktif');
        $this->acceptAs($paralegal, $active);

        $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations?filter=completed')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.public_ref', $completed->public_ref)
            ->assertJsonPath('data.data.0.consultation_status', LegalCase::CONSULTATION_COMPLETED)
            ->assertJsonPath('data.data.0.permissions.can_release', false);
    }

    public function test_invalid_history_filter_is_rejected(): void
    {
        $paralegal = $this->paralegal();

        $this->actingAs($paralegal)
            ->getJson('/api/v1/paralegal/consultations?filter=released')
            ->assertUnprocessable();
    }

    // ─── Detail access ──────────────────────────────────────────

    public function test_owner_client_can_still_view_the_detail(): void
    {
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->actingAs($client)
            ->getJson("/api/v1/rci/consultations/{$case->public_ref}")
            ->assertOk()
            ->assertJsonPath('data.public_ref', $case->public_ref);
    }

    public function test_assigned_paralegal_can_view_the_detail(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);

        $this->actingAs($paralegal)
            ->getJson("/api/v1/rci/consultations/{$case->public_ref}")
            ->assertOk()
            ->assertJsonPath('data.public_ref', $case->public_ref)
            ->assertJsonMissingPath('data.client.email')
            ->assertJsonMissingPath('data.client.phone');
    }

    public function test_completed_assignment_keeps_read_access(): void
    {
        $paralegal = $this->paralegal();
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        ConsultationAssignment::create([
            'case_id' => $case->id,
            'paralegal_id' => $paralegal->id,
            'active_case_id' => null,
            'status' => 'completed',
            'assigned_at' => now()->subDay(),
        ]);
        $case->forceFill(['consultation_status' => LegalCase::CONSULTATION_COMPLETED])->save();

        $this->actingAs($paralegal)
            ->getJson("/api/v1/rci/consultations/{$case->public_ref}")
            ->assertOk();
    }

    public function test_released_unassigned_and_lawyer_cannot_view_the_detail(): void
    {
        $released = $this->paralegal();
        $unassigned = $this->paralegal();
        $lawyer = User::factory()->create(['role' => 'lawyer']);
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client);

        $this->acceptAs($released, $case);
        $this->actingAs($released)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", [
                'reason' => 'unavailable',
            ])
            ->assertOk();

        $this->actingAs($released)
            ->getJson("/api/v1/rci/consultations/{$case->public_ref}")
            ->assertNotFound();

        $this->actingAs($unassigned)
            ->getJson("/api/v1/rci/consultations/{$case->public_ref}")
            ->assertNotFound();

        $this->actingAs($lawyer)
            ->getJson("/api/v1/rci/consultations/{$case->public_ref}")
            ->assertNotFound();
    }

    // ─── Helpers ────────────────────────────────────────────────

    private function paralegal(array $profileOverrides = []): User
    {
        $user = User::factory()->create([
            'role' => 'paralegal',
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

        $this->subscribe($user);

        return $user;
    }

    private function subscribe(User $user): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id,
            'plan_name' => 'pro',
            'price' => '20000.00',
            'currency' => 'IDR',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
        ]);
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
}
