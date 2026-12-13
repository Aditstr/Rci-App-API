<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ConsultationLifecycleMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const LIFECYCLE_COLUMNS = [
        'consultation_status',
        'consultation_completed_at',
        'consultation_consent_version',
    ];

    private const INDEX_NAME = 'cases_consultation_status_index';

    public function test_r2_1_migration_rolls_back_and_reapplies_cleanly(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        $case = $this->createCase($client);

        $this->assertLifecycleSchemaExists();

        Artisan::call('migrate:rollback', ['--step' => 2]);

        foreach (self::LIFECYCLE_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('cases', $column), "cases.{$column} should be dropped.");
        }

        $this->assertFalse($this->hasLifecycleIndex(), 'The lifecycle index should be dropped.');

        Artisan::call('migrate');

        $this->assertLifecycleSchemaExists();

        $fresh = $case->fresh();

        $this->assertSame($case->case_number, $fresh->case_number);
        $this->assertSame($client->id, $fresh->client_id);
        $this->assertNull($fresh->consultation_status);
        $this->assertNull($fresh->consultation_completed_at);
        $this->assertNull($fresh->consultation_consent_version);
    }

    private function assertLifecycleSchemaExists(): void
    {
        foreach (self::LIFECYCLE_COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('cases', $column), "cases.{$column} should exist.");
        }

        $this->assertTrue($this->hasLifecycleIndex(), 'The lifecycle index should exist.');
    }

    private function hasLifecycleIndex(): bool
    {
        return collect(Schema::getIndexes('cases'))
            ->contains('name', self::INDEX_NAME);
    }

    private function createCase(User $client): LegalCase
    {
        return LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => 'Kasus lifecycle migration',
            'description' => 'Deskripsi kasus.',
            'category' => 'general',
        ]);
    }
}
