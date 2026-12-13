<?php

declare(strict_types=1);

namespace Tests\Concurrency\Support;

use App\Models\LegalCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes only the IDs recorded in the run manifest, in foreign-key order.
 * Never truncates and never deletes by date, pattern, or creator.
 *
 * Success is decided by what is left behind, not by how many rows a single
 * DELETE reported, so running cleanup twice on a clean manifest still passes.
 */
final class Cleanup
{
    /**
     * Child rows written by the application during the race (audit, chat)
     * are captured by the fixture case IDs, then deleted by their own IDs.
     */
    private const TABLES = [
        'compliance_flags' => 'id',
        'audit_events' => 'id',
        'chat_messages' => 'id',
        'consultation_honoraria' => 'id',
        'consultation_assignments' => 'id',
        'cases' => 'id',
        'subscriptions' => 'id',
        'expert_profiles' => 'id',
        'personal_access_tokens' => 'id',
        'users' => 'id',
    ];

    public function __construct(private readonly Manifest $manifest) {}

    /**
     * @return array{ok: bool, tables: array<string, array<string, mixed>>, remaining: array<string, int>, delete_failures: array<string, string>}
     */
    public function run(): array
    {
        $this->captureDerivedRows();

        $report = [];
        $deleteFailures = [];

        foreach (self::TABLES as $table => $column) {
            $ids = $this->manifest->ids($table);

            $report[$table] = [
                'expected' => count($ids),
                'deleted' => 0,
                'remaining' => 0,
            ];

            if ($ids === []) {
                continue;
            }

            if (! Schema::hasTable($table)) {
                $report[$table]['error'] = 'table tidak ada';
                $deleteFailures[$table] = 'table tidak ada';

                continue;
            }

            try {
                $deleted = DB::table($table)->whereIn($column, $ids)->delete();
                $report[$table]['deleted'] = (int) $deleted;
            } catch (\Throwable $e) {
                $report[$table]['error'] = $e->getMessage();
                $deleteFailures[$table] = $e->getMessage();
            }
        }

        $remaining = [];

        foreach (self::TABLES as $table => $column) {
            $ids = $this->manifest->ids($table);

            if ($ids === []) {
                continue;
            }

            if (! Schema::hasTable($table)) {
                $deleteFailures[$table] ??= 'table tidak ada';

                continue;
            }

            try {
                $count = (int) DB::table($table)->whereIn($column, $ids)->count();
            } catch (\Throwable $e) {
                $deleteFailures[$table] ??= $e->getMessage();

                continue;
            }

            $report[$table]['remaining'] = $count;

            if ($count > 0) {
                $remaining[$table] = $count;
            }
        }

        return [
            'ok' => $deleteFailures === [] && $remaining === [],
            'tables' => $report,
            'remaining' => $remaining,
            'delete_failures' => $deleteFailures,
        ];
    }

    private function captureDerivedRows(): void
    {
        $caseIds = $this->manifest->ids('cases');

        if ($caseIds === []) {
            return;
        }

        $this->manifest->addMany(
            'audit_events',
            DB::table('audit_events')
                ->where('subject_type', LegalCase::class)
                ->whereIn('subject_id', $caseIds)
                ->pluck('id')
                ->all(),
        );

        $this->manifest->addMany(
            'chat_messages',
            DB::table('chat_messages')
                ->whereIn('case_id', $caseIds)
                ->pluck('id')
                ->all(),
        );

        if (Schema::hasTable('compliance_flags')) {
            $this->manifest->addMany(
                'compliance_flags',
                DB::table('compliance_flags')
                    ->whereIn('case_id', $caseIds)
                    ->pluck('id')
                    ->all(),
            );
        }

        $this->manifest->addMany(
            'personal_access_tokens',
            Schema::hasTable('personal_access_tokens')
                ? DB::table('personal_access_tokens')
                    ->where('tokenable_type', \App\Models\User::class)
                    ->whereIn('tokenable_id', $this->manifest->ids('users'))
                    ->pluck('id')
                    ->all()
                : [],
        );

        $this->manifest->save();
    }
}
