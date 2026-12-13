<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ExpertProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExpertVerificationUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake();
    }

    private function createExpert(string $role, string $status = 'pending', ?string $existingPath = null): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $profile = ExpertProfile::create([
            'user_id' => $user->id,
            'license_number' => 'PENDING-'.$user->id,
            'license_card_path' => $existingPath,
        ]);
        $profile->forceFill(['verification_status' => $status])->save();

        return $user;
    }

    public function test_paralegal_can_upload_membership_card_image_without_ktp_or_ijazah(): void
    {
        $paralegal = $this->createExpert('paralegal');

        $this->actingAs($paralegal)
            ->post('/api/v1/auth/resubmit-documents', [
                'license_card' => UploadedFile::fake()->image('kartu-anggota.png'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_documents', true)
            ->assertJsonMissingPath('data.license_card_path');

        $profile = $paralegal->expertProfile->fresh();
        $this->assertNotNull($profile->license_card_path);
        $this->assertNull($profile->ktp_path);
        $this->assertNull($profile->ijazah_path);
        $this->assertTrue(Storage::disk()->exists($profile->license_card_path));
    }

    public function test_lawyer_can_upload_bas_pdf_only(): void
    {
        $lawyer = $this->createExpert('lawyer');

        $this->actingAs($lawyer)
            ->post('/api/v1/auth/resubmit-documents', [
                'license_card' => UploadedFile::fake()->create('bas.pdf', 100, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_documents', true);

        $profile = $lawyer->expertProfile->fresh();
        $this->assertNotNull($profile->license_card_path);
        $this->assertTrue(Storage::disk()->exists($profile->license_card_path));
    }

    public function test_invalid_file_extension_is_rejected(): void
    {
        $paralegal = $this->createExpert('paralegal');

        $this->actingAs($paralegal)
            ->post('/api/v1/auth/resubmit-documents', [
                'license_card' => UploadedFile::fake()->create('kartu.exe', 20),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('license_card');
    }

    public function test_rejected_expert_can_reupload_and_old_file_is_deleted(): void
    {
        $oldPath = Storage::disk()->putFile('expert-documents/old', UploadedFile::fake()->image('old.jpg'));
        $paralegal = $this->createExpert('paralegal', 'rejected', $oldPath);

        $this->actingAs($paralegal)
            ->post('/api/v1/auth/resubmit-documents', [
                'license_card' => UploadedFile::fake()->create('kartu-baru.pdf', 50, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'pending');

        $profile = $paralegal->expertProfile->fresh();
        $this->assertNotSame($oldPath, $profile->license_card_path);
        $this->assertFalse(Storage::disk()->exists($oldPath));
        $this->assertTrue(Storage::disk()->exists($profile->license_card_path));
    }
}
