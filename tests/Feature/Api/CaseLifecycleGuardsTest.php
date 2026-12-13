<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ExpertProfile;
use App\Models\LegalCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\EscrowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CaseLifecycleGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    private User $otherClient;

    private User $paralegal;

    private User $otherParalegal;

    private User $lawyer;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->client = $this->createUser('client', 500000);
        $this->otherClient = $this->createUser('client', 500000);
        $this->paralegal = $this->createUser('paralegal');
        $this->otherParalegal = $this->createUser('paralegal');
        $this->lawyer = $this->createUser('lawyer');
    }

    private function createUser(string $role, int $balance = 0): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        Wallet::create(['user_id' => $user->id, 'balance' => $balance]);

        if (in_array($role, ['paralegal', 'lawyer'], true)) {
            $profile = ExpertProfile::create([
                'user_id' => $user->id,
                'license_number' => strtoupper($role).'-'.$user->id,
            ]);
            $profile->forceFill([
                'verification_status' => 'approved',
                'is_verified' => true,
            ])->save();
        }

        return $user;
    }

    private function createCase(array $attributes = [], bool $marketplace = false): LegalCase
    {
        $case = LegalCase::create(array_merge([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $this->client->id,
            'expert_id' => $this->paralegal->id,
            'title' => 'Kasus Uji',
            'description' => 'Deskripsi kasus uji.',
            'category' => 'general',
            'status' => 'in_progress',
            'submitted_at' => now(),
        ], $attributes));

        LegalCase::whereKey($case->id)->update([
            'is_marketplace' => DB::raw($marketplace ? 'true' : 'false'),
        ]);

        return $case->refresh();
    }

    public function test_expert_can_update_status_from_allowed_working_statuses(): void
    {
        foreach (['assigned', 'active', 'in_progress', 'reviewing', 'on_hold'] as $fromStatus) {
            $case = $this->createCase(['status' => $fromStatus]);

            $this->actingAs($this->paralegal)
                ->postJson("/api/v1/paralegal/cases/{$case->id}/status", ['status' => 'reviewing'])
                ->assertOk()
                ->assertJsonPath('data.status', 'reviewing');
        }
    }

    public function test_expert_cannot_update_status_from_dispute_or_terminal_statuses(): void
    {
        foreach (['dispute', 'awaiting_confirmation', 'completed', 'cancelled', 'submitted', 'escalated'] as $blockedStatus) {
            $case = $this->createCase(['status' => $blockedStatus]);

            $this->actingAs($this->paralegal)
                ->postJson("/api/v1/paralegal/cases/{$case->id}/status", ['status' => 'in_progress'])
                ->assertUnprocessable();

            $this->assertSame($blockedStatus, $case->fresh()->status);
        }
    }

    public function test_paralegal_cannot_escalate_disputed_or_awaiting_confirmation_case(): void
    {
        foreach (['dispute', 'awaiting_confirmation', 'completed', 'cancelled'] as $blockedStatus) {
            $case = $this->createCase(['status' => $blockedStatus]);

            $this->actingAs($this->paralegal)
                ->postJson("/api/v1/paralegal/cases/{$case->id}/escalate", [
                    'lawyer_id' => $this->lawyer->id,
                ])
                ->assertForbidden();

            $case->refresh();
            $this->assertSame($blockedStatus, $case->status);
            $this->assertSame($this->paralegal->id, $case->expert_id);
        }
    }

    public function test_marketplace_hides_and_blocks_cancelled_cases(): void
    {
        $openCase = $this->createCase([
            'expert_id' => null,
            'status' => 'submitted',
        ], true);

        $cancelledCase = $this->createCase([
            'expert_id' => null,
            'status' => 'submitted',
        ], true);

        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$cancelledCase->id}/cancel")
            ->assertOk();

        $this->assertFalse((bool) $cancelledCase->fresh()->is_marketplace);

        $this->actingAs($this->paralegal)
            ->getJson('/api/v1/paralegal/marketplace')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $openCase->id);

        // Even if is_marketplace stayed true on legacy rows, status != submitted must be blocked.
        LegalCase::whereKey($cancelledCase->id)->update(['is_marketplace' => DB::raw('true')]);

        $this->actingAs($this->paralegal)
            ->postJson("/api/v1/paralegal/marketplace/{$cancelledCase->id}/apply")
            ->assertStatus(409);

        $this->assertSame('cancelled', $cancelledCase->fresh()->status);
        $this->assertNull($cancelledCase->fresh()->expert_id);
    }

    public function test_marketplace_apply_cannot_be_taken_twice(): void
    {
        $case = $this->createCase([
            'expert_id' => null,
            'status' => 'submitted',
        ], true);

        $this->actingAs($this->paralegal)
            ->postJson("/api/v1/paralegal/marketplace/{$case->id}/apply")
            ->assertOk()
            ->assertJsonPath('data.status', 'assigned');

        $this->actingAs($this->otherParalegal)
            ->postJson("/api/v1/paralegal/marketplace/{$case->id}/apply")
            ->assertStatus(409);

        $this->assertSame($this->paralegal->id, $case->fresh()->expert_id);
    }

    public function test_escrow_start_locks_funds_for_assigned_case_with_expert(): void
    {
        $case = $this->createCase(['status' => 'assigned']);

        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/escrow/start', [
                'case_id' => $case->id,
                'amount' => 100000,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('active', $case->fresh()->status);
        $this->assertEquals(400000, Wallet::where('user_id', $this->client->id)->value('balance'));

        $hold = WalletTransaction::where('reference_id', $case->id)
            ->where('type', 'escrow_hold')
            ->firstOrFail();

        $this->assertSame(EscrowService::PURPOSE_PARALEGAL_SERVICE, $hold->purpose);
        $this->assertSame($this->paralegal->id, $hold->beneficiary_id);
    }

    public function test_escrow_start_validates_case_table_ownership_expert_and_status(): void
    {
        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/escrow/start', ['case_id' => 99999, 'amount' => 100000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('case_id');

        $assignedCase = $this->createCase(['status' => 'assigned']);
        $this->actingAs($this->otherClient)
            ->postJson('/api/v1/rci/escrow/start', ['case_id' => $assignedCase->id, 'amount' => 100000])
            ->assertForbidden();

        $unassignedCase = $this->createCase(['status' => 'submitted', 'expert_id' => null]);
        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/escrow/start', ['case_id' => $unassignedCase->id, 'amount' => 100000])
            ->assertUnprocessable();

        foreach (['active', 'in_progress', 'awaiting_confirmation', 'completed', 'cancelled', 'dispute'] as $status) {
            $case = $this->createCase(['status' => $status]);
            $this->actingAs($this->client)
                ->postJson('/api/v1/rci/escrow/start', ['case_id' => $case->id, 'amount' => 100000])
                ->assertUnprocessable();
        }

        $consultation = $this->createCase(['status' => 'assigned']);
        $consultation->forceFill(['consultation_status' => LegalCase::CONSULTATION_ASSIGNED])->save();
        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/escrow/start', ['case_id' => $consultation->id, 'amount' => 100000])
            ->assertUnprocessable();

        $this->assertEquals(500000, Wallet::where('user_id', $this->client->id)->value('balance'));
    }
}
