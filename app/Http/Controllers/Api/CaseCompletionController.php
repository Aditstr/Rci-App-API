<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LegalCaseResource;
use App\Models\LegalCase;
use App\Notifications\CaseStatusUpdated;
use App\Services\EscrowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CaseCompletionController extends Controller
{
    public function __construct(
        protected EscrowService $escrowService,
    ) {}

    // ──────────────────────────────────────────────────────────────
    // 1. Expert marks case as done → awaiting_confirmation
    // ──────────────────────────────────────────────────────────────

    /**
     * Expert marks the case as completed.
     * Status transitions to 'awaiting_confirmation' until client confirms.
     *
     * POST /api/v1/expert/cases/{id}/complete
     *
     * Body: { "completion_notes": "Kasus selesai ditangani..." }
     */
    public function expertComplete(Request $request, $id): JsonResponse
    {
        $request->validate([
            'completion_notes' => ['required', 'string', 'max:5000'],
        ], [
            'completion_notes.required' => 'Catatan penyelesaian wajib diisi sebagai rangkuman hasil kerja.',
            'completion_notes.max'      => 'Catatan penyelesaian maksimal 5000 karakter.',
        ]);

        $case = LegalCase::findOrFail($id);

        Gate::authorize('completeCase', $case);

        $case->update([
            'status'              => 'awaiting_confirmation',
            'completion_notes'    => $request->input('completion_notes'),
            'expert_completed_at' => now(),
        ]);

        // Notify the client
        $case->load('client');
        if ($case->client) {
            $case->client->notify(new CaseStatusUpdated(
                $case,
                "Expert telah menyelesaikan kasus #{$case->case_number} \"{$case->title}\". "
                . "Silakan konfirmasi penyelesaian atau ajukan keberatan jika ada masalah."
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Kasus ditandai selesai. Menunggu konfirmasi dari klien.',
            'data'    => new LegalCaseResource($case->load(['client', 'expert.expertProfile', 'documents'])),
        ]);
    }

    // ──────────────────────────────────────────────────────────────
    // 2. Client confirms completion → completed + escrow release
    // ──────────────────────────────────────────────────────────────

    /**
     * Client confirms the case is completed satisfactorily.
     * This triggers:
     *  - Case status → 'completed'
     *  - Escrow release, per hold purpose
     *  - Notifications to expert
     *
     * Status and payout commit together: a failed release leaves the case in
     * 'awaiting_confirmation' so it can be retried.
     *
     * POST /api/v1/cases/{id}/confirm-completion
     */
    public function clientConfirm(Request $request, $id): JsonResponse
    {
        $case = LegalCase::findOrFail($id);

        Gate::authorize('confirmCompletion', $case);

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($case) {
                $locked = LegalCase::whereKey($case->getKey())->lockForUpdate()->firstOrFail();

                if (! $locked->isAwaitingConfirmation()) {
                    throw new \RuntimeException('Kasus ini tidak sedang menunggu konfirmasi klien.');
                }

                $locked->update([
                    'status'              => 'completed',
                    'completed_at'        => now(),
                    'client_confirmed_at' => now(),
                ]);

                $this->escrowService->releaseFunds($locked);
            });
        } catch (\RuntimeException $e) {
            \Illuminate\Support\Facades\Log::error(
                "Escrow release gagal untuk kasus #{$case->case_number}: " . $e->getMessage()
            );

            return response()->json([
                'success' => false,
                'message' => 'Kasus belum dapat diselesaikan karena dana escrow gagal dicairkan. Silakan hubungi admin.',
                'data'    => null,
            ], 422);
        }

        $case->refresh();

        // Notify the expert about completion + payment
        $case->load('expert');
        if ($case->expert) {
            $case->expert->notify(new CaseStatusUpdated(
                $case,
                "Klien telah mengkonfirmasi penyelesaian kasus #{$case->case_number}. "
                . "Dana telah dicairkan ke wallet Anda. Terima kasih atas kerja profesional Anda!"
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Kasus dikonfirmasi selesai. Dana telah dicairkan ke expert.',
            'data'    => new LegalCaseResource($case->load(['client', 'expert.expertProfile'])),
        ]);
    }

    // ──────────────────────────────────────────────────────────────
    // 3. Client disputes the completion → dispute
    // ──────────────────────────────────────────────────────────────

    /**
     * Client disputes the case completion.
     * This freezes the escrow and requires admin intervention.
     *
     * POST /api/v1/cases/{id}/dispute
     *
     * Body: { "dispute_reason": "Hasil tidak sesuai dengan..." }
     */
    public function clientDispute(Request $request, $id): JsonResponse
    {
        $request->validate([
            'dispute_reason' => ['required', 'string', 'max:2000'],
        ], [
            'dispute_reason.required' => 'Alasan keberatan wajib diisi.',
            'dispute_reason.max'      => 'Alasan keberatan maksimal 2000 karakter.',
        ]);

        $case = LegalCase::findOrFail($id);

        Gate::authorize('disputeCase', $case);

        $case->update([
            'status'         => 'dispute',
            'dispute_reason' => $request->input('dispute_reason'),
        ]);

        // Notify the expert about the dispute
        $case->load(['expert', 'client']);
        if ($case->expert) {
            $case->expert->notify(new CaseStatusUpdated(
                $case,
                "Klien mengajukan keberatan terhadap penyelesaian kasus #{$case->case_number}. "
                . "Alasan: {$request->input('dispute_reason')}. "
                . "Tim admin akan meninjau kasus ini."
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Keberatan berhasil diajukan. Tim admin akan meninjau kasus ini.',
            'data'    => new LegalCaseResource($case),
        ]);
    }

    // ──────────────────────────────────────────────────────────────
    // 4. Client cancels the case → cancelled + refund
    // ──────────────────────────────────────────────────────────────

    /**
     * Client cancels a case before it is actively being worked on.
     * This triggers an automatic escrow refund if funds were locked.
     *
     * POST /api/v1/cases/{id}/cancel
     *
     * Body: { "cancellation_reason": "Saya sudah tidak membutuhkan..." }
     */
    public function clientCancel(Request $request, $id): JsonResponse
    {
        $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $case = LegalCase::findOrFail($id);

        Gate::authorize('cancelCase', $case);

        $refunded = false;

        try {
            // Status change and refund commit together. The model observer
            // refunds every pending hold for this case.
            \Illuminate\Support\Facades\DB::transaction(function () use ($case, $request, &$refunded) {
                $locked = LegalCase::whereKey($case->getKey())->lockForUpdate()->firstOrFail();

                $refunded = \App\Models\WalletTransaction::where('type', 'escrow_hold')
                    ->where('status', 'pending')
                    ->where('reference_type', LegalCase::class)
                    ->where('reference_id', $locked->id)
                    ->exists();

                $locked->update([
                    'status'              => 'cancelled',
                    'cancellation_reason' => $request->input('cancellation_reason', 'Dibatalkan oleh klien.'),
                ]);

                LegalCase::whereKey($locked->id)->update([
                    'is_marketplace' => \Illuminate\Support\Facades\DB::raw('false'),
                ]);
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error(
                "Pembatalan kasus #{$case->case_number} gagal: " . $e->getMessage()
            );

            return response()->json([
                'success' => false,
                'message' => 'Kasus gagal dibatalkan. Silakan coba lagi atau hubungi admin.',
                'data'    => null,
            ], 500);
        }

        $case->refresh();

        // Notify the expert if assigned
        $case->load('expert');
        if ($case->expert) {
            $case->expert->notify(new CaseStatusUpdated(
                $case,
                "Klien telah membatalkan kasus #{$case->case_number}. "
                . "Alasan: " . ($request->input('cancellation_reason') ?: 'Tidak ada alasan yang diberikan.')
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Kasus berhasil dibatalkan.'
                . ($refunded ? ' Dana escrow yang tertahan telah dikembalikan ke dompet Anda.' : ''),
            'data'    => new LegalCaseResource($case),
        ]);
    }
}
