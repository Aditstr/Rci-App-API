<?php

declare(strict_types=1);

namespace Tests\Concurrency\Support;

use App\Models\LegalCase;
use Illuminate\Support\Facades\DB;

/**
 * Reads the final database state and compares it with the lifecycle rules
 * implemented by ConsultationService and ChatController.
 */
final class Assertions
{
    /**
     * @return array<string, mixed>
     */
    public static function snapshot(int $caseId): array
    {
        $case = DB::table('cases')->where('id', $caseId)->first();

        $assignments = DB::table('consultation_assignments')
            ->where('case_id', $caseId)
            ->orderBy('id')
            ->get();

        $assignmentIds = $assignments->pluck('id')->all();

        $honoraria = $assignmentIds === []
            ? collect()
            : DB::table('consultation_honoraria')
                ->whereIn('consultation_assignment_id', $assignmentIds)
                ->orderBy('id')
                ->get();

        $audit = DB::table('audit_events')
            ->where('subject_type', LegalCase::class)
            ->where('subject_id', $caseId)
            ->selectRaw('action, count(*) as total')
            ->groupBy('action')
            ->pluck('total', 'action')
            ->map(fn ($total): int => (int) $total)
            ->all();

        return [
            'case' => $case === null ? null : [
                'id' => (int) $case->id,
                'consultation_status' => $case->consultation_status,
                'consultation_started_at' => $case->consultation_started_at,
                'consultation_completed_at' => $case->consultation_completed_at,
            ],
            'assignments' => $assignments->map(fn ($row): array => [
                'id' => (int) $row->id,
                'paralegal_id' => $row->paralegal_id === null ? null : (int) $row->paralegal_id,
                'status' => $row->status,
                'active_case_id' => $row->active_case_id === null ? null : (int) $row->active_case_id,
                'release_reason' => $row->release_reason,
            ])->all(),
            'honoraria' => $honoraria->map(fn ($row): array => [
                'id' => (int) $row->id,
                'consultation_assignment_id' => (int) $row->consultation_assignment_id,
                'status' => $row->status,
            ])->all(),
            'chat_count' => (int) DB::table('chat_messages')->where('case_id', $caseId)->count(),
            'audit' => $audit,
        ];
    }

    /**
     * @param  array<string, array{action: string, result: array<string, mixed>}>  $workers
     * @param  array<string, mixed>  $snapshot
     * @return array{status: string, checks: array<int, array<string, mixed>>}
     */
    public static function evaluate(string $scenario, array $workers, array $snapshot): array
    {
        return match ($scenario) {
            'accept_race' => self::acceptRace($workers, $snapshot),
            'release_vs_message' => self::releaseVsMessage($workers, $snapshot),
            'cancel_vs_message' => self::cancelVsMessage($workers, $snapshot),
            'message_vs_complete' => self::messageVsComplete($workers, $snapshot),
            default => [
                'status' => 'FAIL',
                'checks' => [self::check('skenario dikenal', false, $scenario)],
            ],
        };
    }

