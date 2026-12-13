<?php

namespace Tests\Feature\Database;

use App\Models\LegalCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DirectPaymentMigrationTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * The R1 migrations, in the order they are applied.
     */
    private const TABLES = [
        'consultation_assignments',
        'consultation_honoraria',
        'honorarium_invoices',
        'service_engagements',
        'service_payments',
        'payment_proofs',
        'payment_refunds',
        'commission_items',
        'commission_invoices',
        'escrow_reconciliation_items',
        'audit_events',
    ];

    private const CASES_COLUMNS = [
        'payment_mode',
        'public_ref',
        'consultation_started_at',
        'consultation_consent_at',
    ];

    private const EXPERT_PROFILE_COLUMNS = [
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
    ];

    /**
     * The five R1 migrations plus the R2.1 lifecycle migration on top of them.
     */
    private const ROLLBACK_STEPS = 6;

    public function test_r1_migrations_roll_back_and_reapply_cleanly(): void
    {
        $this->assertR1SchemaExists();

        Artisan::call('migrate:rollback', ['--step' => self::ROLLBACK_STEPS]);

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped.");
        }

        foreach (self::CASES_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('cases', $column), "cases.{$column} should be dropped.");
        }

        foreach (self::EXPERT_PROFILE_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('expert_profiles', $column), "expert_profiles.{$column} should be dropped.");
        }

        $this->assertFalse(Schema::hasColumn('users', 'is_shadow'));

        Artisan::call('migrate');

        $this->assertR1SchemaExists();
    }

    public function test_payment_mode_backfill_follows_escrow_transactions_only(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        $wallet = Wallet::create(['user_id' => $client->id, 'balance' => '0.00']);

        $legacy = $this->caseFor($client, 'Kasus dengan escrow');
        $depositOnly = $this->caseFor($client, 'Kasus tanpa escrow');
        $untouched = $this->caseFor($client, 'Kasus tanpa transaksi');

        $this->transaction($wallet, $legacy, 'escrow_hold');
        $this->transaction($wallet, $depositOnly, 'deposit');

        Artisan::call('migrate:rollback', ['--step' => self::ROLLBACK_STEPS]);
        Artisan::call('migrate');

        $this->assertSame('escrow_legacy', $legacy->fresh()->payment_mode);
        $this->assertSame('direct', $depositOnly->fresh()->payment_mode);
        $this->assertSame('direct', $untouched->fresh()->payment_mode);
    }

    private function assertR1SchemaExists(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should exist.");
        }

        foreach (self::CASES_COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('cases', $column), "cases.{$column} should exist.");
        }

        foreach (self::EXPERT_PROFILE_COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('expert_profiles', $column), "expert_profiles.{$column} should exist.");
        }

        $this->assertTrue(Schema::hasColumn('users', 'is_shadow'));
    }

    private function caseFor(User $client, string $title): LegalCase
    {
        return LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => $title,
            'description' => 'Deskripsi kasus.',
            'category' => 'general',
        ]);
    }

    private function transaction(Wallet $wallet, LegalCase $case, string $type): void
    {
        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'amount' => '100000.00',
            'type' => $type,
            'reference_id' => $case->id,
            'reference_type' => LegalCase::class,
            'status' => $type === 'escrow_hold' ? 'pending' : 'success',
        ]);
    }
}
