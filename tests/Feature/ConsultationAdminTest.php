<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\ConsultationResource;
use App\Models\ChatMessage;
use App\Models\ExpertProfile;
use App\Models\Feedback;
use App\Models\LegalCase;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ConsultationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsultationAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_admin_can_inspect_lifecycle_assignments_honorarium_and_audit(): void
    {
        $admin = $this->admin();
        $client = $this->clientWithMembership();
        $paralegal = $this->paralegal();
        $case = $this->createConsultation($client);
        $this->acceptAs($paralegal, $case);
        $this->startConsultation($client, $case);

        ChatMessage::create([
            'case_id' => $case->id,
            'sender_id' => $client->id,
            'message' => 'RAHASIA_CHAT_JANGAN_TAMPIL',
            'attachments' => [],
        ]);

        $this->actingAs($admin, 'web');

        $this->get('/admin/consultations')
            ->assertOk()
            ->assertSee($case->public_ref)
            ->assertDontSee('RAHASIA_CHAT_JANGAN_TAMPIL');

        $this->actingAs($admin, 'web')
            ->get('/admin/consultations/'.$case->id)
            ->assertOk()
            ->assertSee($case->public_ref)
            ->assertSee(LegalCase::CONSULTATION_IN_PROGRESS)
            ->assertSee($client->name)
            ->assertSee($paralegal->name)
            ->assertSee('pending_amount')
            ->assertSee('consultation.assigned')
            ->assertSee('consultation.started')
            ->assertDontSee('RAHASIA_CHAT_JANGAN_TAMPIL')
            ->assertDontSee($client->email)
            ->assertDontSee($client->phone);
    }

    public function test_admin_can_see_release_and_cancellation_reasons(): void
    {
        $admin = $this->admin();
        $client = $this->clientWithMembership();
        $first = $this->paralegal();
        $second = $this->paralegal();
        $case = $this->createConsultation($client);

        $this->acceptAs($first, $case);
        $this->actingAs($first)
            ->postJson("/api/v1/paralegal/consultations/{$case->public_ref}/release", ['reason' => 'unavailable'])
            ->assertOk();
        $this->acceptAs($second, $case);

        $cancelled = $this->createConsultation($client);
        $this->actingAs($client)
            ->postJson("/api/v1/rci/consultations/{$cancelled->public_ref}/cancel")
            ->assertOk();

        $this->actingAs($admin, 'web')
            ->get('/admin/consultations/'.$case->id)
            ->assertOk()
            ->assertSee('unavailable')
            ->assertSee($first->name)
            ->assertSee($second->name)
            ->assertSee('void');

        $this->actingAs($admin, 'web')
            ->get('/admin/consultations/'.$cancelled->id)
            ->assertOk()
            ->assertSee(LegalCase::CONSULTATION_CANCELLED)
            ->assertSee('client_cancelled');
    }

    public function test_non_admin_and_inactive_admin_cannot_access_the_resource(): void
    {
        $case = $this->createConsultation($this->clientWithMembership());

        foreach ([
            User::factory()->create(['role' => 'client']),
            $this->paralegal(),
            User::factory()->create(['role' => 'lawyer']),
            User::factory()->create(['role' => 'admin', 'is_active' => false]),
        ] as $user) {
            $this->actingAs($user, 'web')
                ->get('/admin/consultations')
                ->assertForbidden();

            $this->actingAs($user, 'web')
                ->get('/admin/consultations/'.$case->id)
                ->assertForbidden();
        }
    }

    public function test_resource_excludes_paid_cases(): void
    {
        $admin = $this->admin();
        $client = $this->clientWithMembership();
        $lawyer = $this->lawyer();

        $paid = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'expert_id' => $lawyer->id,
            'title' => 'KASUS_BERBAYAR_TIDAK_TAMPIL',
            'description' => 'Deskripsi kasus berbayar.',
            'category' => 'general',
            'status' => 'in_progress',
        ]);

        $this->actingAs($admin, 'web')
            ->get('/admin/consultations')
            ->assertOk()
            ->assertDontSee('KASUS_BERBAYAR_TIDAK_TAMPIL');

        $this->actingAs($admin, 'web')
            ->get('/admin/consultations/'.$paid->id)
            ->assertNotFound();
    }

    public function test_consultation_resource_is_read_only_and_other_admin_resources_still_work(): void
    {
        $admin = $this->admin();
        $case = $this->createConsultation($this->clientWithMembership());
        $this->actingAs($admin, 'web');

        $this->assertTrue(ConsultationResource::canViewAny());
        $this->assertFalse(ConsultationResource::canCreate());
        $this->assertFalse(ConsultationResource::canEdit($case));
        $this->assertFalse(ConsultationResource::canDelete($case));
        $this->assertFalse(ConsultationResource::canDeleteAny());

        $this->actingAs($admin, 'web')
            ->get('/admin/consultations/create')
            ->assertNotFound();

        $this->actingAs($admin, 'web')
            ->get('/admin/consultations/'.$case->id.'/edit')
            ->assertNotFound();

        Feedback::create([
            'category' => 'saran',
            'message' => 'Masukan untuk pengujian regresi admin.',
        ]);

        $this->actingAs($admin, 'web')
            ->get('/admin/kritik-saran')
            ->assertOk();
    }

    // ─── Helpers ────────────────────────────────────────────────

    private function admin(): User
    {
        return User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    private function paralegal(): User
    {
        return $this->expertWithRole('paralegal');
    }

    private function lawyer(): User
    {
        return $this->expertWithRole('lawyer');
    }

    private function expertWithRole(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
        ]);

        ExpertProfile::create([
            'user_id' => $user->id,
            'license_number' => 'PL-'.strtoupper(bin2hex(random_bytes(3))),
            'experience_years' => 3,
            'verification_status' => 'approved',
            'is_verified' => true,
        ]);

        return $user;
    }

    private function clientWithMembership(): User
    {
        $user = User::factory()->create([
            'role' => 'client',
            'email_verified_at' => now(),
            'phone' => '081234567890',
        ]);

        Subscription::create([
            'user_id' => $user->id,
            'plan_name' => 'pro',
            'price' => '20000.00',
            'currency' => 'IDR',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
        ]);

        return $user;
    }

    private function createConsultation(User $client): LegalCase
    {
        return app(ConsultationService::class)->create($client, [
            'title' => 'Konsultasi admin',
            'description' => 'Deskripsi konsultasi.',
            'category' => 'general',
        ]);
    }

    private function acceptAs(User $paralegal, LegalCase $case): void
    {
        $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/consultations/queue/{$case->public_ref}/accept")
            ->assertOk();
    }

    private function startConsultation(User $client, LegalCase $case): void
    {
        $this->actingAs($client)
            ->postJson("/api/v1/cases/{$case->id}/messages", ['message' => 'Mulai konsultasi'])
            ->assertCreated();
    }
}