    /**
     * @param  array<string, array{action: string, result: array<string, mixed>}>  $workers
     * @param  array<string, mixed>  $snapshot
     * @return array{status: string, checks: array<int, array<string, mixed>>}
     */
    private static function acceptRace(array $workers, array $snapshot): array
    {
        $checks = [];

        $httpA = self::http($workers['a'] ?? null);
        $httpB = self::http($workers['b'] ?? null);

        $statusA = self::status($httpA);
        $statusB = self::status($httpB);

        $checks[] = self::check('dua respons HTTP diterima', $statusA !== null && $statusB !== null, [
            'a' => $statusA,
            'b' => $statusB,
        ]);

        $sorted = [$statusA, $statusB];
        sort($sorted);

        $checks[] = self::check('tepat satu 200 dan satu 409', $sorted === [200, 409], [
            'a' => $statusA,
            'b' => $statusB,
        ]);

        $conflictHttp = $statusA === 409 ? $httpA : ($statusB === 409 ? $httpB : null);
        $checks[] = self::check(
            'kode konflik ASSIGNMENT_CONFLICT',
            self::bodyCode($conflictHttp) === 'ASSIGNMENT_CONFLICT',
            self::bodyCode($conflictHttp),
        );

        $case = $snapshot['case'] ?? null;
        $checks[] = self::check(
            'case berstatus assigned',
            ($case['consultation_status'] ?? null) === LegalCase::CONSULTATION_ASSIGNED,
            $case['consultation_status'] ?? null,
        );

        $active = array_values(array_filter(
            $snapshot['assignments'],
            fn (array $row): bool => $row['status'] === 'active',
        ));

        $checks[] = self::check('tepat satu assignment active', count($active) === 1, count($active));
        $checks[] = self::check(
            'active_case_id menunjuk case fixture',
            count($active) === 1
                && $active[0]['active_case_id'] !== null
                && $active[0]['active_case_id'] === ($case['id'] ?? -1),
            $active[0]['active_case_id'] ?? null,
        );

        $checks[] = self::check(
            'tepat satu honorarium pending_amount',
            count($snapshot['honoraria']) === 1 && $snapshot['honoraria'][0]['status'] === 'pending_amount',
            $snapshot['honoraria'],
        );

        $checks[] = self::check('tidak ada pesan chat', $snapshot['chat_count'] === 0, $snapshot['chat_count']);
        $checks[] = self::check(
            'audit consultation.assigned tepat sekali',
            ($snapshot['audit']['consultation.assigned'] ?? 0) === 1,
            $snapshot['audit']['consultation.assigned'] ?? 0,
        );
        $checks[] = self::check(
            'audit consultation.started tidak ada',
            ($snapshot['audit']['consultation.started'] ?? 0) === 0,
            $snapshot['audit']['consultation.started'] ?? 0,
        );

        return self::verdict($checks);
    }

    /**
     * @param  array<string, array{action: string, result: array<string, mixed>}>  $workers
     * @param  array<string, mixed>  $snapshot
     * @return array{status: string, checks: array<int, array<string, mixed>>}
     */
    private static function releaseVsMessage(array $workers, array $snapshot): array
    {
        $checks = [];

        $release = self::httpForAction($workers, 'release');
        $chat = self::httpForAction($workers, 'chat');

        $releaseStatus = self::status($release);
        $chatStatus = self::status($chat);

        $case = $snapshot['case'] ?? null;
        $assignment = $snapshot['assignments'][0] ?? null;
        $honorarium = $snapshot['honoraria'][0] ?? null;

        $branch = match (true) {
            $releaseStatus === 200 && $chatStatus === 403 => 'release_wins',
            $releaseStatus === 409 && $chatStatus === 201 => 'chat_wins',
            default => null,
        };

        $checks[] = self::check('kombinasi respons sah', $branch !== null, [
            'release' => $releaseStatus,
            'chat' => $chatStatus,
        ]);

        if ($branch === 'release_wins') {
            $checks[] = self::check(
                'case kembali queued',
                ($case['consultation_status'] ?? null) === LegalCase::CONSULTATION_QUEUED,
                $case['consultation_status'] ?? null,
            );
            $checks[] = self::check(
                'assignment released dengan alasan unavailable',
                ($assignment['status'] ?? null) === 'released'
                    && ($assignment['release_reason'] ?? null) === 'unavailable'
                    && ($assignment['active_case_id'] ?? 'missing') === null,
                $assignment,
            );
            $checks[] = self::check(
                'honorarium void',
                ($honorarium['status'] ?? null) === 'void',
                $honorarium,
            );
            $checks[] = self::check('tidak ada pesan chat', $snapshot['chat_count'] === 0, $snapshot['chat_count']);
            $checks[] = self::check(
                'audit consultation.started tidak ada',
                ($snapshot['audit']['consultation.started'] ?? 0) === 0,
                $snapshot['audit']['consultation.started'] ?? 0,
            );
            $checks[] = self::check(
                'audit consultation.released tepat sekali',
                ($snapshot['audit']['consultation.released'] ?? 0) === 1,
                $snapshot['audit']['consultation.released'] ?? 0,
            );
        }

        if ($branch === 'chat_wins') {
            $checks[] = self::check(
                'kode release RELEASE_NOT_ALLOWED',
                self::bodyCode($release) === 'RELEASE_NOT_ALLOWED',
                self::bodyCode($release),
            );
            $checks[] = self::check(
                'case in_progress dan started_at terisi',
                ($case['consultation_status'] ?? null) === LegalCase::CONSULTATION_IN_PROGRESS
                    && ($case['consultation_started_at'] ?? null) !== null,
                $case,
            );
            $checks[] = self::check(
                'assignment tetap active dan memegang case',
                ($assignment['status'] ?? null) === 'active'
                    && ($assignment['active_case_id'] ?? null) === ($case['id'] ?? -1),
                $assignment,
            );
            $checks[] = self::check(
                'honorarium tetap pending_amount',
                ($honorarium['status'] ?? null) === 'pending_amount',
                $honorarium,
            );
            $checks[] = self::check('tepat satu pesan chat', $snapshot['chat_count'] === 1, $snapshot['chat_count']);
            $checks[] = self::check(
                'audit consultation.started tepat sekali',
                ($snapshot['audit']['consultation.started'] ?? 0) === 1,
                $snapshot['audit']['consultation.started'] ?? 0,
            );
        }

        return self::verdict($checks);
    }

