<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CaseResource\Pages\EditCase;
use App\Models\AuditEvent;
use App\Models\LegalCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\DisputeService;
use App\Services\EscrowService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class DisputeResolutionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $client;

    private User $paralegal;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $this->client = User::factory()->create(['role' => 'client', 'email_verified_at' => now()]);
        $this->paralegal = User::factory()->create(['role' => 'paralegal', 'email_verified_at' => now()]);

        Wallet::create(['user_id' => $this->admin->id, 'balance' => 0]);
        Wallet::create(['user_id' => $this->client->id, 'balance' => 400000]);
        Wallet::create(['user_id' => $this->paralegal->id, 'balance' => 0]);
    }

    private function disputedCaseWithEscrow(string $status = 'dispute'): LegalCase
    {
        $case = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $this->client->id,
            'expert_id' => $this->paralegal->id,
            'title' => 'Kasus sengketa',
            'description' => 'Deskripsi.',
            'category' => 'general',
            'status' => $status,
            'submitted_at' => now(),
        ]);

        app(EscrowService::class)->lockFundsForCase(
            $case,
            100000,
            null,
            EscrowService::PURPOSE_PARALEGAL_SERVICE,
            $this->paralegal,
        );

        return $case;
    }

    private function balance(User $user): string
    {
        return (string) Wallet::where('user_id', $user->id)->value('balance');
    }

    public function test_release_pays_expert_minus_commission_and_audits(): void
    {
        $case = $this->disputedCaseWithEscrow();

        $resolved = app(DisputeService::class)->resolve(
            $case,
            $this->admin,
            DisputeService::RESOLUTION_RELEASE,
            'Hasil kerja sesuai kesepakatan.',
        );

        $this->assertSame('completed', $resolved->status);
        $this->assertEquals(80000, $this->balance($this->paralegal));
        $this->assertEquals(20000, $this->balance($this->admin));
        $this->assertEquals(300000, $this->balance($this->client));
        $this->assertSame(0, WalletTransaction::where('type', 'escrow_hold')->where('status', 'pending')->count());

        $audit = AuditEvent::where('action', 'dispute.resolved')->firstOrFail();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame(DisputeService::RESOLUTION_RELEASE, $audit->reason_code);
        $this->assertSame('Hasil kerja sesuai kesepakatan.', $audit->after['admin_note']);
    }

    public function test_refund_returns_funds_to_client_and_cancels(): void
    {
        $case = $this->disputedCaseWithEscrow();

        $resolved = app(DisputeService::class)->resolve(
            $case,
            $this->admin,
            DisputeService::RESOLUTION_REFUND,
            'Hasil tidak sesuai.',
        );

        $this->assertSame('cancelled', $resolved->status);
        $this->assertEquals(400000, $this->balance($this->client));
        $this->assertEquals(0, $this->balance($this->paralegal));
        $this->assertEquals(0, $this->balance($this->admin));
        $this->assertSame(1, AuditEvent::where('action', 'dispute.resolved')->count());
    }

    public function test_only_disputed_cases_can_be_resolved(): void
    {
        $case = $this->disputedCaseWithEscrow('awaiting_confirmation');

        $this->expectException(\RuntimeException::class);

        try {
            app(DisputeService::class)->resolve($case, $this->admin, DisputeService::RESOLUTION_RELEASE, 'x');
        } finally {
            $this->assertEquals(300000, $this->balance($this->client));
            $this->assertEquals(0, $this->balance($this->paralegal));
            $this->assertSame(0, AuditEvent::where('action', 'dispute.resolved')->count());
        }
    }

    public function test_resolving_twice_does_not_pay_twice(): void
    {
        $case = $this->disputedCaseWithEscrow();
        $service = app(DisputeService::class);

        $service->resolve($case, $this->admin, DisputeService::RESOLUTION_RELEASE, 'Pertama.');

        try {
            $service->resolve($case, $this->admin, DisputeService::RESOLUTION_RELEASE, 'Kedua.');
            $this->fail('Penyelesaian kedua seharusnya ditolak.');
        } catch (\RuntimeException) {
        }

        $this->assertEquals(80000, $this->balance($this->paralegal));
    }

    public function test_failed_payout_keeps_case_in_dispute(): void
    {
        $case = $this->disputedCaseWithEscrow();
        $this->admin->delete();

        try {
            app(DisputeService::class)->resolve(
                $case,
                $this->client,
                DisputeService::RESOLUTION_RELEASE,
                'Platform wallet hilang.',
            );
            $this->fail('Pencairan seharusnya gagal tanpa akun admin.');
        } catch (\RuntimeException) {
        }

        $this->assertSame('dispute', $case->fresh()->status);
        $this->assertEquals(0, $this->balance($this->paralegal));
        $this->assertSame(0, AuditEvent::where('action', 'dispute.resolved')->count());
    }

    public function test_admin_resolves_dispute_from_edit_page(): void
    {
        $case = $this->disputedCaseWithEscrow();

        $this->actingAs($this->admin, 'web');

        Livewire::test(EditCase::class, ['record' => $case->getKey()])
            ->assertActionVisible('resolveDispute')
            ->callAction('resolveDispute', [
                'resolution' => DisputeService::RESOLUTION_RELEASE,
                'note' => 'Bukti kerja valid.',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('completed', $case->fresh()->status);
        $this->assertEquals(80000, $this->balance($this->paralegal));
    }

    public function test_action_is_hidden_when_case_is_not_in_dispute(): void
    {
        $case = $this->disputedCaseWithEscrow('in_progress');

        $this->actingAs($this->admin, 'web');

        Livewire::test(EditCase::class, ['record' => $case->getKey()])
            ->assertActionHidden('resolveDispute');
    }

    public function test_status_dropdown_is_locked_while_case_is_in_dispute(): void
    {
        $case = $this->disputedCaseWithEscrow('dispute');

        $this->actingAs($this->admin, 'web');

        Livewire::test(EditCase::class, ['record' => $case->getKey()])
            ->assertFormFieldIsDisabled('status')
            ->fillForm([
                'title' => 'Judul diperbarui',
                'status' => 'completed',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $case->refresh();
        $this->assertSame('dispute', $case->status);
        $this->assertSame('Judul diperbarui', $case->title);
        $this->assertSame(0, AuditEvent::where('action', 'case.status_changed')->count());
    }

    public function test_admin_status_change_on_non_disputed_case_is_audited(): void
    {
        $case = $this->disputedCaseWithEscrow('in_progress');

        $this->actingAs($this->admin, 'web');

        Livewire::test(EditCase::class, ['record' => $case->getKey()])
            ->fillForm(['status' => 'reviewing'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('reviewing', $case->fresh()->status);

        $audit = AuditEvent::where('action', 'case.status_changed')->firstOrFail();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame('in_progress', $audit->before['status']);
        $this->assertSame('reviewing', $audit->after['status']);
    }
}
