<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\AssignmentConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConsultationHistoryResource;
use App\Http\Resources\ConsultationQueueResource;
use App\Services\ConsultationService;
use App\Support\ConsultationAssignmentOutcome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ParalegalConsultationController extends Controller
{
    public function __construct(
        protected ConsultationService $consultations,
    ) {}

    /**
     * Queued consultations available to this paralegal.
     *
     * GET /api/v1/paralegal/consultations/queue
     */
    public function queue(): JsonResponse
    {
        $queue = $this->consultations->queue();

        return response()->json([
            'success' => true,
            'message' => 'Antrean konsultasi berhasil diambil.',
            'data' => ConsultationQueueResource::collection($queue)->response()->getData(true),
        ]);
    }

    /**
     * Accept a queued consultation.
     *
     * POST /api/v1/paralegal/consultations/queue/{public_ref}/accept
     */
    public function accept(Request $request, string $publicRef): JsonResponse
    {
        if ($denied = $this->ensureApprovedParalegal($request)) {
            return $denied;
        }

        try {
            $outcome = $this->consultations->accept($request->user(), $publicRef);
        } catch (AssignmentConflictException $e) {
            return $this->conflict('ASSIGNMENT_CONFLICT', $e->getMessage());
        }

        if ($outcome->status === ConsultationAssignmentOutcome::MEMBERSHIP_EXPIRED) {
            return $this->conflict(
                'MEMBERSHIP_EXPIRED',
                'Membership client sudah berakhir. Konsultasi dibatalkan.',
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Konsultasi berhasil diterima.',
            'data' => [
                'public_ref' => $outcome->case->public_ref,
                'case_id' => $outcome->case->id,
                'consultation_status' => $outcome->case->consultation_status,
                'assigned_at' => $outcome->assignment?->assigned_at,
                'permissions' => [
                    'can_release' => true,
                ],
            ],
        ]);
    }

    /**
     * Active or completed assignments for this paralegal.
     *
     * GET /api/v1/paralegal/consultations?filter=active|completed
     */
    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'filter' => ['sometimes', 'string', Rule::in(['active', 'completed'])],
        ]);

        $history = $this->consultations->history(
            $request->user(),
            $validated['filter'] ?? 'active',
        );

        return response()->json([
            'success' => true,
            'message' => 'Riwayat konsultasi berhasil diambil.',
            'data' => ConsultationHistoryResource::collection($history)->response()->getData(true),
        ]);
    }

    /**
     * Release an active assignment before the consultation starts.
     *
     * POST /api/v1/paralegal/consultations/{public_ref}/release
     */
    public function release(Request $request, string $publicRef): JsonResponse
    {
        if ($denied = $this->ensureApprovedParalegal($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', Rule::in(['unavailable', 'out_of_scope', 'conflict'])],
        ]);

        try {
            $outcome = $this->consultations->release(
                $request->user(),
                $publicRef,
                $validated['reason'],
            );
        } catch (AssignmentConflictException $e) {
            return $this->conflict('RELEASE_NOT_ALLOWED', $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Konsultasi berhasil dilepas.',
            'data' => [
                'public_ref' => $outcome->case->public_ref,
                'consultation_status' => $outcome->case->consultation_status,
            ],
        ]);
    }

    /**
     * Complete a running consultation as its active paralegal.
     *
     * POST /api/v1/paralegal/consultations/{public_ref}/complete
     */
    public function complete(Request $request, string $publicRef): JsonResponse
    {
        if ($denied = $this->ensureApprovedParalegal($request)) {
            return $denied;
        }

        try {
            $case = $this->consultations->complete($request->user(), $publicRef);
        } catch (AuthorizationException $e) {
            return response()->json([
                'success' => false,
                'code' => 'COMPLETION_NOT_ALLOWED',
                'message' => 'Anda tidak memiliki assignment aktif pada konsultasi ini.',
                'data' => null,
            ], 403);
        } catch (AssignmentConflictException $e) {
            return $this->conflict('COMPLETION_NOT_ALLOWED', $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Konsultasi berhasil diselesaikan.',
            'data' => [
                'public_ref' => $case->public_ref,
                'consultation_status' => $case->consultation_status,
                'consultation_completed_at' => $case->consultation_completed_at,
            ],
        ]);
    }

    private function ensureApprovedParalegal(Request $request): ?JsonResponse
    {
        $profile = $request->user()->expertProfile;

        if (! $profile || ! $profile->isApproved()) {
            return response()->json([
                'success' => false,
                'message' => 'Profil paralegal belum disetujui admin.',
            ], 403);
        }

        return null;
    }

    private function conflict(string $code, string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $code,
            'message' => $message,
            'data' => null,
        ], 409);
    }
}
