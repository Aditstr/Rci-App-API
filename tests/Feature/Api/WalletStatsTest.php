<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletStatsTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallet_stats_exclude_refund_from_income_and_include_subscription_in_spent(): void
    {
        $user = User::factory()->create([
            'role' => 'client',
            'email_verified_at' => now(),
        ]);

        $wallet = Wallet::create([
            'user_id' => $user->id,
            'balance' => '230000.00',
        ]);

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'amount' => '300000.00',
            'type' => 'deposit',
            'status' => 'success',
            'description' => 'Top-up',
        ]);

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'amount' => '50000.00',
            'type' => 'refund',
            'status' => 'success',
            'description' => 'Refund kasus batal',
        ]);

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'amount' => '20000.00',
            'type' => 'subscription_payment',
            'status' => 'success',
            'description' => 'Membership',
        ]);

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'amount' => '50000.00',
            'type' => 'escrow_hold',
            'status' => 'success',
            'description' => 'Escrow selesai',
        ]);

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'amount' => '40000.00',
            'type' => 'escrow_hold',
            'status' => 'pending',
            'description' => 'Escrow tertahan',
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/v1/rci/wallet')
            ->assertOk();

        $this->assertEquals(300000, (float) $response->json('data.total_income'));
        $this->assertEquals(70000, (float) $response->json('data.total_spent'));
        $this->assertEquals(40000, (float) $response->json('data.pending_escrow'));
    }
}
