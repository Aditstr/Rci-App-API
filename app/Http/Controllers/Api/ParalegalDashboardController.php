<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCaseByAgentRequest;
use App\Http\Resources\LegalCaseResource;
use App\Http\Resources\UserResource;
use App\Models\LegalCase;
use App\Models\User;
use App\Notifications\CaseStatusUpdated;
use App\Services\EscrowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ParalegalDashboardController extends Controller
{
    public function __construct(
        protected EscrowService $escrowService,
    ) {}

    /**
     * Dapatkan statistik ringkas untuk header Dashboard Paralegal.
     *
     * GET /api/paralegal/dashboard/stats
     */
    public function stats(Request $request): JsonResponse
    {
        $user = $request->user()->load('expertProfile');

        // Total Kasus "Baru" (Need Action = pending/assigned but not in progress)
        $newCasesCount = LegalCase::where('expert_id', $user->id)
            ->whereIn('status', ['pending', 'assigned'])
            ->count();

        // Kasus "Reviewing" (Sedang dikerjakan dalam Kanban)
        $reviewingCount = LegalCase::where('expert_id', $user->id)
            ->where('status', 'in_progress')
            ->count();

        // Kasus "Selesai"
        $completedCount = LegalCase::where('expert_id', $user->id)
            ->where('status', 'completed')
            ->count();

        // Pengecekan test / verifikasi SOP
        $isSopPassed = $user->expertProfile ? $user->expertProfile->is_verified : false;

        return response()->json([
            'success' => true,
            'message' => 'Statistik Paralegal Dashboard berhasil dimuat.',
            'data' => [
                'new_cases_count' => $newCasesCount,
                'reviewing_count' => $reviewingCount,
                'completed_count' => $completedCount,
                'is_sop_passed' => $isSopPassed,
            ],
        ]);
    }

    /**
     * Dapatkan daftar kasus untuk Kanban Board (Bisa difilter status).
     *
     * GET /api/paralegal/cases
     */
    public function cases(Request $request): JsonResponse
    {
        $query = LegalCase::with(['client', 'documents'])
            ->where('expert_id', $request->user()->id)
            ->orderByDesc('assigned_at');

        // Filter berdasarkan kolom status (Contoh: "need_action", "reviewing", dll)
        if ($request->has('status')) {
            $statusMap = [
                'need_action' => ['pending', 'assigned'],
                'reviewing' => ['in_progress', 'reviewing'],
            ];

            $reqStatus = $request->input('status');
            if (array_key_exists($reqStatus, $statusMap)) {
                $query->whereIn('status', $statusMap[$reqStatus]);
            } else {
                $query->where('status', $reqStatus);
            }
        }

        return response()->json([
            'success' => true,
            'data' => LegalCaseResource::collection($query->paginate(15))->response()->getData(true),
        ]);
    }

    /**
     * Tampilkan detail kasus.
     * GET /api/paralegal/cases/{id}
     */
    public function show(Request $request, $id): JsonResponse
    {
        $case = LegalCase::where('id', $id)
            ->where('expert_id', $request->user()->id)
            ->whereNull('consultation_status')
            ->with(['client', 'documents'])
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => new LegalCaseResource($case),
        ]);
    }

    /**
     * Dapatkan daftar pengacara aktif yang sudah diverifikasi untuk tujuan eskalasi.
     *
     * GET /api/paralegal/lawyers
     */
    public function lawyers(): JsonResponse
    {
        $lawyers = User::query()
            ->where('role', 'lawyer')
            ->where('is_active', true)
            ->whereHas('expertProfile', function ($query) {
                $query->where('verification_status', 'approved');
            })
            ->with('expertProfile')
            ->orderBy('name')
            ->get()
            ->map(function (User $lawyer): array {
                return [
                    'id' => $lawyer->id,
                    'name' => $lawyer->name,
                    'specializations' => $lawyer->expertProfile?->specialization_tags ?? [],
                    'experience_years' => $lawyer->expertProfile?->experience_years ?? 0,
                    'rating' => $lawyer->expertProfile?->rating ?? 0,
                    'current_workload' => $lawyer->expertProfile?->current_workload ?? 0,
                ];
            });

        return response()->json([
            'success' => true,
            'message' => 'Daftar pengacara terverifikasi berhasil dimuat.',
            'data' => $lawyers,
        ]);
    }

    /**
     * Memperbarui status / memindahkan kartu di Board Kanban
     *
     * POST /api/paralegal/cases/{id}/status
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $request->validate([
            'status' => ['required', 'string', Rule::in([
                'in_progress', 'reviewing', 'on_hold',
            ])],
        ]);

        $case = LegalCase::findOrFail($id);

        Gate::authorize('updateStatus', $case);

        try {
            $case = DB::transaction(function () use ($case, $request) {
                $locked = LegalCase::whereKey($case->getKey())->lockForUpdate()->firstOrFail();

                if ($locked->consultation_status !== null || ! $locked->canExpertUpdateStatus()) {
                    throw new \RuntimeException(
                        "Status kasus tidak dapat diubah dari '{$locked->status}'."
                    );
                }

                $locked->status = $request->input('status');
                $locked->save();

                return $locked;
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ], 422);
        }

        $case->load('client');
        $case->client?->notify(new CaseStatusUpdated($case, 'Status kasus Anda telah diperbarui menjadi '.strtoupper($case->status).' oleh '.$request->user()->name));

        return response()->json([
            'success' => true,
            'message' => 'Status kasus berhasil diperbarui.',
            'data' => new LegalCaseResource($case),
        ]);
    }

    /**
     * Eskalasi kasus ke Advokat / Spesialis.
     *
     * POST /api/paralegal/cases/{id}/escalate
     */
    public function escalate(Request $request, $id): JsonResponse
    {
        $request->validate([
            'lawyer_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $case = LegalCase::findOrFail($id);

        Gate::authorize('escalate', $case);

        // Cari advokat yang sah dan terverifikasi
        $lawyer = User::where('role', 'lawyer')
            ->where('is_active', true)
            ->whereHas('expertProfile', function ($query) {
                $query->where('verification_status', 'approved');
            })
            ->findOrFail($request->input('lawyer_id'));

        $case = DB::transaction(function () use ($case, $lawyer, $request) {
            $locked = LegalCase::whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if (! Gate::forUser($request->user())->allows('escalate', $locked)) {
                throw new AuthorizationException('Kasus tidak dapat diekskalasi pada status ini.');
            }

            // paralegal_id preserves the paralegal's identity after expert_id moves to the lawyer.
            $locked->update([
                'status' => 'escalated',
                'paralegal_id' => $locked->expert_id,
                'expert_id' => $lawyer->id,
                'assigned_at' => now(),
            ]);

            return $locked->refresh();
        });

        // Kirim notifikasi ke Lawyer
        $lawyer->notify(new CaseStatusUpdated($case, "Kasus #{$case->case_number} telah diekskalasi kepada Anda oleh paralegal ".$request->user()->name));

        // Kirim notifikasi ke Klien
        $case->load('client');
        if ($case->client) {
            $case->client->notify(new CaseStatusUpdated($case, 'Kasus Anda telah diekskalasi ke Advokat spesialis '.$lawyer->name.' untuk penanganan lebih lanjut.'));
        }

        return response()->json([
            'success' => true,
            'message' => 'Kasus berhasil diekskalasi ke Advokat.',
            'data' => new LegalCaseResource($case->load(['expert.expertProfile', 'client'])),
        ]);
    }

    /**
     * Daftarkan kasus baru atas nama warga desa (Client on behalf / COD).
     *
     * POST /api/paralegal/cases
     */
    public function storeCase(StoreCaseByAgentRequest $request): JsonResponse
    {
        $paralegal = $request->user();

        // 1. Map Category
        $mappedCategory = $this->mapCategory($request->input('category'));

        try {
            return DB::transaction(function () use ($request, $paralegal, $mappedCategory) {

                // 2. Find or create Client (Shadow Account) using client_phone
                $phone = trim($request->input('client_phone'));
                $client = User::where('phone', $phone)->first();

                if (! $client) {
                    // Generate a random email that doesn't conflict
                    $email = 'shadow_'.$phone.'_'.Str::random(5).'@rci-app.id';

                    $client = User::create([
                        'name' => $request->input('client_name'),
                        'phone' => $phone,
                        'email' => $email,
                        'role' => 'client',
                        'password' => bcrypt(Str::random(16)),
                    ]);
                    // Set protected fields explicitly (not mass-assignable for security)
                    $client->forceFill(['is_verified' => true, 'is_active' => true])->save();
                } else {
                    // Consent Gap Protection: Block real accounts from being registered silently
                    if (! Str::startsWith($client->email, 'shadow_')) {
                        throw new \RuntimeException('Nomor HP ini sudah terdaftar sebagai akun riil. Warga harus mendaftar dari aplikasinya sendiri.');
                    }
                }

                // 3. Create Case
                $case = LegalCase::create([
                    'case_number' => LegalCase::generateCaseNumber(),
                    'client_id' => $client->id,
                    'expert_id' => $paralegal->id,
                    'title' => $request->input('title'),
                    'description' => $request->input('description'),
                    'category' => $mappedCategory,
                    'status' => 'submitted', // awal submitted, akan menjadi active saat funds di-lock
                    'submitted_at' => now(),
                    'assigned_at' => now(),
                ]);

                // Bypass cast to boolean
                LegalCase::where('id', $case->id)->update([
                    'is_marketplace' => DB::raw('false'),
                ]);
                $case->refresh();

                // 4. Lock funds in escrow from the PARALEGAL's wallet
                $amount = (float) $request->input('amount');
                $this->escrowService->lockFundsForCase(
                    $case,
                    $amount,
                    $paralegal,
                    EscrowService::PURPOSE_PARALEGAL_SERVICE,
                    $paralegal,
                );

                // COD cases are funded and assigned in one step.
                $case->update(['status' => 'active']);

                return response()->json([
                    'success' => true,
                    'message' => 'Kasus warga desa berhasil didaftarkan dan diaktifkan via COD.',
                    'data' => [
                        'case' => new LegalCaseResource($case->load(['client', 'documents'])),
                        'client' => new UserResource($client),
                    ],
                ], 201);
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'An unexpected error occurred.',
                'data' => null,
            ], 500);
        }
    }

    /**
     * Map Indonesian category names from frontend to English enum values in DB.
     */
    private function mapCategory(string $category): string
    {
        $map = [
            'hukum pidana' => 'criminal',
            'pidana' => 'criminal',
            'criminal' => 'criminal',
            'hukum perdata' => 'general',
            'perdata' => 'general',
            'hukum keluarga' => 'family',
            'keluarga' => 'family',
            'family' => 'family',
            'hukum perusahaan' => 'corporate',
            'perusahaan' => 'corporate',
            'korporasi' => 'corporate',
            'corporate' => 'corporate',
            'hukum properti' => 'property',
            'properti' => 'property',
            'property' => 'property',
            'hukum ketenagakerjaan' => 'labor',
            'ketenagakerjaan' => 'labor',
            'labor' => 'labor',
            'hukum imigrasi' => 'immigration',
            'imigrasi' => 'immigration',
            'immigration' => 'immigration',
            'hukum kekayaan intelektual' => 'intellectual_property',
            'kekayaan intelektual' => 'intellectual_property',
            'intellectual_property' => 'intellectual_property',
            'hukum pajak' => 'tax',
            'pajak' => 'tax',
            'tax' => 'tax',
            'umum' => 'general',
            'general' => 'general',
        ];

        return $map[strtolower(trim($category))] ?? 'general';
    }
}
