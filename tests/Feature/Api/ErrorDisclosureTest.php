<?php

namespace Tests\Feature\Api;

use App\Models\ExpertProfile;
use App\Models\LegalCase;
use App\Models\User;
use App\Models\Wallet;
use App\Services\EscrowService;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorDisclosureTest extends TestCase
{
    use RefreshDatabase;

    private const INTERNAL_MARKER = 'INTERNAL_DETAIL_23000_wallet_transactions';

    public function test_case_store_does_not_expose_exception_details(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        Wallet::create(['user_id' => $client->id, 'balance' => 500000]);

        $this->mock(EscrowService::class, function ($mock) {
            $mock->shouldReceive('lockFundsForCase')
                ->once()
                ->andThrow(new QueryException(
                    'sqlite',
                    'insert into "wallet_transactions" (reference) values (?)',
                    [self::INTERNAL_MARKER],
                    new \Exception(self::INTERNAL_MARKER)
                ));
        });

        $response = $this->actingAs($client)->postJson('/api/v1/cases', [
            'title'       => 'Sengketa tanah warisan',
            'description' => 'Deskripsi kasus untuk pengujian kebocoran pesan error.',
            'category'    => 'property',
        ]);

        $response->assertStatus(500);
        $response->assertJsonPath('success', false);
        $response->assertJsonStructure(['success', 'message']);
        $this->assertIsString($response->json('message'));
        $this->assertStringNotContainsString(self::INTERNAL_MARKER, $response->getContent());
    }

    public function test_marketplace_apply_does_not_expose_exception_details(): void
    {
        $paralegal = User::factory()->create(['role' => 'paralegal']);
        ExpertProfile::create([
            'user_id'             => $paralegal->id,
            'license_number'      => 'P-90001',
            'experience_years'    => 3,
            'verification_status' => 'approved',
            'is_verified'         => true,
        ]);

        $case = LegalCase::factory()->create([
            'expert_id'      => null,
            'status'         => 'submitted',
            'is_marketplace' => true,
        ]);

        $this->mock(Dispatcher::class, function ($mock) {
            $mock->shouldReceive('send')
                ->once()
                ->andThrow(new \RuntimeException(self::INTERNAL_MARKER));
        });

        $response = $this->actingAs($paralegal)
            ->postJson("/api/v1/paralegal/marketplace/{$case->id}/apply");

        $response->assertStatus(500);
        $response->assertJsonPath('success', false);
        $response->assertJsonStructure(['success', 'message']);
        $this->assertIsString($response->json('message'));
        $this->assertStringNotContainsString(self::INTERNAL_MARKER, $response->getContent());
    }
}
