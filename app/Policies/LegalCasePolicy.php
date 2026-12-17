<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class LegalCasePolicy
{
    /**
     * Determine whether the user can view the case details.
     */
    public function view(User $user, LegalCase $case): bool
    {
        return $user->id === $case->client_id || $user->id === $case->expert_id;
    }

    /**
     * Determine whether the user can update the case status (e.g. in Kanban).
     */
    public function updateStatus(User $user, LegalCase $case): bool
    {
        return $user->id === $case->expert_id;
    }

    /**
     * Determine whether the client can approve or reject the quotation.
     */
    public function manageQuotation(User $user, LegalCase $case): bool
    {
        return $user->id === $case->client_id && $case->quotation_status === 'pending_client_approval';
    }

    /**
     * Determine whether the lawyer can send a quotation.
     */
    public function sendQuotation(User $user, LegalCase $case): bool
    {
        return $user->id === $case->expert_id && $user->role === 'lawyer';
    }

    /**
     * Determine whether the user can read the case chat room.
     */
    public function message(User $user, LegalCase $case): bool
    {
        if ($case->consultation_status === null) {
            return $user->id === $case->client_id || $user->id === $case->expert_id;
        }

        if ($user->id === $case->client_id) {
            return true;
        }

        if ($user->role !== 'paralegal') {
            return false;
        }

        return match ($case->consultation_status) {
            LegalCase::CONSULTATION_ASSIGNED,
            LegalCase::CONSULTATION_IN_PROGRESS => $this->hasConsultationAssignment($user, $case, 'active'),
            LegalCase::CONSULTATION_COMPLETED => $this->hasConsultationAssignment($user, $case, 'completed'),
            default => false,
        };
    }

    /**
     * Determine whether the user can send messages to the case chat room.
     */
    public function sendMessage(User $user, LegalCase $case): bool
    {
        if ($case->consultation_status === null) {
            if (in_array($case->status, ['completed', 'cancelled'], true)) {
                return false;
            }

            return $user->id === $case->client_id || $user->id === $case->expert_id;
        }

        if (! in_array($case->consultation_status, [
            LegalCase::CONSULTATION_ASSIGNED,
            LegalCase::CONSULTATION_IN_PROGRESS,
        ], true)) {
            return false;
        }

        if ($user->id === $case->client_id) {
            return true;
        }

        return $user->role === 'paralegal'
            && $this->hasConsultationAssignment($user, $case, 'active');
    }

    /**
     * Reading history never grants the right to mark it as read.
     */
    public function markAsRead(User $user, LegalCase $case): bool
    {
        return $this->sendMessage($user, $case);
    }

    /**
     * Determine whether the user can upload documents to the case.
     */
    public function uploadDocument(User $user, LegalCase $case): bool
    {
        // Document review is the paid R3 service, never part of a consultation.
        if ($case->consultation_status !== null) {
            return false;
        }

        if (in_array($case->status, ['completed', 'cancelled'], true)) {
            return false;
        }

        return $user->id === $case->client_id || $user->id === $case->expert_id;
    }

    private function hasConsultationAssignment(User $user, LegalCase $case, string $status): bool
    {
        return $case->consultationAssignments()
            ->where('paralegal_id', $user->id)
            ->where('status', $status)
            ->exists();
    }

    /**
     * Determine whether the paralegal can escalate the case to a lawyer.
     */
    public function escalate(User $user, LegalCase $case): bool
    {
        return $user->id === $case->expert_id
            && $user->role === 'paralegal'
            && $case->consultation_status === null
            && $case->canBeEscalated();
    }

    // ──────────────────────────────────────────────
    // Completion Flow
    // ──────────────────────────────────────────────

    /**
     * Determine whether the expert can mark the case as completed.
     */
    public function completeCase(User $user, LegalCase $case): bool
    {
        return $user->id === $case->expert_id && $case->canBeCompleted();
    }

    /**
     * Determine whether the client can confirm case completion.
     */
    public function confirmCompletion(User $user, LegalCase $case): bool
    {
        Log::info('confirmCompletion policy check:', [
            'user_id' => $user->id,
            'case_client_id' => $case->client_id,
            'status' => $case->status,
            'isAwaiting' => $case->isAwaitingConfirmation(),
        ]);

        return $user->id === $case->client_id && $case->isAwaitingConfirmation();
    }

    /**
     * Determine whether the client can dispute the case completion.
     */
    public function disputeCase(User $user, LegalCase $case): bool
    {
        return $user->id === $case->client_id && $case->canBeDisputed();
    }

    /**
     * Determine whether the client can cancel the case.
     */
    public function cancelCase(User $user, LegalCase $case): bool
    {
        return $user->id === $case->client_id && $case->canBeCancelled();
    }
}
