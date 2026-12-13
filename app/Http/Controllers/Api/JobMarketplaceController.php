<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LegalCaseResource;
use App\Models\LegalCase;
use App\Notifications\CaseStatusUpdated;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JobMarketplaceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = LegalCase::with(['client:id,name'])
            ->whereNull('expert_id')
            ->whereNull('consultation_status')
            ->where('status', 'submitted')
            ->whereRaw('is_marketplace = true')
            ->orderByDesc('created_at');

        if ($request->has('category')) {
            $query->where('category', $request->input('category'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Feed Job Marketplace Paralegal',
            'data' => LegalCaseResource::collection($query->paginate(15))->response()->getData(true),
        ]);
    }

    public function apply(Request $request, $case_id): JsonResponse
    {
        $user = $request->user()->load('expertProfile');

        if (! $user->expertProfile || ! $user->expertProfile->isApproved()) {
            return response()->json([
                'success' => false,
                'message' => 'Anda harus lulus Ujian SOP (Terverifikasi) untuk mengambil kasus.',
            ], 403);
        }

        try {
            $case = DB::transaction(function () use ($case_id, $user): ?LegalCase {
                $locked = LegalCase::whereKey($case_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $locked->is_marketplace
                    || $locked->expert_id !== null
                    || $locked->consultation_status !== null
                    || $locked->status !== 'submitted') {
                    return null;
                }

                // Update via query builder to bypass Eloquent casting DB::raw('false') to true.
                LegalCase::whereKey($locked->id)->update([
                    'expert_id' => $user->id,
                    'status' => 'assigned',
                    'assigned_at' => now(),
                    'is_marketplace' => DB::raw('false'),
                ]);

                $locked->refresh();
                $locked->load('client');
                $locked->client?->notify(new CaseStatusUpdated($locked, 'Kasus Anda telah diambil oleh pakar hukum '.$user->name.' dan sedang diproses.'));

                return $locked;
            });
        } catch (ModelNotFoundException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Marketplace Apply Error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil kasus. Silakan coba lagi.',
            ], 500);
        }

        if ($case === null) {
            return response()->json([
                'success' => false,
                'message' => 'Kasus tidak lagi tersedia di marketplace.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Berhasil melamar kasus dan menugaskan ke profil Anda.',
            'data' => new LegalCaseResource($case),
        ]);
    }
}
