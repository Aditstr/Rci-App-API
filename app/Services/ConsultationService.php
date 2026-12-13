<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\AssignmentConflictException;
use App\Exceptions\MembershipRequiredException;
use App\Models\AuditEvent;
use App\Models\ConsultationAssignment;
use App\Models\ConsultationHonorarium;
use App\Models\LegalCase;
use App\Models\User;
use App\Support\CaseCategory;
use App\Support\ConsultationAssignmentOutcome;
use App\Support\ConsultationConsent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConsultationService
{
    /**
     * Create a consultation case and its audit event atomically.
     *
     * Membership is re-checked here, inside the transaction, so a stale
     * frontend cannot create a consultation without an active subscription.
     *
     * @param  array{title: string, description: string, category: string}  $data
     */
    public function create(User $client, array $data): LegalCase
    {
        return DB::transaction(function () use ($client, $data) {
            if (! $client->hasActiveSubscription()) {
                throw new MembershipRequiredException;
            }

            $now = now();

            $case = new LegalCase([
                'case_number' => LegalCase::generateCaseNumber(),
                'client_id' => $client->id,
                'title' => $data['title'],
                'description' => $data['description'],
                'category' => CaseCategory::map($data['category']),
                'status' => 'submitted',
                'submitted_at' => $now,
            ]);

            // System attributes are never mass assignable from a request.
            $case->forceFill([
                'public_ref' => (string) Str::uuid(),
                'payment_mode' => 'direct',
                'is_marketplace' => false,
                'consultation_status' => LegalCase::CONSULTATION_QUEUED,
                'consultation_consent_at' => $now,
                'consultation_consent_version' => ConsultationConsent::VERSION,
            ])->save();

            AuditEvent::create([
                'subject_type' => LegalCase::class,
                'subject_id' => $case->id,
                'actor_id' => $client->id,
                'action' => 'consultation.requested',
                'after' => [
                    'consultation_status' => LegalCase::CONSULTATION_QUEUED,
                    'consent_version' => ConsultationConsent::VERSION,
                ],
            ]);

            return $case;
        });
    }

    /**
     * Queued consultations with no active assignment, oldest first.
     */
    public function queue(): LengthAwarePaginator
    {
        return LegalCase::query()
            ->where('consultation_status', LegalCase::CONSULTATION_QUEUED)
            ->whereNotNull('public_ref')
            ->whereDoesntHave('consultationAssignments', fn ($query) => $query->where('status', 'active'))
            ->orderBy('created_at')
            ->paginate(15);
    }

    /**
     * Assign a queued consultation to a paralegal.
     *
     * Membership expiry cancels the consultation and commits before the
     * controller replies 409. Any other failure rolls back the transaction.
     */
    public function accept(User $paralegal, string $publicRef): ConsultationAssignmentOutcome
    {
        try {
            return DB::transaction(function () use ($paralegal, $publicRef) {
                $case = LegalCase::query()
                    ->where('public_ref', $publicRef)
                    ->whereNotNull('consultation_status')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($case->client_id === $paralegal->id) {
                    throw new AuthorizationException('Anda tidak dapat menerima konsultasi milik sendiri.');
                }

                if ($case->consultation_status !== LegalCase::CONSULTATION_QUEUED
                    || $case->consultationAssignments()->where('status', 'active')->exists()) {
                    throw new AssignmentConflictException;
                }

                $client = $case->client;

                if (! $client || ! $client->hasActiveSubscription()) {
                    LegalCase::whereKey($case->id)
                        ->where('consultation_status', LegalCase::CONSULTATION_QUEUED)
                        ->update(['consultation_status' => LegalCase::CONSULTATION_CANCELLED]);

                    AuditEvent::create([
                        'subject_type' => LegalCase::class,
                        'subject_id' => $case->id,
                        'actor_id' => $paralegal->id,
                        'action' => 'consultation.cancelled',
                        'reason_code' => 'membership_expired',
                        'after' => [
                            'consultation_status' => LegalCase::CONSULTATION_CANCELLED,
                        ],
                    ]);

                    return new ConsultationAssignmentOutcome(
                        ConsultationAssignmentOutcome::MEMBERSHIP_EXPIRED,
                        $case->refresh(),
                    );
                }

                $now = now();

                $assignment = ConsultationAssignment::create([
                    'case_id' => $case->id,
                    'paralegal_id' => $paralegal->id,
                    'active_case_id' => $case->id,
                    'status' => 'active',
                    'assigned_at' => $now,
                    'accepted_via' => 'queue',
                ]);

                $updated = LegalCase::whereKey($case->id)
                    ->where('consultation_status', LegalCase::CONSULTATION_QUEUED)
                    ->update(['consultation_status' => LegalCase::CONSULTATION_ASSIGNED]);

                if ($updated !== 1) {
                    throw new AssignmentConflictException;
                }

                ConsultationHonorarium::create([
                    'consultation_assignment_id' => $assignment->id,
                    'case_id' => $case->id,
                    'paralegal_id' => $paralegal->id,
                    'amount' => null,
                    'period' => null,
                    'status' => 'pending_amount',
                    'funding_source' => 'membership',
                ]);

                AuditEvent::create([
                    'subject_type' => LegalCase::class,
                    'subject_id' => $case->id,
                    'actor_id' => $paralegal->id,
                    'action' => 'consultation.assigned',
                    'after' => [
                        'consultation_status' => LegalCase::CONSULTATION_ASSIGNED,
                        'assignment_id' => $assignment->id,
                    ],
                ]);

                return new ConsultationAssignmentOutcome(
                    ConsultationAssignmentOutcome::ASSIGNED,
                    $case->refresh(),
                    $assignment->refresh(),
                );
            });
        } catch (QueryException $e) {
            // Only the active_case_id unique index means "someone else won".
            if ($this->isActiveAssignmentConflict($e)) {
                throw new AssignmentConflictException;
            }

            throw $e;
        }
    }

    /**
     * Release an active assignment before the consultation starts.
     */
    public function release(User $paralegal, string $publicRef, string $reason): ConsultationAssignmentOutcome
    {
        return DB::transaction(function () use ($paralegal, $publicRef, $reason) {
            $case = LegalCase::query()
                ->where('public_ref', $publicRef)
                ->whereNotNull('consultation_status')
                ->lockForUpdate()
                ->firstOrFail();

            $assignment = ConsultationAssignment::query()
                ->where('case_id', $case->id)
                ->where('paralegal_id', $paralegal->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (! $assignment) {
                throw new AuthorizationException('Anda tidak memiliki assignment aktif pada konsultasi ini.');
            }

            if ($case->consultation_status !== LegalCase::CONSULTATION_ASSIGNED
                || $case->consultation_started_at !== null) {
                throw new AssignmentConflictException;
            }

            $assignment->update([
                'status' => 'released',
                'released_at' => now(),
                'release_reason' => $reason,
                'active_case_id' => null,
            ]);

            $updated = LegalCase::whereKey($case->id)
                ->where('consultation_status', LegalCase::CONSULTATION_ASSIGNED)
                ->update(['consultation_status' => LegalCase::CONSULTATION_QUEUED]);

            if ($updated !== 1) {
                throw new AssignmentConflictException;
            }

            $assignment->honorarium()->update(['status' => 'void']);

            AuditEvent::create([
                'subject_type' => LegalCase::class,
                'subject_id' => $case->id,
                'actor_id' => $paralegal->id,
                'action' => 'consultation.released',
                'reason_code' => $reason,
                'before' => [
                    'consultation_status' => LegalCase::CONSULTATION_ASSIGNED,
                    'assignment_status' => 'active',
                ],
                'after' => [
                    'consultation_status' => LegalCase::CONSULTATION_QUEUED,
                    'assignment_status' => 'released',
                    'assignment_id' => $assignment->id,
                ],
            ]);

            return new ConsultationAssignmentOutcome(
                ConsultationAssignmentOutcome::RELEASED,
                $case->refresh(),
                $assignment->refresh(),
            );
        });
    }

    /**
     * Cancel a consultation owned by the client.
     *
     * Only allowed before the consultation starts. An active assignment is
     * released with the R2.3 conventions; no refund or wallet row is created.
     */
    public function cancel(User $client, string $publicRef): LegalCase
    {
        return DB::transaction(function () use ($client, $publicRef) {
            // Scoping by client_id makes another client's reference a 404.
            $case = LegalCase::query()
                ->where('public_ref', $publicRef)
                ->where('client_id', $client->id)
                ->whereNotNull('consultation_status')
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($case->consultation_status, [
                LegalCase::CONSULTATION_QUEUED,
                LegalCase::CONSULTATION_ASSIGNED,
            ], true) || $case->consultation_started_at !== null) {
                throw new AssignmentConflictException;
            }

            $statusBefore = $case->consultation_status;

            $assignment = ConsultationAssignment::query()
                ->where('case_id', $case->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($assignment) {
                $assignment->update([
                    'status' => 'released',
                    'released_at' => now(),
                    'release_reason' => 'client_cancelled',
                    'active_case_id' => null,
                ]);

                $assignment->honorarium()->update(['status' => 'void']);
            }

            $updated = LegalCase::whereKey($case->id)
                ->where('consultation_status', $statusBefore)
                ->update(['consultation_status' => LegalCase::CONSULTATION_CANCELLED]);

            if ($updated !== 1) {
                throw new AssignmentConflictException;
            }

            AuditEvent::create([
                'subject_type' => LegalCase::class,
                'subject_id' => $case->id,
                'actor_id' => $client->id,
                'action' => 'consultation.cancelled',
                'reason_code' => 'client_cancelled',
                'before' => [
                    'consultation_status' => $statusBefore,
                    'assignment_status' => $assignment ? 'active' : null,
                ],
                'after' => [
                    'consultation_status' => LegalCase::CONSULTATION_CANCELLED,
                    'assignment_status' => $assignment ? 'released' : null,
                    'assignment_id' => $assignment?->id,
                ],
            ]);

            return $case->refresh();
        });
    }

    /**
     * Complete a running consultation on behalf of its active paralegal.
     *
     * The assignment row is kept as history. Honorarium is untouched: no
     * amount, invoice, commission, wallet, or escrow row is created here.
     */
    public function complete(User $paralegal, string $publicRef): LegalCase
    {
        return DB::transaction(function () use ($paralegal, $publicRef) {
            $case = LegalCase::query()
                ->where('public_ref', $publicRef)
                ->whereNotNull('consultation_status')
                ->lockForUpdate()
                ->firstOrFail();

            $assignment = ConsultationAssignment::query()
                ->where('case_id', $case->id)
                ->where('paralegal_id', $paralegal->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (! $assignment) {
                throw new AuthorizationException('Anda tidak memiliki assignment aktif pada konsultasi ini.');
            }

            if ($case->consultation_status !== LegalCase::CONSULTATION_IN_PROGRESS
                || $case->consultation_started_at === null) {
                throw new AssignmentConflictException;
            }

            $completedAt = now();

            $assignment->update([
                'status' => 'completed',
                'active_case_id' => null,
            ]);

            $updated = LegalCase::whereKey($case->id)
                ->where('consultation_status', LegalCase::CONSULTATION_IN_PROGRESS)
                ->update([
                    'consultation_status' => LegalCase::CONSULTATION_COMPLETED,
                    'consultation_completed_at' => $completedAt,
                ]);

            if ($updated !== 1) {
                throw new AssignmentConflictException;
            }

            AuditEvent::create([
                'subject_type' => LegalCase::class,
                'subject_id' => $case->id,
                'actor_id' => $paralegal->id,
                'action' => 'consultation.completed',
                'after' => [
                    'consultation_status' => LegalCase::CONSULTATION_COMPLETED,
                    'assignment_status' => 'completed',
                    'assignment_id' => $assignment->id,
                ],
            ]);

            return $case->refresh();
        });
    }

    /**
     * Assignment history for a paralegal. Released assignments appear in neither.
     */
    public function history(User $paralegal, string $filter): LengthAwarePaginator
    {
        $query = ConsultationAssignment::query()
            ->with(['case.client'])
            ->where('paralegal_id', $paralegal->id)
            ->orderByDesc('assigned_at');

        if ($filter === 'completed') {
            $query->where('status', 'completed')
                ->whereHas('case', fn ($case) => $case->where(
                    'consultation_status',
                    LegalCase::CONSULTATION_COMPLETED,
                ));
        } else {
            $query->where('status', 'active')
                ->whereHas('case', fn ($case) => $case->whereIn('consultation_status', [
                    LegalCase::CONSULTATION_ASSIGNED,
                    LegalCase::CONSULTATION_IN_PROGRESS,
                ]));
        }

        return $query->paginate(15);
    }

    /**
     * PostgreSQL reports 23505; SQLite reports 23000. Anything else is a real error.
     */
    private function isActiveAssignmentConflict(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $message = strtolower($e->getMessage());

        if ($sqlState === '23505') {
            return str_contains($message, 'active_case_id');
        }

        if ($sqlState === '23000') {
            return str_contains($message, 'active_case_id')
                && (str_contains($message, 'unique') || str_contains($message, 'duplicate'));
        }

        return false;
    }
}
