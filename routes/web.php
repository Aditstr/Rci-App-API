<?php

use Illuminate\Support\Facades\Route;
use App\Models\ExpertProfile;
use Illuminate\Support\Facades\Storage;

// ─── Public Documentation ──────────────────────────────
Route::get('/api-docs', fn() => view('api-docs'));
Route::get('/swagger.yaml', function () {
    return response()->file(public_path('swagger.yaml'));
});

// ─── Google OAuth Hash Callback (Vue SPA) ─────────────
Route::get('/auth/google/callback', fn() => view('app'));

// ─── Vue 3 SPA Primary Routes ─────────────────────────
Route::get('/', fn() => view('app'));
Route::get('/kritik-saran', fn() => view('app'))->name('feedback');
Route::get('/login', fn() => view('app'));
Route::get('/register', fn() => view('app'));
Route::get('/client/{any?}', fn() => view('app'))->where('any', '.*');

// ─── Payment Result Pages (Xendit Redirect) ───────────
Route::get('/payment/success', fn() => view('payment.success'));
Route::get('/payment/failed',  fn() => view('payment.failed'));

// ─── Paralegal Workspace (Vue SPA) ───────────────────
Route::get('/paralegal/{any?}', fn() => view('app'))->where('any', '.*');

// ─── Lawyer Workspace (Vue SPA) ──────────────────────
Route::get('/lawyer/{any?}', fn() => view('app'))->where('any', '.*');

// ── Manual Proof Download (admin or owner) ──────────────────
Route::get('/manual-proof/{payment}/download', function (\App\Models\Payment $payment) {
    $user = auth()->user();
    $isOwner = $user && (int) $payment->user_id === (int) $user->id;
    if (! $user || (! $user->isAdmin() && ! $isOwner)) {
        abort(403);
    }
    $path = $payment->proof_path;
    if (! $path) abort(404, 'Bukti tidak ditemukan');
    $disk = Storage::disk()->exists($path) ? Storage::disk() : Storage::disk('s3');
    if (! $disk->exists($path)) abort(404, 'Bukti tidak ditemukan');
    return $disk->download($path);
})->middleware(['web', 'auth'])->name('manual-proof.download');

// ── Admin: Download Expert Documents ────────────────────────
Route::get('/admin/expert/{profile}/document/{type}', function (ExpertProfile $profile, string $type) {
    // Security: Only admins can download expert documents (KTP, ijazah, etc.)
    if (! auth()->user() || ! auth()->user()->isAdmin()) {
        abort(403, 'Akses ditolak. Hanya admin yang dapat mengunduh dokumen ini.');
    }

    $allowedTypes = ['ktp', 'ijazah', 'license', 'selfie', 'cv'];
    if (! in_array($type, $allowedTypes, true)) {
        abort(404, 'Tipe dokumen tidak valid.');
    }

    $pathMap = [
        'ktp'     => $profile->ktp_path,
        'ijazah'  => $profile->ijazah_path,
        'license' => $profile->license_card_path,
        'selfie'  => $profile->selfie_path,
        'cv'      => $profile->cv_path,
    ];

    $path = $pathMap[$type] ?? null;

    if (! $path || ! Storage::disk()->exists($path)) {
        abort(404, 'Dokumen tidak ditemukan.');
    }

    return Storage::disk()->download($path);
})->middleware(['web', 'auth'])->name('expert.document.download');

// ─── Public Avatar Fallback (works even without storage:link) ─
Route::get('/storage/avatars/{userId}/{filename}', function (string $userId, string $filename) {
    $path = "avatars/{$userId}/{$filename}";

    if (! Storage::disk('public')->exists($path)) {
        abort(404);
    }

    return Storage::disk('public')->response($path, null, [
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->whereNumber('userId')->where('filename', '[A-Za-z0-9._-]+');

// ─── SPA Catch-All Fallback ───────────────────────────
Route::get('/{any}', fn() => view('app'))->where('any', '^(?!api|admin|swagger|api-docs|storage).*$');
