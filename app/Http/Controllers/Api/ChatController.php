<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Events\ChatMessageSent;
use App\Events\ConsultationMessageSent;
use App\Exceptions\AssignmentConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ChatMessageResource;
use App\Http\Resources\ConsultationChatMessageResource;
use App\Models\AuditEvent;
use App\Models\ChatMessage;
use App\Models\ComplianceFlag;
use App\Models\ConsultationAssignment;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\OffPlatformPaymentDetector;
use App\Support\ConsultationAssignmentOutcome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class ChatController extends Controller
{
    public function __construct(
        protected OffPlatformPaymentDetector $paymentDetector,
    ) {}

    /**
     * Get chat messages for a specific legal case.
     *
     * GET /api/cases/{id}/messages
     */
    public function index(Request $request, int $caseId): JsonResponse
    {
        $case = LegalCase::findOrFail($caseId);
        $user = $request->user();

        Gate::authorize('message', $case);

        $messages = ChatMessage::with([
            'sender:id,name,role',
            'complianceFlags' => fn ($query) => $query
                ->where('reporter_id', $user->id)
                ->where('source', ComplianceFlag::SOURCE_USER_REPORT),
        ])
            ->where('case_id', $case->id)
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $case->consultation_status === null
                ? ChatMessageResource::collection($messages)
                : ConsultationChatMessageResource::collection($messages),
        ]);
    }

    /**
     * Send a new chat message to a specific legal case.
     *
     * POST /api/cases/{id}/messages
     */
    public function store(Request $request, int $caseId): JsonResponse
    {
        $case = LegalCase::findOrFail($caseId);

        if ($case->consultation_status !== null) {
            return $this->storeConsultationMessage($request, $case);
        }

        $user = $request->user();

        Gate::authorize('sendMessage', $case);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['string', 'url'],
        ]);

        $analysis = $user->isExpert()
            ? $this->paymentDetector->analyze($validated['message'])
            : ['score' => 0, 'severity' => 'low', 'signals' => [], 'should_flag' => false, 'should_block' => false];

        if ($analysis['should_block']) {
            ComplianceFlag::create([
                'case_id' => $case->id,
                'subject_user_id' => $user->id,
                'type' => ComplianceFlag::TYPE_OFF_PLATFORM_PAYMENT,
                'source' => ComplianceFlag::SOURCE_AUTOMATIC,
                'severity' => $analysis['severity'],
                'risk_score' => $analysis['score'],
                'matched_signals' => $analysis['signals'],
                'evidence_text' => $validated['message'],
                'status' => 'pending',
            ]);

            return response()->json([
                'success' => false,
                'code' => 'OFF_PLATFORM_PAYMENT_BLOCKED',
                'message' => 'Pesan tidak dikirim karena terdeteksi mengarahkan pembayaran di luar RCI. Gunakan penawaran, dompet, dan escrow resmi RCI.',
            ], 422);
        }

        $chatMessage = DB::transaction(function () use ($case, $user, $validated, $analysis) {
            $message = ChatMessage::create([
                'case_id' => $case->id,
                'sender_id' => $user->id,
                'message' => $validated['message'],
                'attachments' => $validated['attachments'] ?? [],
            ]);

            if ($analysis['should_flag']) {
                ComplianceFlag::create([
                    'case_id' => $case->id,
                    'message_id' => $message->id,
                    'subject_user_id' => $user->id,
                    'type' => ComplianceFlag::TYPE_OFF_PLATFORM_PAYMENT,
                    'source' => ComplianceFlag::SOURCE_AUTOMATIC,
                    'severity' => $analysis['severity'],
                    'risk_score' => $analysis['score'],
                    'matched_signals' => $analysis['signals'],
                    'evidence_text' => $validated['message'],
                    'status' => 'pending',
                ]);
            }

            return $message;
        });

        $chatMessage->load('sender:id,name,role');

        try {
            ChatMessageSent::dispatch($chatMessage);
        } catch (\Exception $e) {
            Log::error('Broadcasting failed: '.$e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Pesan berhasil dikirim.',
            'data' => new ChatMessageResource($chatMessage),
        ], 201);
    }

    /**
     * Mark unread messages in the case chat room as read.
     * Only marks messages that were NOT sent by the current user.
     *
     * PUT /api/cases/{id}/messages/read
     */
    public function markAsRead(Request $request, $id): JsonResponse
    {
        $case = LegalCase::findOrFail($id);
        $user = $request->user();

        Gate::authorize(
            $case->consultation_status === null ? 'message' : 'markAsRead',
            $case,
        );

        // Mark messages as read where sender_id != current user
        ChatMessage::where('case_id', $case->id)
            ->where('sender_id', '!=', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'Pesan telah ditandai sebagai dibaca.',
        ]);
    }

    /**
     * Consultation chat: the first message starts the consultation, so the
     * message, the status transition, and the audit row share one transaction.
     */
    private function storeConsultationMessage(Request $request, LegalCase $case): JsonResponse
    {
        Gate::authorize('sendMessage', $case);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array'],
        ]);

        if (! empty($validated['attachments'])) {
            return response()->json([
                'success' => false,
                'code' => 'ATTACHMENT_NOT_ALLOWED',
                'message' => 'Lampiran belum tersedia pada konsultasi.',
            ], 422);
        }

        $user = $request->user();

        $analysis = $user->isExpert()
            ? $this->paymentDetector->analyze($validated['message'])
            : ['score' => 0, 'severity' => 'low', 'signals' => [], 'should_flag' => false, 'should_block' => false];

        if ($analysis['should_block']) {
            ComplianceFlag::create([
                'case_id' => $case->id,
                'subject_user_id' => $user->id,
                'type' => ComplianceFlag::TYPE_OFF_PLATFORM_PAYMENT,
                'source' => ComplianceFlag::SOURCE_AUTOMATIC,
                'severity' => $analysis['severity'],
                'risk_score' => $analysis['score'],
                'matched_signals' => $analysis['signals'],
                'evidence_text' => $validated['message'],
                'status' => 'pending',
            ]);

            return response()->json([
                'success' => false,
                'code' => 'OFF_PLATFORM_PAYMENT_BLOCKED',
                'message' => 'Pesan tidak dikirim karena terdeteksi mengarahkan pembayaran di luar RCI. Gunakan penawaran, dompet, dan escrow resmi RCI.',
            ], 422);
        }

        try {
            $outcome = DB::transaction(function () use ($case, $user, $validated, $analysis) {
                $locked = LegalCase::query()
                    ->whereKey($case->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! Gate::forUser($user)->allows('sendMessage', $locked)) {
                    throw new AuthorizationException('Anda tidak dapat mengirim pesan pada konsultasi ini.');
                }

                // Membership is only checked before the consultation starts.
                if ($locked->consultation_status === LegalCase::CONSULTATION_ASSIGNED
                    && ! $locked->client?->hasActiveSubscription()) {
                    return $this->cancelExpiredConsultation($locked, $user);
                }

                $message = ChatMessage::create([
                    'case_id' => $locked->id,
                    'sender_id' => $user->id,
                    'message' => $validated['message'],
                    'attachments' => [],
                ]);

                if ($analysis['should_flag']) {
                    ComplianceFlag::create([
                        'case_id' => $locked->id,
                        'message_id' => $message->id,
                        'subject_user_id' => $user->id,
                        'type' => ComplianceFlag::TYPE_OFF_PLATFORM_PAYMENT,
                        'source' => ComplianceFlag::SOURCE_AUTOMATIC,
                        'severity' => $analysis['severity'],
                        'risk_score' => $analysis['score'],
                        'matched_signals' => $analysis['signals'],
                        'evidence_text' => $validated['message'],
                        'status' => 'pending',
                    ]);
                }

                if ($locked->consultation_status === LegalCase::CONSULTATION_ASSIGNED) {
                    $updated = LegalCase::whereKey($locked->id)
                        ->where('consultation_status', LegalCase::CONSULTATION_ASSIGNED)
                        ->update([
                            'consultation_status' => LegalCase::CONSULTATION_IN_PROGRESS,
                            'consultation_started_at' => now(),
                        ]);

                    if ($updated !== 1) {
                        throw new AssignmentConflictException;
                    }

                    AuditEvent::create([
                        'subject_type' => LegalCase::class,
                        'subject_id' => $locked->id,
                        'actor_id' => $user->id,
                        'action' => 'consultation.started',
                        'after' => [
                            'consultation_status' => LegalCase::CONSULTATION_IN_PROGRESS,
                        ],
                    ]);
                }

                return $message;
            });
        } catch (AssignmentConflictException $e) {
            return response()->json([
                'success' => false,
                'code' => 'CONSULTATION_STATE_CONFLICT',
                'message' => 'Status konsultasi sudah berubah. Muat ulang lalu coba lagi.',
                'data' => null,
            ], 409);
        }

        if ($outcome instanceof ConsultationAssignmentOutcome) {
            return response()->json([
                'success' => false,
                'code' => 'MEMBERSHIP_EXPIRED',
                'message' => 'Membership client sudah berakhir. Konsultasi dibatalkan.',
                'data' => null,
            ], 409);
        }

        $outcome->load('sender:id,name,role');

        try {
            ConsultationMessageSent::dispatch($outcome, (string) $case->public_ref);
        } catch (\Exception $e) {
            Log::error('Broadcasting failed: '.$e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Pesan berhasil dikirim.',
            'data' => new ConsultationChatMessageResource($outcome),
        ], 201);
    }

    /**
     * Cancel a consultation whose client membership lapsed before it started.
     * The transaction commits, then the controller answers 409.
     */
    private function cancelExpiredConsultation(LegalCase $case, User $actor): ConsultationAssignmentOutcome
    {
        $updated = LegalCase::whereKey($case->id)
            ->where('consultation_status', LegalCase::CONSULTATION_ASSIGNED)
            ->update(['consultation_status' => LegalCase::CONSULTATION_CANCELLED]);

        if ($updated !== 1) {
            throw new AssignmentConflictException;
        }

        $assignment = ConsultationAssignment::query()
            ->where('case_id', $case->id)
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();

        if ($assignment) {
            $assignment->update([
                'status' => 'released',
                'released_at' => now(),
                'release_reason' => 'membership_expired',
                'active_case_id' => null,
            ]);

            $assignment->honorarium()->update(['status' => 'void']);
        }

        AuditEvent::create([
            'subject_type' => LegalCase::class,
            'subject_id' => $case->id,
            'actor_id' => $actor->id,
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
}
