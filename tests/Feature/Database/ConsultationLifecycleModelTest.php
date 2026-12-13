<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConsultationLifecycleModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_constants_have_expected_values(): void
    {
        $this->assertSame('queued', LegalCase::CONSULTATION_QUEUED);
        $this->assertSame('assigned', LegalCase::CONSULTATION_ASSIGNED);
        $this->assertSame('in_progress', LegalCase::CONSULTATION_IN_PROGRESS);
        $this->assertSame('completed', LegalCase::CONSULTATION_COMPLETED);
        $this->assertSame('cancelled', LegalCase::CONSULTATION_CANCELLED);
    }

    public function test_completed_at_is_cast_to_datetime(): void
    {
        $case = $this->createCase();

        $case->forceFill(['consultation_completed_at' => '2026-11-05 10:00:00'])->save();

        $this->assertInstanceOf(Carbon::class, $case->fresh()->consultation_completed_at);
    }

    public function test_lifecycle_attributes_are_not_fillable(): void
    {
        $case = $this->createCase();

        $case->fill([
            'consultation_status' => LegalCase::CONSULTATION_COMPLETED,
            'consultation_completed_at' => now(),
            'consultation_consent_version' => 'forged-version',
        ]);
        $case->save();

        $fresh = $case->fresh();

        $this->assertNull($fresh->consultation_status);
        $this->assertNull($fresh->consultation_completed_at);
        $this->assertNull($fresh->consultation_consent_version);
    }

    public function test_force_fill_can_set_lifecycle_attributes(): void
    {
        $case = $this->createCase();
        $completedAt = now()->startOfSecond();

        $case->forceFill([
            'consultation_status' => LegalCase::CONSULTATION_COMPLETED,
            'consultation_completed_at' => $completedAt,
            'consultation_consent_version' => '2026-11-01',
        ])->save();

        $fresh = $case->fresh();

        $this->assertSame(LegalCase::CONSULTATION_COMPLETED, $fresh->consultation_status);
        $this->assertSame('2026-11-01', $fresh->consultation_consent_version);
        $this->assertSame(
            $completedAt->format('Y-m-d H:i:s'),
            $fresh->consultation_completed_at->format('Y-m-d H:i:s'),
        );
    }

    public function test_r2_0_system_attributes_remain_not_fillable(): void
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

    public function test_paid_workflow_attributes_remain_fillable(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        $expert = User::factory()->create(['role' => 'lawyer']);

        $case = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'expert_id' => $expert->id,
            'paralegal_id' => $expert->id,
            'title' => 'Kasus paid',
            'description' => 'Deskripsi kasus.',
            'category' => 'general',
            'status' => 'submitted',
            'submitted_at' => now(),
            'assigned_at' => now(),
            'completed_at' => now(),
            'is_marketplace' => false,
        ]);

        $fresh = $case->fresh();

        $this->assertSame($expert->id, $fresh->expert_id);
        $this->assertSame($expert->id, $fresh->paralegal_id);
        $this->assertSame('submitted', $fresh->status);
        $this->assertFalse($fresh->is_marketplace);
    }

    public function test_r1_relations_remain_available(): void
    {
        $case = new LegalCase;

        $this->assertInstanceOf(HasMany::class, $case->consultationAssignments());
        $this->assertInstanceOf(HasOne::class, $case->activeConsultationAssignment());
        $this->assertInstanceOf(HasMany::class, $case->serviceEngagements());
        $this->assertInstanceOf(HasMany::class, $case->servicePayments());
        $this->assertInstanceOf(HasMany::class, $case->commissionItems());
        $this->assertInstanceOf(HasMany::class, $case->escrowReconciliationItems());
        $this->assertInstanceOf(MorphMany::class, $case->auditEvents());
    }

    private function createCase(): LegalCase
    {
        $client = User::factory()->create(['role' => 'client']);

        return LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => 'Kasus lifecycle',
            'description' => 'Deskripsi kasus.',
            'category' => 'general',
        ]);
    }
}
