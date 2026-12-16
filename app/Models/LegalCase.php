<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class LegalCase extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The table associated with the model.
     */
    protected $table = 'cases';

    public const CONSULTATION_QUEUED = 'queued';

    public const CONSULTATION_ASSIGNED = 'assigned';

    public const CONSULTATION_IN_PROGRESS = 'in_progress';

    public const CONSULTATION_COMPLETED = 'completed';

    public const CONSULTATION_CANCELLED = 'cancelled';

    public const EXPERT_EDITABLE_STATUSES = [
        'assigned',
        'active',
        'in_progress',
        'reviewing',
        'on_hold',
    ];

    protected $fillable = [
        'case_number',
        'client_id',
        'expert_id',
        'paralegal_id',
        'title',
        'description',
        'category',
        'status',
        'priority',
        'ai_complexity_score',
        'ai_estimated_cost',
        'ai_review_result',
        'submitted_at',
        'assigned_at',
        'completed_at',
        'is_marketplace',
        'proposed_fee',
        'fee_notes',
        'fee_structure',
        'quotation_status',
        // Completion flow
        'completion_notes',
        'expert_completed_at',
        'client_confirmed_at',
        'dispute_reason',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'ai_review_result' => 'array',
            'ai_complexity_score' => 'integer',
            'ai_estimated_cost' => 'decimal:2',
            'submitted_at' => 'datetime',
            'assigned_at' => 'datetime',
            'completed_at' => 'datetime',
            'is_marketplace' => 'boolean',
            'proposed_fee' => 'decimal:2',
            'expert_completed_at' => 'datetime',
            'client_confirmed_at' => 'datetime',
            'consultation_status' => 'string',
            'consultation_started_at' => 'datetime',
            'consultation_completed_at' => 'datetime',
            'consultation_consent_at' => 'datetime',
        ];
    }

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::updated(function (LegalCase $case) {
            // Trigger automatic refund when status changes to 'cancelled'
            if ($case->wasChanged('status') && $case->status === 'cancelled') {
                try {
                    app(\App\Services\EscrowService::class)->refundEscrow($case);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error("Gagal melakukan refund otomatis untuk kasus #{$case->case_number}: " . $e->getMessage());
                    // Rethrow to rollback any surrounding DB transactions (like Filament's save)
                    throw $e;
                }
            }
        });
    }

    // ──────────────────────────────────────────────
    // Relationships
    // ──────────────────────────────────────────────

    /**
     * The client who submitted this case.
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    /**
     * The expert (paralegal/lawyer) assigned to this case.
     */
    public function expert(): BelongsTo
    {
        return $this->belongsTo(User::class, 'expert_id');
    }

    /**
     * Documents attached to this case.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(CaseDocument::class, 'case_id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class, 'case_id');
    }

    /**
     * Chat messages for this case.
     */
    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'case_id');
    }

    public function complianceFlags(): HasMany
    {
        return $this->hasMany(ComplianceFlag::class, 'case_id');
    }

    /**
     * Payments related to this case.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'case_id');
    }

    /**
     * AI-matched experts for this case.
     */
    public function caseMatches(): HasMany
    {
        return $this->hasMany(CaseMatch::class, 'case_id');
    }

    /**
     * Every consultation assignment, including released ones.
     */
    public function consultationAssignments(): HasMany
    {
        return $this->hasMany(ConsultationAssignment::class, 'case_id');
    }

    /**
     * The assignment currently holding this case, if any.
     */
    public function activeConsultationAssignment(): HasOne
    {
        return $this->hasOne(ConsultationAssignment::class, 'active_case_id');
    }

    public function serviceEngagements(): HasMany
    {
        return $this->hasMany(ServiceEngagement::class, 'case_id');
    }

    public function servicePayments(): HasMany
    {
        return $this->hasMany(ServicePayment::class, 'case_id');
    }

    public function commissionItems(): HasMany
    {
        return $this->hasMany(CommissionItem::class, 'case_id');
    }

    public function escrowReconciliationItems(): HasMany
    {
        return $this->hasMany(EscrowReconciliationItem::class, 'case_id');
    }

    public function auditEvents(): MorphMany
    {
        return $this->morphMany(AuditEvent::class, 'subject');
    }

    // ──────────────────────────────────────────────
    // Helper Methods
    // ──────────────────────────────────────────────

    /**
     * Generate a unique case number (e.g., RCI-20260214-00001).
     */
    public static function generateCaseNumber(): string
    {
        $date = now()->format('Ymd');
        $lastCase = static::withTrashed()
            ->where('case_number', 'like', "RCI-{$date}-%")
            ->orderByDesc('case_number')
            ->first();

        $sequence = $lastCase
            ? (int) substr($lastCase->case_number, -5) + 1
            : 1;

        return sprintf('RCI-%s-%05d', $date, $sequence);
    }

    // ──────────────────────────────────────────────
    // Completion Flow Helpers
    // ──────────────────────────────────────────────

    /**
     * Check if the case is awaiting client confirmation.
     */
    public function isAwaitingConfirmation(): bool
    {
        return $this->status === 'awaiting_confirmation';
    }

    /**
     * Check if the expert can mark this case as completed.
     * Case must be actively worked on (in_progress, reviewing, or escalated).
     */
    public function canBeCompleted(): bool
    {
        return in_array($this->status, ['in_progress', 'reviewing', 'escalated', 'active']);
    }

    /**
     * Check if the client can cancel this case.
     * Only before it's actively being worked on or already finished.
     */
    public function canBeCancelled(): bool
    {
        return in_array($this->status, ['submitted', 'pending', 'assigned', 'active', 'bidding']);
    }

    /**
     * Check if the client can dispute this case.
     * Only when awaiting confirmation.
     */
    public function canBeDisputed(): bool
    {
        return $this->status === 'awaiting_confirmation';
    }

    public function canExpertUpdateStatus(): bool
    {
        return in_array($this->status, self::EXPERT_EDITABLE_STATUSES, true);
    }

    public function canBeEscalated(): bool
    {
        return in_array($this->status, self::EXPERT_EDITABLE_STATUSES, true);
    }
}
