<?php

namespace Tests\Feature\Api;

use App\Models\LegalCase;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\AiService;
use App\Services\MembershipConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MembershipCaseSeparationTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        MembershipConfig::update([
            'price' => 20000,
            'duration_days' => 30,
            'ai_daily_limit' => 3,
            'enabled' => true,
        ]);

        $this->client = User::factory()->create([
            'role'              => 'client',
            'email_verified_at' => now(),
        ]);
    }

    public function test_membership_purchase_records_only_a_subscription_payment(): void
    {
        Wallet::create(['user_id' => $this->client->id, 'balance' => '50000.00']);

        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/upgrade', [], ['Idempotency-Key' => 'membership-1'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $wallet = Wallet::where('user_id', $this->client->id)->first();

        $this->assertSame('30000.00', $wallet->balance);
        $this->assertSame(1, WalletTransaction::where('wallet_id', $wallet->id)->count());
        $this->assertSame(1, WalletTransaction::where('wallet_id', $wallet->id)
            ->where('type', 'subscription_payment')
            ->count());
        $this->assertSame(0, WalletTransaction::where('wallet_id', $wallet->id)
            ->where('type', 'escrow_hold')
            ->count());
        $this->assertSame(0, LegalCase::where('client_id', $this->client->id)->count());
        $this->assertSame(1, Subscription::where('user_id', $this->client->id)->count());
    }

    public function test_creating_a_case_does_not_charge_the_membership_price(): void
    {
        Wallet::create(['user_id' => $this->client->id, 'balance' => '0.00']);

        $this->actingAs($this->client)
            ->postJson('/api/v1/cases', [
                'title'       => 'Sengketa kontrak',
                'category'    => 'perdata',
                'description' => 'Deskripsi kasus tanpa saldo.',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $wallet = Wallet::where('user_id', $this->client->id)->first();

        $this->assertSame('0.00', $wallet->balance);
        $this->assertSame(0, WalletTransaction::where('wallet_id', $wallet->id)->count());
        $this->assertSame(0, WalletTransaction::where('type', 'escrow_hold')->count());
    }

    public function test_membership_and_case_creation_are_separate_transactions(): void
    {
        Wallet::create(['user_id' => $this->client->id, 'balance' => '50000.00']);

        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/upgrade', [], ['Idempotency-Key' => 'membership-2'])
            ->assertOk();

        $this->actingAs($this->client)
            ->postJson('/api/v1/cases', [
                'title'       => 'Kasus setelah membership',
                'category'    => 'perdata',
                'description' => 'Kasus dibuat setelah membeli membership.',
            ])
            ->assertCreated();

        $wallet = Wallet::where('user_id', $this->client->id)->first();

        // Only the membership price leaves the wallet, exactly once.
        $this->assertSame('30000.00', $wallet->balance);
        $this->assertSame(1, WalletTransaction::where('wallet_id', $wallet->id)->count());
        $this->assertSame(0, WalletTransaction::where('type', 'escrow_hold')->count());
    }

    public function test_ai_consultation_follows_subscription_entitlement_not_role(): void
    {
        $this->mock(AiService::class, function ($mock): void {
            $mock->shouldReceive('chat')->andReturn(['answer' => 'jawaban']);
        });

        Wallet::create(['user_id' => $this->client->id, 'balance' => '50000.00']);

        // No subscription: consultation is denied even though the role is client.
        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/chat', ['message' => 'Apa itu wanprestasi?'])
            ->assertForbidden()
            ->assertJsonPath('tier', 'free');

        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/upgrade', [], ['Idempotency-Key' => 'membership-3'])
            ->assertOk();

        // Active subscription: consultation is allowed, without a role change.
        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/chat', ['message' => 'Apa itu wanprestasi?'])
            ->assertOk()
            ->assertJsonPath('tier', 'pro');

        $this->assertSame('client', $this->client->fresh()->role);
    }
}
