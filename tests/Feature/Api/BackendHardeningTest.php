<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Filament\Pages\AdminWallet;
use App\Http\Middleware\EnsureExpertVerified;
use App\Models\ExpertProfile;
use App\Models\LegalCase;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class BackendHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_ensure_expert_verified_blocks_any_non_approved_status(): void
    {
        $user = User::factory()->create(['role' => 'paralegal']);
        $profile = new ExpertProfile([
            'user_id' => $user->id,
            'verification_status' => 'suspended',
        ]);
        $user->setRelation('expertProfile', $profile);

        $request = Request::create('/api/v1/paralegal/cases', 'GET');
        $request->setUserResolver(fn (): User => $user);

        $response = (new EnsureExpertVerified)->handle($request, fn (): Response => response()->json(['ok' => true]));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_google_callback_matches_existing_email_case_insensitively(): void
    {
        $existing = User::factory()->create([
            'email' => 'Budi@Example.com',
            'role' => 'client',
            'is_active' => true,
        ]);

        $socialiteUser = Mockery::mock(SocialiteUser::class);
        $socialiteUser->shouldReceive('getEmail')->andReturn('budi@example.com');
        $socialiteUser->shouldReceive('getId')->andReturn('google-123');
        $socialiteUser->shouldReceive('getAvatar')->andReturn('https://example.com/avatar.png');
        $socialiteUser->shouldReceive('getName')->andReturn('Budi');

        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->once()->andReturnSelf();
        $driver->shouldReceive('user')->once()->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($driver);

        $response = $this->get('/api/v1/auth/google/callback');

        $response->assertRedirect();
        $this->assertStringContainsString('#token=', (string) $response->headers->get('Location'));
        $this->assertSame(1, User::count());
        $this->assertSame('google-123', $existing->fresh()->google_id);
    }

    public function test_client_cases_index_excludes_consultations(): void
    {
        $client = User::factory()->create([
            'role' => 'client',
            'email_verified_at' => now(),
        ]);

        $paidCase = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => 'Kasus berbayar',
            'description' => 'Deskripsi kasus.',
            'category' => 'general',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        $consultation = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => 'Konsultasi membership',
            'description' => 'Deskripsi konsultasi.',
            'category' => 'general',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $consultation->forceFill([
            'consultation_status' => LegalCase::CONSULTATION_QUEUED,
        ])->save();

        $this->actingAs($client)
            ->getJson('/api/v1/cases')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $paidCase->id);
    }

    public function test_admin_wallet_reads_first_admin_ordered_by_id(): void
    {
        $firstAdmin = User::factory()->create(['role' => 'admin']);
        $secondAdmin = User::factory()->create(['role' => 'admin']);

        Wallet::create(['user_id' => $firstAdmin->id, 'balance' => '125000.00']);
        Wallet::create(['user_id' => $secondAdmin->id, 'balance' => '999000.00']);

        $page = new AdminWallet;
        $page->mount();

        $this->assertEquals(125000, (float) $page->balance);
    }
}
