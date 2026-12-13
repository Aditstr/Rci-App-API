<?php

namespace Tests\Feature\Api;

use App\Models\ExpertProfile;
use App\Models\LegalCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\EscrowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EscrowIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $paralegal;
    private User $lawyer;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->client = User::factory()->create([
            'role'              => 'client',
            'email_verified_at' => now(),
        ]);
        Wallet::create(['user_id' => $this->client->id, 'balance' => '1000000.00']);

        $this->paralegal = $this->expert('paralegal', 'PARA-ESC-001');
        $this->lawyer = $this->expert('lawyer', 'LAW-ESC-001');
    }

    private function expert(string $role, string $license): User
    {
        $user = User::factory()->create([
            'role'              => $role,
            'email_verified_at' => now(),
        ]);

        Wallet::create(['user_id' => $user->id, 'balance' => '0.00']);
        ExpertProfile::create([
            'user_id'             => $user->id,
            'license_number'      => $license,
            'verification_status' => 'approved',
            'is_verified'         => true,
        ]);

        return $user;
    }

    private function caseFor(User $expert, string $status = 'awaiting_confirmation'): LegalCase
    {
        return LegalCase::create([
            'case_number'  => LegalCase::generateCaseNumber(),
            'client_id'    => $this->client->id,
            'expert_id'    => $expert->id,
            'title'        => 'Kasus integritas escrow',
            'description'  => 'Deskripsi kasus.',
            'category'     => 'general',
            'status'       => $status,
            'submitted_at' => now(),
            'assigned_at'  => now(),
            'expert_completed_at' => $status === 'awaiting_confirmation' ? now() : null,
        ]);
    }

    private function hold(LegalCase $case, string $purpose, User $beneficiary, string $amount): void
    {
        $wallet = Wallet::where('user_id', $this->client->id)->first();
        $wallet->debit($amount);

        WalletTransaction::create([
            'wallet_id'      => $wallet->id,
            'amount'         => $amount,
            'type'           => 'escrow_hold',
            'purpose'        => $purpose,
            'beneficiary_id' => $beneficiary->id,
            'reference_id'   => $case->id,
            'reference_type' => LegalCase::class,
            'status'         => 'pending',
        ]);
    }

    public function test_release_failure_keeps_the_case_awaiting_confirmation(): void
    {
        $case = $this->caseFor($this->paralegal);
        $this->hold($case, EscrowService::PURPOSE_PARALEGAL_SERVICE, $this->paralegal, '100000.00');

        // No admin account exists yet, so the 20% commission cannot be paid.
        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/confirm-completion")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame('awaiting_confirmation', $case->fresh()->status);
        $this->assertEquals('0.00', Wallet::where('user_id', $this->paralegal->id)->first()->balance);
        $this->assertSame(0, WalletTransaction::where('type', 'payment_release')->count());

        // Retry succeeds once the platform wallet exists.
        $admin = User::factory()->create(['role' => 'admin']);
        Wallet::create(['user_id' => $admin->id, 'balance' => '0.00']);

        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/confirm-completion")
            ->assertOk();

        $this->assertSame('completed', $case->fresh()->status);
        $this->assertEquals('80000.00', Wallet::where('user_id', $this->paralegal->id)->first()->balance);
    }

    public function test_a_case_without_escrow_can_still_be_completed(): void
    {
        $case = $this->caseFor($this->paralegal);

        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/confirm-completion")
            ->assertOk();

        $this->assertSame('completed', $case->fresh()->status);
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_confirming_twice_does_not_pay_twice(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Wallet::create(['user_id' => $admin->id, 'balance' => '0.00']);

        $case = $this->caseFor($this->paralegal);
        $this->hold($case, EscrowService::PURPOSE_PARALEGAL_SERVICE, $this->paralegal, '100000.00');

        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/confirm-completion")
            ->assertOk();

        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/confirm-completion")
            ->assertForbidden();

        $this->assertEquals('80000.00', Wallet::where('user_id', $this->paralegal->id)->first()->balance);
        $this->assertEquals('20000.00', Wallet::where('user_id', $admin->id)->first()->balance);
        $this->assertSame(1, WalletTransaction::where('type', 'payment_release')->count());
    }

    public function test_cancel_refunds_every_pending_hold(): void
    {
        $case = $this->caseFor($this->paralegal, 'active');
        $this->hold($case, EscrowService::PURPOSE_PARALEGAL_SERVICE, $this->paralegal, '100000.00');
        $this->hold($case, EscrowService::PURPOSE_LAWYER_FEE, $this->lawyer, '200000.00');

        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/cancel", [
                'cancellation_reason' => 'Tidak jadi.',
            ])
            ->assertOk();

        $this->assertEquals('1000000.00', Wallet::where('user_id', $this->client->id)->first()->balance);
        $this->assertSame(0, WalletTransaction::where('type', 'escrow_hold')
            ->where('reference_id', $case->id)
            ->where('status', 'pending')
            ->count());
        $this->assertSame(2, WalletTransaction::where('type', 'refund')
            ->where('reference_id', $case->id)
            ->count());
    }

    public function test_lawyer_honorarium_is_paid_in_full_without_commission(): void
    {
        $case = $this->caseFor($this->lawyer);
        $this->hold($case, EscrowService::PURPOSE_LAWYER_FEE, $this->lawyer, '200000.00');

        // No admin account: a lawyer-only release must not need one.
        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/confirm-completion")
            ->assertOk();

        $this->assertEquals('200000.00', Wallet::where('user_id', $this->lawyer->id)->first()->balance);
        $this->assertSame(0, WalletTransaction::where('type', 'admin_fee')->count());
    }

    public function test_approving_the_same_quotation_locks_funds_once(): void
    {
        $case = $this->caseFor($this->lawyer, 'assigned');
        $case->update([
            'proposed_fee'     => '150000.00',
            'quotation_status' => 'pending_client_approval',
        ]);

        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/quotation/approve")
            ->assertOk();

        $this->actingAs($this->client)
            ->postJson("/api/v1/cases/{$case->id}/quotation/approve")
            ->assertForbidden();

        $this->assertEquals('850000.00', Wallet::where('user_id', $this->client->id)->first()->balance);
        $this->assertSame(1, WalletTransaction::where('type', 'escrow_hold')
            ->where('reference_id', $case->id)
            ->count());
        $this->assertDatabaseHas('wallet_transactions', [
            'reference_id'   => $case->id,
            'type'           => 'escrow_hold',
            'purpose'        => EscrowService::PURPOSE_LAWYER_FEE,
            'beneficiary_id' => $this->lawyer->id,
        ]);
    }
}