    /**
     * @param  array<string, array{action: string, result: array<string, mixed>}>  $workers
     * @param  array<string, mixed>  $snapshot
     * @return array{status: string, checks: array<int, array<string, mixed>>}
     */
    private static function cancelVsMessage(array $workers, array $snapshot): array
    {
        $checks = [];

        $cancel = self::httpForAction($workers, 'cancel');
        $chat = self::httpForAction($workers, 'chat');

        $cancelStatus = self::status($cancel);
        $chatStatus = self::status($chat);

        $case = $snapshot['case'] ?? null;
        $assignment = $snapshot['assignments'][0] ?? null;
        $honorarium = $snapshot['honoraria'][0] ?? null;

        $branch = match (true) {
            $cancelStatus === 200 && $chatStatus === 403 => 'cancel_wins',
            $cancelStatus === 409 && $chatStatus === 201 => 'chat_wins',
            default => null,
        };

        $checks[] = self::check('kombinasi respons sah', $branch !== null, [
            'cancel' => $cancelStatus,
            'chat' => $chatStatus,
        ]);

        if ($branch === 'cancel_wins') {
            $checks[] = self::check(
                'case cancelled',
                ($case['consultation_status'] ?? null) === LegalCase::CONSULTATION_CANCELLED,
                $case['consultation_status'] ?? null,
            );
            $checks[] = self::check(
                'assignment released karena client_cancelled',
                ($assignment['status'] ?? null) === 'released'
                    && ($assignment['release_reason'] ?? null) === 'client_cancelled'
                    && ($assignment['active_case_id'] ?? 'missing') === null,
                $assignment,
            );
            $checks[] = self::check(
                'honorarium void',
                ($honorarium['status'] ?? null) === 'void',
                $honorarium,
            );
            $checks[] = self::check('tidak ada pesan chat', $snapshot['chat_count'] === 0, $snapshot['chat_count']);
            $checks[] = self::check(
                'audit consultation.cancelled tepat sekali',
                ($snapshot['audit']['consultation.cancelled'] ?? 0) === 1,
                $snapshot['audit']['consultation.cancelled'] ?? 0,
            );
        }

        if ($branch === 'chat_wins') {
            $checks[] = self::check(
                'kode cancel CANCELLATION_NOT_ALLOWED',
                self::bodyCode($cancel) === 'CANCELLATION_NOT_ALLOWED',
                self::bodyCode($cancel),
            );
            $checks[] = self::check(
                'case in_progress dan started_at terisi',
                ($case['consultation_status'] ?? null) === LegalCase::CONSULTATION_IN_PROGRESS
                    && ($case['consultation_started_at'] ?? null) !== null,
                $case,
            );
            $checks[] = self::check(
                'assignment tetap active dan memegang case',
                ($assignment['status'] ?? null) === 'active'
                    && ($assignment['active_case_id'] ?? null) === ($case['id'] ?? -1),
                $assignment,
            );
            $checks[] = self::check('tepat satu pesan chat', $snapshot['chat_count'] === 1, $snapshot['chat_count']);
            $checks[] = self::check(
                'audit consultation.started tepat sekali',
                ($snapshot['audit']['consultation.started'] ?? 0) === 1,
                $snapshot['audit']['consultation.started'] ?? 0,
            );
        }

        return self::verdict($checks);
    }

