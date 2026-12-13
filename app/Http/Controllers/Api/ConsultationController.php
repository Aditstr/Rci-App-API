<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\AssignmentConflictException;
use App\Exceptions\MembershipRequiredException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreConsultationRequest;
use App\Http\Resources\ConsultationResource;
use App\Models\LegalCase;
use App\Services\ConsultationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsultationController extends Controller
{
    public function __construct(
        protected ConsultationService $consultations,
    ) {}

    /**
     * Create a consultation for the authenticated client.
     *
     * POST /api/v1/rci/consultations
     */
    public function store(StoreConsultationRequest $request): JsonResponse
    {
        try {
            $case = $this->consultations->create($request->user(), $request->validated());
        } catch (MembershipRequiredException $e) {
            return response()->json([
                'success' => false,
                'code' => 'MEMBERSHIP_REQUIRED',
                'message' => $e->getMessage(),
                'data' => null,
            ], 403);
        }

        $case->load('client');

        return response()->json([
            'success' => true,
            'message' => 'Konsultasi berhasil diajukan.',
            'data' => new ConsultationResource($case),
        ], 201);
    }

    /**
     * Cancel the authenticated client's consultation before it starts.
     *
     * POST /api/v1/rci/consultations/{public_ref}/cancel
     */
    public function cancel(Request $request, string $publicRef): JsonResponse
    {
        try {
            $case = $this->consultations->cancel($request->user(), $publicRef);
        } catch (AssignmentConflictException $e) {
            return response()->json([
                'success' => false,
                'code' => 'CANCELLATION_NOT_ALLOWED',
                'message' => 'Konsultasi tidak dapat dibatalkan pada status ini.',
                'data' => null,
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Konsultasi berhasil dibatalkan.',
            'data' => [
                'public_ref' => $case->public_ref,
                'consultation_status' => $case->consultation_status,
            ],
        ]);
    }

    /**
     * List the authenticated client's consultations, newest first.
     *
     * GET /api/v1/rci/consultations
     */
    public function index(Request $request): JsonResponse
    {
        $consultations = LegalCase::with('client')
            ->where('client_id', $request->user()->id)
            ->whereNotNull('consultation_status')
            ->orderByDesc('created_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'message' => 'Daftar konsultasi berhasil diambil.',
            'data' => ConsultationResource::collection($consultations)->response()->getData(true),
        ]);
    }

    /**
     * Show one consultation to its owner or to a paralegal assigned to it.
     *
     * GET /api/v1/rci/consultations/{public_ref}
     */
    public function show(Request $request, string $publicRef): JsonResponse
    {
        $case = LegalCase::with('client')
            ->where('public_ref', $publicRef)
            ->whereNotNull('consultation_status')
            ->first();

        if (! $case) {
            abort(404);
        }

        $user = $request->user();

        $isOwner = $case->client_id === $user->id;

        $isAssignedParalegal = $user->role === 'paralegal'
            && $case->consultationAssignments()
                ->where('paralegal_id', $user->id)
                ->whereIn('status', ['active', 'completed'])
                ->exists();

        // Released and unassigned paralegals get the same 404 as strangers.
        if (! $isOwner && ! $isAssignedParalegal) {
            abort(404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Detail konsultasi berhasil diambil.',
            'data' => new ConsultationResource($case),
        ]);
    }
}
