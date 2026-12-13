<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\ManualTopupResource\Pages\ListManualTopups;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ManualTopupAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $this->client = User::factory()->create(['role' => 'client', 'email_verified_at' => now()]);
        Wallet::create(['user_id' => $this->client->id, 'balance' => 0]);
    }

    private function manualTopup(array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'user_id' => $this->client->id,
            'payment_type' => 'topup',
            'amount' => '50000.00',
            'currency' => 'IDR',
            'status' => 'pending_proof',
            'payment_method' => 'manual_transfer',
            'bank_name' => 'BCA',
            'sender_name' => 'Budi',
            'proof_path' => 'manual-proofs/1/proof.jpg',
        ], $overrides));
    }

    public function test_admin_can_approve_manual_topup_with_proof(): void
    {
        $payment = $this->manualTopup();

        $this->actingAs($this->admin, 'web');

        Livewire::test(ListManualTopups::class)
            ->callTableAction('approve', $payment)
            ->assertHasNoTableActionErrors();

        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertEquals(50000, Wallet::where('user_id', $this->client->id)->value('balance'));
    }

    public function test_admin_cannot_approve_manual_topup_without_proof(): void
    {
        $payment = $this->manualTopup(['proof_path' => null]);

        $this->actingAs($this->admin, 'web');

        Livewire::test(ListManualTopups::class)
            ->callTableAction('approve', $payment);

        $this->assertSame('pending_proof', $payment->fresh()->status);
        $this->assertEquals(0, Wallet::where('user_id', $this->client->id)->value('balance'));
    }

    public function test_reject_does_not_overwrite_already_completed_topup(): void
    {
        $payment = $this->manualTopup();

        $this->actingAs($this->admin, 'web');

        $component = Livewire::test(ListManualTopups::class)
            ->mountTableAction('reject', $payment);

        // Simulate another admin approving while the reject modal is open.
        $payment->update(['status' => 'completed', 'paid_at' => now()]);

        $component
            ->setTableActionData(['rejection_reason' => 'Terlambat'])
            ->callMountedTableAction();

        $payment->refresh();
        $this->assertSame('completed', $payment->status);
        $this->assertNull($payment->rejection_reason);
    }

    public function test_failed_proof_upload_rolls_back_payment_record(): void
    {
        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturnSelf();
        Storage::shouldReceive('put')
            ->once()
            ->andReturn(false);

        $this->actingAs($this->client)
            ->postJson('/api/v1/rci/topup/manual', [
                'amount' => 50000,
                'bank_name' => 'BCA',
                'sender_name' => 'Budi',
                'proof' => UploadedFile::fake()->image('bukti.jpg'),
            ])
            ->assertStatus(500);

        $this->assertDatabaseCount('payments', 0);
    }
}