    /**
     * @param  array<string, array{action: string, result: array<string, mixed>}>  $workers
     * @param  array<string, mixed>  $snapshot
     * @return array{status: string, checks: array<int, array<string, mixed>>}
     */
    private static function messageVsComplete(array $workers, array $snapshot): array
    {
        $checks = [];

        $chat = self::httpForAction($workers, 'chat');
        $complete = self::httpForAction($workers, 'complete');

        $chatStatus = self::status($chat);
        $completeStatus = self::status($complete);

        $case = $snapshot['case'] ?? null;
        $assignment = $snapshot['assignments'][0] ?? null;
        $honorarium = $snapshot['honoraria'][0] ?? null;

        $branch = match (true) {
            $completeStatus === 200 && $chatStatus === 403 => 'complete_wins',
            $completeStatus === 200 && $chatStatus === 201 => 'chat_wins',
            default => null,
        };

        $checks[] = self::check('kombinasi respons sah', $branch !== null, [
            'chat' => $chatStatus,
            'complete' => $completeStatus,
        ]);

        $checks[] = self::check(
            'case completed',
            ($case['consultation_status'] ?? null) === LegalCase::CONSULTATION_COMPLETED,
            $case['consultation_status'] ?? null,
        );
        $checks[] = self::check(
            'consultation_completed_at terisi',
            ($case['consultation_completed_at'] ?? null) !== null,
            $case['consultation_completed_at'] ?? null,
        );
        $checks[] = self::check(
            'assignment completed dan melepas active_case_id',
            ($assignment['status'] ?? null) === 'completed'
                && ($assignment['active_case_id'] ?? 'missing') === null,
            $assignment,
        );
        $checks[] = self::check(
            'honorarium tidak diubah complete',
            ($honorarium['status'] ?? null) === 'pending_amount',
            $honorarium,
        );
        $checks[] = self::check(
            'audit consultation.completed tepat sekali',
            ($snapshot['audit']['consultation.completed'] ?? 0) === 1,
            $snapshot['audit']['consultation.completed'] ?? 0,
        );

        if ($branch === 'complete_wins') {
            $checks[] = self::check('tidak ada pesan chat', $snapshot['chat_count'] === 0, $snapshot['chat_count']);
        }

        if ($branch === 'chat_wins') {
            $checks[] = self::check('tepat satu pesan chat', $snapshot['chat_count'] === 1, $snapshot['chat_count']);
        }

        return self::verdict($checks);
    }

    /**
     * @param  array<string, array{action: string, result: array<string, mixed>}>  $workers
     * @return array<string, mixed>|null
     */
    private static function httpForAction(array $workers, string $action): ?array
    {
        foreach ($workers as $worker) {
            if (($worker['action'] ?? null) === $action) {
                return self::http($worker);
            }
        }

        return null;
    }

    /**
     * @param  array{action: string, result: array<string, mixed>}|null  $worker
     * @return array<string, mixed>|null
     */
    private static function http(?array $worker): ?array
    {
        $http = $worker['result']['http'] ?? null;

        return is_array($http) ? $http : null;
    }

    /**
     * @param  array<string, mixed>|null  $http
     */
    private static function status(?array $http): ?int
    {
        return isset($http['status']) ? (int) $http['status'] : null;
    }

    /**
     * @param  array<string, mixed>|null  $http
     */
    private static function bodyCode(?array $http): ?string
    {
        $body = $http['body'] ?? null;

        if (! is_array($body)) {
            return null;
        }

        $code = $body['code'] ?? null;

        return is_string($code) ? $code : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $checks
     * @return array{status: string, checks: array<int, array<string, mixed>>}
     */
    private static function verdict(array $checks): array
    {
        foreach ($checks as $check) {
            if (! $check['ok']) {
                return ['status' => 'FAIL', 'checks' => $checks];
            }
        }

        return ['status' => 'PASS', 'checks' => $checks];
    }

    /**
     * @return array<string, mixed>
     */
    private static function check(string $name, bool $ok, mixed $actual): array
    {
        return ['name' => $name, 'ok' => $ok, 'actual' => $actual];
    }
}
