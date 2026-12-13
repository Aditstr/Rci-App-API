<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\AuditEvent;
use App\Models\LegalCase;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AiQuotaService;
use App\Services\ConsultationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConsultationApiTest extends TestCase
{
    use RefreshDatabase;

    // ─── Entitlement ────────────────────────────────────────────

    public function test_client_with_active_membership_can_create_a_consultation(): void
    {
        $client = $this->clientWithMembership();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Konsultasi berhasil diajukan.')
            ->assertJsonPath('data.consultation_status', LegalCase::CONSULTATION_QUEUED)
            ->assertJsonPath('data.category', 'general')
            ->assertJsonPath('data.consultation_consent_version', 'v1')
            ->assertJsonPath('data.paralegal', null)
            ->assertJsonPath('data.client.name', $client->name)
            ->assertJsonPath('data.client.role', 'client');

        $this->assertDatabaseCount('cases', 1);
    }

    public function test_client_without_membership_is_rejected(): void
    {
        $client = User::factory()->create(['role' => 'client']);

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'MEMBERSHIP_REQUIRED');

        $this->assertDatabaseCount('cases', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_expired_membership_is_rejected(): void
    {
        $client = User::factory()->create(['role' => 'client']);

        Subscription::create([
            'user_id' => $client->id,
            'plan_name' => 'pro',
            'price' => '20000.00',
            'currency' => 'IDR',
            'status' => 'active',
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->subDay(),
        ]);

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertForbidden()
            ->assertJsonPath('code', 'MEMBERSHIP_REQUIRED');

        $this->assertDatabaseCount('cases', 0);
    }

    public function test_non_client_role_cannot_create_a_consultation(): void
    {
        $lawyer = $this->clientWithMembership('lawyer');

        $this->actingAs($lawyer)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('cases', 0);
    }

    public function test_inactive_user_is_rejected(): void
    {
        $client = $this->clientWithMembership();
        $client->forceFill(['is_active' => false])->save();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        $this->assertDatabaseCount('cases', 0);
    }

    public function test_unverified_user_is_rejected(): void
    {
        $client = $this->clientWithMembership();
        $client->forceFill(['email_verified_at' => null, 'google_id' => null])->save();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('cases', 0);
    }

    // ─── Creation values ────────────────────────────────────────

    public function test_creation_sets_expected_case_values(): void
    {
        $client = $this->clientWithMembership();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertCreated();

        $case = LegalCase::firstOrFail();

        $this->assertSame($client->id, $case->client_id);
        $this->assertSame(LegalCase::CONSULTATION_QUEUED, $case->consultation_status);
        $this->assertSame('direct', $case->payment_mode);
        $this->assertFalse($case->is_marketplace);
        $this->assertSame('submitted', $case->status);
        $this->assertNotNull($case->public_ref);
        $this->assertTrue(Str::isUuid($case->public_ref));
        $this->assertNotNull($case->consultation_consent_at);
        $this->assertSame('v1', $case->consultation_consent_version);
        $this->assertNotNull($case->submitted_at);
        $this->assertNull($case->consultation_started_at);
        $this->assertNull($case->consultation_completed_at);
        $this->assertNull($case->expert_id);
        $this->assertNull($case->paralegal_id);

        $this->assertDatabaseCount('consultation_assignments', 0);
        $this->assertDatabaseCount('consultation_honoraria', 0);
    }

    public function test_client_cannot_forge_system_attributes(): void
    {
        $client = $this->clientWithMembership();
        $other = User::factory()->create(['role' => 'client']);
        $forgedAt = now()->subDays(2)->toIso8601String();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', array_merge($this->payload(), [
                'case_number' => 'HACK-001',
                'client_id' => $other->id,
                'status' => 'completed',
                'public_ref' => (string) Str::uuid(),
                'payment_mode' => 'escrow_legacy',
                'is_marketplace' => true,
                'consultation_status' => LegalCase::CONSULTATION_COMPLETED,
                'consultation_consent_at' => $forgedAt,
                'consultation_consent_version' => 'forged',
                'consultation_started_at' => $forgedAt,
                'consultation_completed_at' => $forgedAt,
            ]))
            ->assertCreated();

        $case = LegalCase::firstOrFail();

        $this->assertNotSame('HACK-001', $case->case_number);
        $this->assertSame($client->id, $case->client_id);
        $this->assertSame('submitted', $case->status);
        $this->assertSame(LegalCase::CONSULTATION_QUEUED, $case->consultation_status);
        $this->assertSame('direct', $case->payment_mode);
        $this->assertFalse($case->is_marketplace);
        $this->assertSame('v1', $case->consultation_consent_version);
        $this->assertNull($case->consultation_started_at);
        $this->assertNull($case->consultation_completed_at);
        $this->assertNotSame($forgedAt, $case->consultation_consent_at?->toIso8601String());
    }

    public function test_validation_rejects_missing_consent_and_invalid_category(): void
    {
        $client = $this->clientWithMembership();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', array_merge($this->payload(), ['consent' => false]))
            ->assertUnprocessable();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', array_merge($this->payload(), ['category' => 'not-a-category']))
            ->assertUnprocessable();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', array_merge($this->payload(), ['title' => str_repeat('a', 256)]))
            ->assertUnprocessable();

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', array_merge($this->payload(), ['description' => str_repeat('a', 2001)]))
            ->assertUnprocessable();

        $this->assertDatabaseCount('cases', 0);
    }

    // ─── Financial and quota isolation ──────────────────────────

    public function test_creation_has_no_financial_or_quota_side_effects(): void
    {
        $client = $this->clientWithMembership();
        $quotaBefore = app(AiQuotaService::class)->snapshot($client);

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertCreated();

        $this->assertDatabaseCount('wallets', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('service_payments', 0);
        $this->assertDatabaseCount('commission_items', 0);
        $this->assertDatabaseCount('escrow_reconciliation_items', 0);

        $this->assertSame($quotaBefore, app(AiQuotaService::class)->snapshot($client));
    }

    // ─── Audit ──────────────────────────────────────────────────

    public function test_creation_records_minimal_audit_metadata(): void
    {
        $client = $this->clientWithMembership();
        $client->update(['phone' => '081234567890']);

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertCreated();

        $case = LegalCase::firstOrFail();
        $audit = AuditEvent::where('action', 'consultation.requested')->firstOrFail();

        $this->assertSame($client->id, $audit->actor_id);
        $this->assertSame($case->id, $audit->subject_id);
        $this->assertSame(LegalCase::class, $audit->subject_type);
        $this->assertSame([
            'consultation_status' => LegalCase::CONSULTATION_QUEUED,
            'consent_version' => 'v1',
        ], $audit->after);
        $this->assertNull($audit->before);
        $this->assertNull($audit->reason_code);
        $this->assertNull($audit->ip);

        $encoded = json_encode($audit->after);
        $this->assertStringNotContainsString('Konsultasi saya', $encoded);
        $this->assertStringNotContainsString('Deskripsi konsultasi', $encoded);
        $this->assertStringNotContainsString($client->email, $encoded);
        $this->assertStringNotContainsString((string) $client->phone, $encoded);
    }

    public function test_audit_failure_rolls_back_the_case(): void
    {
        $client = $this->clientWithMembership();

        AuditEvent::creating(function (): void {
            throw new \RuntimeException('audit unavailable');
        });

        $this->actingAs($client)
            ->postJson('/api/v1/rci/consultations', $this->payload())
            ->assertStatus(500);

        $this->assertDatabaseCount('cases', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    // ─── List ───────────────────────────────────────────────────

    public function test_list_only_returns_the_clients_own_consultations(): void
    {
        $client = $this->clientWithMembership();
        $other = $this->clientWithMembership();

        $this->createConsultation($client, 'Konsultasi milik saya');
        $this->createConsultation($client, 'Konsultasi kedua saya');
        $this->createConsultation($other, 'Konsultasi orang lain');

        $paid = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => 'Kasus berbayar',
            'description' => 'Deskripsi kasus berbayar.',
            'category' => 'general',
            'status' => 'submitted',
        ]);

        $response = $this->actingAs($client)
            ->getJson('/api/v1/rci/consultations')
            ->assertOk()
            ->assertJsonCount(2, 'data.data')
            ->assertJsonPath('data.meta.total', 2);

        $titles = collect($response->json('data.data'))->pluck('title')->all();

        $this->assertContains('Konsultasi milik saya', $titles);
        $this->assertContains('Konsultasi kedua saya', $titles);
        $this->assertNotContains('Konsultasi orang lain', $titles);
        $this->assertNotContains('Kasus berbayar', $titles);
        $this->assertNull($paid->consultation_status);
    }

    public function test_list_is_paginated_newest_first(): void
    {
        $client = $this->clientWithMembership();

        foreach (range(1, 16) as $i) {
            Carbon::setTestNow(now()->addMinute());
            $this->createConsultation($client, "Konsultasi {$i}");
        }

        Carbon::setTestNow();

        $this->actingAs($client)
            ->getJson('/api/v1/rci/consultations')
            ->assertOk()
            ->assertJsonCount(15, 'data.data')
            ->assertJsonPath('data.meta.total', 16)
            ->assertJsonPath('data.data.0.title', 'Konsultasi 16');
    }

    // ─── Detail ─────────────────────────────────────────────────

    public function test_detail_returns_the_consultation_by_public_ref(): void
    {
        $client = $this->clientWithMembership();
        $case = $this->createConsultation($client, 'Konsultasi detail');

        $this->actingAs($client)
            ->getJson('/api/v1/rci/consultations/'.$case->public_ref)
            ->assertOk()
            ->assertJsonPath('data.public_ref', $case->public_ref)
            ->assertJsonPath('data.case_id', $case->id)
            ->assertJsonPath('data.title', 'Konsultasi detail')
            ->assertJsonPath('data.consultation_status', LegalCase::CONSULTATION_QUEUED)
            ->assertJsonPath('data.consultation_consent_version', 'v1')
            ->assertJsonStructure([
                'data' => [
                    'public_ref',
                    'case_id',
                    'category',
                    'consultation_status',
                    'title',
                    'description',
                    'client' => ['name', 'role'],
                    'paralegal',
                    'consultation_consent_version',
                    'consultation_started_at',
                    'consultation_completed_at',
                    'created_at',
                ],
            ])
            ->assertJsonMissingPath('data.client.email')
            ->assertJsonMissingPath('data.client.phone')
            ->assertJsonMissingPath('data.expert_id')
            ->assertJsonMissingPath('data.proposed_fee')
            ->assertJsonMissingPath('data.wallet')
            ->assertJsonMissingPath('data.case_number');
    }

    public function test_other_client_cannot_read_the_consultation(): void
    {
        $owner = $this->clientWithMembership();
        $intruder = $this->clientWithMembership();
        $case = $this->createConsultation($owner, 'Konsultasi rahasia');

        $this->actingAs($intruder)
            ->getJson('/api/v1/rci/consultations/'.$case->public_ref)
            ->assertNotFound()
            ->assertJsonMissing(['title' => 'Konsultasi rahasia']);
    }

    public function test_paid_case_is_not_reachable_as_a_consultation(): void
    {
        $client = $this->clientWithMembership();

        $paid = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => 'Kasus berbayar',
            'description' => 'Deskripsi kasus berbayar.',
            'category' => 'general',
            'status' => 'submitted',
        ]);
        $paid->forceFill(['public_ref' => (string) Str::uuid()])->save();

        $this->actingAs($client)
            ->getJson('/api/v1/rci/consultations/'.$paid->public_ref)
            ->assertNotFound();

        $this->actingAs($client)
            ->getJson('/api/v1/rci/consultations/'.Str::uuid())
            ->assertNotFound();
    }

    // ─── Helpers ────────────────────────────────────────────────

    /**
     * @return array{title: string, description: string, category: string, consent: bool}
     */
    private function payload(): array
    {
        return [
            'title' => 'Konsultasi saya',
            'description' => 'Deskripsi konsultasi.',
            'category' => 'perdata',
            'consent' => true,
        ];
    }

    private function clientWithMembership(string $role = 'client'): User
    {
        $user = User::factory()->create([
            'role' => $role,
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

    private function createConsultation(User $client, string $title): LegalCase
    {
        return app(ConsultationService::class)->create($client, [
            'title' => $title,
            'description' => 'Deskripsi konsultasi.',
            'category' => 'general',
        ]);
    }
}
