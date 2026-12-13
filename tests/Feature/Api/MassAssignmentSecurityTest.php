<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MassAssignmentSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_is_shadow_cannot_be_filled(): void
    {
        $user = User::factory()->create();

        $user->fill(['is_shadow' => true]);
        $user->save();

        $this->assertFalse($user->fresh()->is_shadow);
    }

    public function test_is_shadow_cannot_be_changed_through_profile_api(): void
    {
        $user = User::factory()->create(['role' => 'client']);

        $this->actingAs($user)
            ->postJson('/api/v1/profile', [
                'name' => 'Nama Baru',
                'is_shadow' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nama Baru');

        $fresh = $user->fresh();

        $this->assertSame('Nama Baru', $fresh->name);
        $this->assertFalse($fresh->is_shadow);
    }

    public function test_trusted_internal_assignment_can_set_is_shadow(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'is_shadow' => true,
            'is_verified' => true,
            'is_active' => true,
        ])->save();

        $this->assertTrue($user->fresh()->is_shadow);
    }

    public function test_is_shadow_cast_remains_boolean(): void
    {
        $user = User::factory()->create();

        $this->assertIsBool($user->fresh()->is_shadow);

        $user->forceFill(['is_shadow' => true])->save();

        $this->assertIsBool($user->fresh()->is_shadow);
    }

    public function test_existing_system_attributes_cannot_be_mass_assigned(): void
    {
        $forgedRef = (string) Str::uuid();
        $forgedAt = now()->startOfSecond()->subDay();

        $case = $this->createCase([
            'public_ref' => $forgedRef,
            'payment_mode' => 'escrow_legacy',
            'consultation_started_at' => $forgedAt,
            'consultation_consent_at' => $forgedAt,
        ]);

        $fresh = $case->fresh();

        $this->assertNull($fresh->public_ref);
        $this->assertSame('direct', $fresh->payment_mode);
        $this->assertNull($fresh->consultation_started_at);
        $this->assertNull($fresh->consultation_consent_at);
    }

    public function test_existing_system_attributes_cannot_be_filled_on_existing_case(): void
    {
        $case = $this->createCase();
        $forgedAt = now()->startOfSecond()->subDay();

        $case->fill([
            'public_ref' => (string) Str::uuid(),
            'payment_mode' => 'escrow_legacy',
            'consultation_started_at' => $forgedAt,
            'consultation_consent_at' => $forgedAt,
        ]);
        $case->save();

        $fresh = $case->fresh();

        $this->assertNull($fresh->public_ref);
        $this->assertSame('direct', $fresh->payment_mode);
        $this->assertNull($fresh->consultation_started_at);
        $this->assertNull($fresh->consultation_consent_at);
    }

    public function test_future_consultation_attributes_cannot_be_mass_assigned(): void
    {
        $case = new LegalCase([
            'consultation_status' => 'completed',
            'consultation_completed_at' => now(),
            'consultation_consent_version' => 'forged-version',
        ]);

        $this->assertArrayNotHasKey('consultation_status', $case->getAttributes());
        $this->assertArrayNotHasKey('consultation_completed_at', $case->getAttributes());
        $this->assertArrayNotHasKey('consultation_consent_version', $case->getAttributes());
    }

    public function test_system_attributes_cannot_be_forged_through_case_api(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        $forgedRef = (string) Str::uuid();
        $forgedAt = now()->startOfSecond()->subDay()->toIso8601String();

        $this->actingAs($client)
            ->postJson('/api/v1/cases', [
                'title' => 'Kasus API',
                'description' => 'Deskripsi kasus.',
                'category' => 'perdata',
                'public_ref' => $forgedRef,
                'payment_mode' => 'escrow_legacy',
                'consultation_started_at' => $forgedAt,
                'consultation_consent_at' => $forgedAt,
                'consultation_status' => 'completed',
                'consultation_completed_at' => $forgedAt,
                'consultation_consent_version' => 'forged-version',
            ])
            ->assertCreated();

        $case = LegalCase::where('client_id', $client->id)->firstOrFail();

        $this->assertNull($case->public_ref);
        $this->assertSame('direct', $case->payment_mode);
        $this->assertNull($case->consultation_started_at);
        $this->assertNull($case->consultation_consent_at);
    }

    public function test_trusted_internal_assignment_can_set_existing_system_attributes(): void
    {
        $case = $this->createCase();
        $ref = (string) Str::uuid();
        $startedAt = now()->startOfSecond()->subHour();

        $case->forceFill([
            'public_ref' => $ref,
            'payment_mode' => 'escrow_legacy',
            'consultation_started_at' => $startedAt,
            'consultation_consent_at' => $startedAt,
        ])->save();

        $fresh = $case->fresh();

        $this->assertSame($ref, $fresh->public_ref);
        $this->assertSame('escrow_legacy', $fresh->payment_mode);
        $this->assertSame(
            $startedAt->format('Y-m-d H:i:s'),
            $fresh->consultation_started_at->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            $startedAt->format('Y-m-d H:i:s'),
            $fresh->consultation_consent_at->format('Y-m-d H:i:s'),
        );
    }

    public function test_trusted_internal_force_fill_can_set_future_consultation_attributes(): void
    {
        $case = new LegalCase;
        $completedAt = now()->startOfSecond();

        $case->forceFill([
            'consultation_status' => 'completed',
            'consultation_completed_at' => $completedAt,
            'consultation_consent_version' => '2026-11-01',
        ]);

        $this->assertSame('completed', $case->consultation_status);
        $this->assertSame('2026-11-01', $case->consultation_consent_version);
        $this->assertSame(
            $completedAt->format('Y-m-d H:i:s'),
            $case->consultation_completed_at->format('Y-m-d H:i:s'),
        );
    }

    public function test_paid_workflow_attributes_remain_mass_assignable(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        $expert = User::factory()->create(['role' => 'lawyer']);
        $submittedAt = now()->startOfSecond();
        $assignedAt = now()->startOfSecond();
        $completedAt = now()->startOfSecond();

        $case = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'expert_id' => $expert->id,
            'paralegal_id' => $expert->id,
            'title' => 'Kasus paid',
            'description' => 'Deskripsi kasus paid.',
            'category' => 'general',
            'status' => 'submitted',
            'submitted_at' => $submittedAt,
            'assigned_at' => $assignedAt,
            'completed_at' => $completedAt,
            'is_marketplace' => false,
        ]);

        $fresh = $case->fresh();

        $this->assertSame($client->id, $fresh->client_id);
        $this->assertSame($expert->id, $fresh->expert_id);
        $this->assertSame($expert->id, $fresh->paralegal_id);
        $this->assertSame('submitted', $fresh->status);
        $this->assertSame(
            $submittedAt->format('Y-m-d H:i:s'),
            $fresh->submitted_at->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            $assignedAt->format('Y-m-d H:i:s'),
            $fresh->assigned_at->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            $completedAt->format('Y-m-d H:i:s'),
            $fresh->completed_at->format('Y-m-d H:i:s'),
        );
        $this->assertFalse($fresh->is_marketplace);
    }

    private function createCase(array $attributes = []): LegalCase
    {
        $client = User::factory()->create(['role' => 'client']);

        return LegalCase::create(array_merge([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => 'Kasus uji',
            'description' => 'Deskripsi kasus.',
            'category' => 'general',
        ], $attributes));
    }
}
