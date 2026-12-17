<?php

namespace Tests\Feature\Api;

use App\Models\CaseDocument;
use App\Models\ExpertProfile;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CaseDocumentDownloadTest extends TestCase
{
    use RefreshDatabase;

    private function makeVerifiedExpert(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        ExpertProfile::create([
            'user_id' => $user->id,
            'license_number' => strtoupper($role) . '-' . $user->id,
            'verification_status' => 'approved',
            'is_verified' => true,
        ]);

        return $user;
    }

    public function test_client_and_assigned_paralegal_can_preview_and_download_case_document(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $client = User::factory()->create(['role' => 'client', 'email_verified_at' => now(), 'is_active' => true]);
        $paralegal = $this->makeVerifiedExpert('paralegal');

        $case = LegalCase::create([
            'case_number' => 'RCI-DOC-001',
            'client_id' => $client->id,
            'expert_id' => $paralegal->id,
            'title' => 'Sengketa Kontrak',
            'description' => 'Kronologi singkat.',
            'category' => 'general',
            'status' => 'in_progress',
        ]);

        $path = "cases/{$case->id}/bukti.pdf";
        Storage::disk('local')->put($path, '%PDF-1.4 sample content');

        $doc = CaseDocument::create([
            'case_id' => $case->id,
            'uploaded_by' => $client->id,
            'file_name' => 'bukti.pdf',
            'file_path' => $path,
            'file_type' => 'application/pdf',
            'file_size' => 23,
            'document_type' => 'evidence',
        ]);

        // Assigned paralegal previews inline
        $paralegalRes = $this->actingAs($paralegal, 'sanctum')
            ->get("/api/v1/expert/cases/{$case->id}/documents/{$doc->id}?inline=1");

        $paralegalRes->assertOk();
        $this->assertStringContainsString('inline', (string) $paralegalRes->headers->get('content-disposition'));

        // Client downloads attachment
        $clientRes = $this->actingAs($client, 'sanctum')
            ->get("/api/v1/cases/{$case->id}/documents/{$doc->id}");

        $clientRes->assertOk();
        $this->assertStringContainsString('attachment', (string) $clientRes->headers->get('content-disposition'));
    }

    public function test_unauthorized_users_and_cross_case_idor_are_blocked(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $clientA = User::factory()->create(['role' => 'client', 'email_verified_at' => now(), 'is_active' => true]);
        $clientB = User::factory()->create(['role' => 'client', 'email_verified_at' => now(), 'is_active' => true]);
        $assignedParalegal = $this->makeVerifiedExpert('paralegal');
        $otherParalegal = $this->makeVerifiedExpert('paralegal');

        $caseA = LegalCase::create([
            'case_number' => 'RCI-DOC-A',
            'client_id' => $clientA->id,
            'expert_id' => $assignedParalegal->id,
            'title' => 'Kasus A',
            'description' => 'Deskripsi A',
            'category' => 'general',
            'status' => 'in_progress',
        ]);

        $caseB = LegalCase::create([
            'case_number' => 'RCI-DOC-B',
            'client_id' => $clientB->id,
            'expert_id' => $otherParalegal->id,
            'title' => 'Kasus B',
            'description' => 'Deskripsi B',
            'category' => 'general',
            'status' => 'in_progress',
        ]);

        $path = "cases/{$caseA->id}/rahasia.jpg";
        Storage::disk('local')->put($path, 'fake-jpeg-bytes');

        $docA = CaseDocument::create([
            'case_id' => $caseA->id,
            'uploaded_by' => $clientA->id,
            'file_name' => 'rahasia.jpg',
            'file_path' => $path,
            'file_type' => 'image/jpeg',
            'file_size' => 15,
            'document_type' => 'evidence',
        ]);

        // Unassigned paralegal cannot access case A's document
        $this->actingAs($otherParalegal, 'sanctum')
            ->getJson("/api/v1/expert/cases/{$caseA->id}/documents/{$docA->id}")
            ->assertForbidden();

        // Other client cannot access case A's document
        $this->actingAs($clientB, 'sanctum')
            ->getJson("/api/v1/cases/{$caseA->id}/documents/{$docA->id}")
            ->assertForbidden();

        // Client B cannot access doc A through case B's URL (IDOR check)
        $this->actingAs($clientB, 'sanctum')
            ->getJson("/api/v1/cases/{$caseB->id}/documents/{$docA->id}")
            ->assertNotFound();
    }
}
