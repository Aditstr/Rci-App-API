<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CaseDocumentResource;
use App\Http\Requests\UploadDocumentRequest;
use App\Models\CaseDocument;
use App\Models\LegalCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CaseDocumentController extends Controller
{
    private const INLINE_SAFE_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    /**
     * Stream or download a private case document for authorized participants.
     *
     * GET /api/v1/cases/{case_id}/documents/{document_id}
     * GET /api/v1/expert/cases/{case_id}/documents/{document_id}
     */
    public function show(Request $request, $case_id, $document_id): StreamedResponse
    {
        $case = LegalCase::findOrFail($case_id);

        if ($case->consultation_status !== null) {
            abort(404);
        }

        if (! $request->user()?->isAdmin()) {
            Gate::authorize('view', $case);
        }

        $document = CaseDocument::where('case_id', $case->id)->findOrFail($document_id);

        $diskName = config('filesystems.default', 'local');
        if (! Storage::disk($diskName)->exists($document->file_path)) {
            if (Storage::disk('local')->exists($document->file_path)) {
                $diskName = 'local';
            } else {
                abort(404, 'File dokumen tidak ditemukan di penyimpanan.');
            }
        }

        $mime = $document->file_type ?: (Storage::disk($diskName)->mimeType($document->file_path) ?: 'application/octet-stream');
        $allowInline = $request->boolean('inline') && in_array(strtolower($mime), self::INLINE_SAFE_MIMES, true);

        if ($allowInline) {
            return Storage::disk($diskName)->response($document->file_path, $document->file_name, [
                'Content-Type' => $mime,
                'X-Content-Type-Options' => 'nosniff',
            ], 'inline');
        }

        return Storage::disk($diskName)->download($document->file_path, $document->file_name, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
    /**
     * Upload a document for a specific case.
     * 
     * POST /api/cases/{case_id}/documents
     */
    public function store(UploadDocumentRequest $request, $case_id): JsonResponse
    {
        $user = $request->user();
        
        $case = LegalCase::findOrFail($case_id);
        
        Gate::authorize('uploadDocument', $case);

        $file = $request->file('file');
        
        // Generate a unique filename: case_id/timestamp_originalName
        $originalName = $file->getClientOriginalName();
        $safeName     = preg_replace('/[^A-Za-z0-9\-\_\.]/', '_', $originalName);
        $fileName     = time() . '_' . $safeName;
        
        // Store on the configured private default disk. Production can use
        // private S3-compatible storage instead of Render's ephemeral disk.
        $path = $file->storeAs("cases/{$case->id}", $fileName);

        // Save to database
        $document = CaseDocument::create([
            'case_id'       => $case->id,
            'uploaded_by'   => $user->id,
            'file_name'     => $originalName,
            'file_path'     => $path,
            'file_type'     => $file->getMimeType() ?? 'application/octet-stream',
            'file_size'     => $file->getSize(),
            'document_type' => $request->input('document_type', 'other'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Dokumen berhasil diunggah.',
            'data'    => new CaseDocumentResource($document)
        ], 201);
    }
}
