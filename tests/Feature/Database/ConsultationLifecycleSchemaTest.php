<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ConsultationLifecycleSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const LIFECYCLE_COLUMNS = [
        'consultation_status',
        'consultation_completed_at',
        'consultation_consent_version',
    ];

    public function test_lifecycle_columns_exist_and_are_nullable(): void
    {
        $columns = collect(Schema::getColumns('cases'))->keyBy('name');

        foreach (self::LIFECYCLE_COLUMNS as $column) {
            $this->assertArrayHasKey($column, $columns);
            $this->assertTrue($columns[$column]['nullable'], "cases.{$column} should be nullable.");
        }
    }

    public function test_consultation_status_has_an_index(): void
    {
        $index = collect(Schema::getIndexes('cases'))
            ->firstWhere('name', 'cases_consultation_status_index');

        $this->assertNotNull($index);
        $this->assertSame(['consultation_status'], $index['columns']);
        $this->assertFalse($index['unique']);
    }

    public function test_existing_case_columns_remain_untouched(): void
    {
        foreach ([
            'id',
            'case_number',
            'public_ref',
            'client_id',
            'expert_id',
            'paralegal_id',
            'title',
            'description',
            'category',
            'status',
            'payment_mode',
            'priority',
            'submitted_at',
            'assigned_at',
            'completed_at',
            'consultation_started_at',
            'consultation_consent_at',
        ] as $column) {
            $this->assertTrue(Schema::hasColumn('cases', $column), "cases.{$column} should still exist.");
        }

        $names = array_column(Schema::getColumns('cases'), 'name');
        $this->assertSame($names, array_values(array_unique($names)));
    }

    public function test_existing_case_data_is_not_backfilled(): void
    {
        $case = $this->createCase();
        $fresh = $case->fresh();

        $this->assertNull($fresh->consultation_status);
        $this->assertNull($fresh->consultation_completed_at);
        $this->assertNull($fresh->consultation_consent_version);
    }

    public function test_r1_consultation_tables_and_columns_remain(): void
    {
        foreach ([
            'consultation_assignments',
            'consultation_honoraria',
            'honorarium_invoices',
            'audit_events',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should still exist.");
        }

        $this->assertTrue(Schema::hasColumn('consultation_honoraria', 'funding_source'));
    }

    public function test_membership_wallet_and_escrow_tables_remain(): void
    {
        foreach ([
            'subscriptions',
            'wallets',
            'wallet_transactions',
            'service_payments',
            'commission_items',
            'escrow_reconciliation_items',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should still exist.");
        }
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
