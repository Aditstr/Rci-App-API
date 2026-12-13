<?php

namespace Tests\Feature\Database;

use App\Models\AuditEvent;
use App\Models\CommissionInvoice;
use App\Models\CommissionItem;
use App\Models\ConsultationAssignment;
use App\Models\ConsultationHonorarium;
use App\Models\EscrowReconciliationItem;
use App\Models\ExpertProfile;
use App\Models\HonorariumInvoice;
use App\Models\LegalCase;
use App\Models\PaymentProof;
use App\Models\PaymentRefund;
use App\Models\ServiceEngagement;
use App\Models\ServicePayment;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DirectPaymentSchemaTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $paralegal;
    private LegalCase $case;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = User::factory()->create(['role' => 'client']);
        $this->paralegal = User::factory()->create(['role' => 'paralegal']);

        $this->case = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $this->client->id,
            'expert_id' => $this->paralegal->id,
            'title' => 'Kasus uji skema',
            'description' => 'Deskripsi kasus.',
            'category' => 'general',
            'status' => 'active',
        ]);
    }

    private function engagement(): ServiceEngagement
    {
        return ServiceEngagement::create([
            'case_id' => $this->case->id,
            'professional_id' => $this->paralegal->id,
            'service_type' => 'review',
            'scope' => 'Review dokumen.',
            'amount' => '150000.00',
            'status' => 'approved',
        ]);
    }

    private function payment(ServiceEngagement $engagement): ServicePayment
    {
        return ServicePayment::create([
            'service_engagement_id' => $engagement->id,
            'case_id' => $this->case->id,
            'payer_id' => $this->client->id,
            'payer_name' => $this->client->name,
            'payee_id' => $this->paralegal->id,
            'amount' => '150000.00',
            'payee_bank_name' => 'BCA',
            'payee_account_number' => '1234567890',
            'payee_account_holder' => 'Paralegal Uji',
        ]);
    }

    private function assignment(): ConsultationAssignment
    {
        return ConsultationAssignment::create([
            'case_id' => $this->case->id,
            'paralegal_id' => $this->paralegal->id,
            'active_case_id' => $this->case->id,
            'status' => 'active',
            'assigned_at' => now(),
        ]);
    }

    private function assertUniqueViolation(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected a unique constraint violation.');
        } catch (QueryException $e) {
            $this->assertTrue(true);
        }
    }

    public function test_one_payment_per_engagement(): void
    {
        $engagement = $this->engagement();
        $this->payment($engagement);

        $this->assertUniqueViolation(fn () => $this->payment($engagement));

        $this->assertSame(1, ServicePayment::count());
    }

    public function test_one_commission_per_service_payment(): void
    {
        $payment = $this->payment($this->engagement());

        $attributes = [
            'service_payment_id' => $payment->id,
            'case_id' => $this->case->id,
            'paralegal_id' => $this->paralegal->id,
            'base_amount' => '150000.00',
            'rate' => '0.2000',
            'amount' => '30000.00',
        ];

        CommissionItem::create($attributes);
        $this->assertUniqueViolation(fn () => CommissionItem::create($attributes));

        $this->assertSame(1, CommissionItem::count());
    }

    public function test_one_honorarium_per_consultation_assignment(): void
    {
        $assignment = $this->assignment();

        $attributes = [
            'consultation_assignment_id' => $assignment->id,
            'case_id' => $this->case->id,
            'paralegal_id' => $this->paralegal->id,
            'status' => 'pending_amount',
        ];

        ConsultationHonorarium::create($attributes);
        $this->assertUniqueViolation(fn () => ConsultationHonorarium::create($attributes));

        $this->assertSame(1, ConsultationHonorarium::count());
    }

    public function test_one_reconciliation_item_per_wallet_transaction(): void
    {
        $wallet = Wallet::create(['user_id' => $this->client->id, 'balance' => '0.00']);

        $transaction = WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'amount' => '100000.00',
            'type' => 'escrow_hold',
            'reference_id' => $this->case->id,
            'reference_type' => LegalCase::class,
            'status' => 'pending',
        ]);

        $attributes = [
            'wallet_transaction_id' => $transaction->id,
            'case_id' => $this->case->id,
            'amount' => '100000.00',
            'decision' => 'release',
        ];

        EscrowReconciliationItem::create($attributes);
        $this->assertUniqueViolation(fn () => EscrowReconciliationItem::create($attributes));

        $this->assertSame(1, EscrowReconciliationItem::count());
    }

    public function test_only_one_active_assignment_per_case(): void
    {
        $this->assignment();

        $this->assertUniqueViolation(fn () => ConsultationAssignment::create([
            'case_id' => $this->case->id,
            'paralegal_id' => User::factory()->create(['role' => 'paralegal'])->id,
            'active_case_id' => $this->case->id,
            'status' => 'active',
        ]));

        // Releasing clears the active pointer, so the case can be accepted again
        // while the released assignment stays in history.
        $this->case->activeConsultationAssignment->update([
            'active_case_id' => null,
            'status' => 'released',
            'released_at' => now(),
        ]);

        $second = ConsultationAssignment::create([
            'case_id' => $this->case->id,
            'paralegal_id' => $this->paralegal->id,
            'active_case_id' => $this->case->id,
            'status' => 'active',
        ]);

        $this->assertSame(2, ConsultationAssignment::count());
        $this->assertTrue($this->case->fresh()->activeConsultationAssignment->is($second));
    }

    public function test_relations_connect_the_direct_payment_graph(): void
    {
        $engagement = $this->engagement();
        $payment = $this->payment($engagement);

        $proof = PaymentProof::create([
            'service_payment_id' => $payment->id,
            'uploaded_by' => $this->client->id,
            'path' => 'proofs/transfer.jpg',
            'status' => 'submitted',
        ]);

        $refund = PaymentRefund::create([
            'service_payment_id' => $payment->id,
            'amount' => '150000.00',
            'status' => 'sent',
        ]);

        $commission = CommissionItem::create([
            'service_payment_id' => $payment->id,
            'case_id' => $this->case->id,
            'paralegal_id' => $this->paralegal->id,
            'base_amount' => '150000.00',
            'rate' => '0.2000',
            'amount' => '30000.00',
        ]);

        $invoice = HonorariumInvoice::create([
            'invoice_number' => 'HON-2026-11-001',
            'paralegal_id' => $this->paralegal->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'total_amount' => '0.00',
        ]);

        $assignment = $this->assignment();
        $honorarium = ConsultationHonorarium::create([
            'consultation_assignment_id' => $assignment->id,
            'case_id' => $this->case->id,
            'paralegal_id' => $this->paralegal->id,
            'honorarium_invoice_id' => $invoice->id,
            'status' => 'accrued',
        ]);

        $audit = AuditEvent::create([
            'subject_type' => LegalCase::class,
            'subject_id' => $this->case->id,
            'actor_id' => $this->client->id,
            'action' => 'payment.confirmed',
        ]);

        $this->assertTrue($payment->engagement->is($engagement));
        $this->assertTrue($engagement->payment->is($payment));
        $this->assertTrue($this->case->serviceEngagements->contains($engagement));
        $this->assertTrue($this->case->servicePayments->contains($payment));
        $this->assertTrue($payment->proofs->contains($proof));
        $this->assertTrue($payment->refunds->contains($refund));
        $this->assertTrue($payment->commissionItem->is($commission));
        $this->assertTrue($this->case->commissionItems->contains($commission));

        $this->assertTrue($this->case->activeConsultationAssignment->is($assignment));
        $this->assertTrue($this->case->consultationAssignments->contains($assignment));
        $this->assertTrue($assignment->honorarium->is($honorarium));
        $this->assertTrue($honorarium->invoice->is($invoice));
        $this->assertTrue($invoice->honoraria->contains($honorarium));

        $this->assertTrue($this->paralegal->consultationAssignments->contains($assignment));
        $this->assertTrue($this->paralegal->consultationHonoraria->contains($honorarium));
        $this->assertTrue($this->paralegal->honorariumInvoices->contains($invoice));
        $this->assertTrue($this->paralegal->serviceEngagements->contains($engagement));
        $this->assertTrue($this->paralegal->commissionItems->contains($commission));

        $this->assertTrue($this->case->auditEvents->contains($audit));
        $this->assertTrue($this->client->auditEvents->contains($audit));
        $this->assertSame(LegalCase::class, $audit->subject_type);
    }

    public function test_consultation_honorarium_amount_is_nullable_without_default(): void
    {
        $honorarium = ConsultationHonorarium::create([
            'consultation_assignment_id' => $this->assignment()->id,
            'case_id' => $this->case->id,
            'paralegal_id' => $this->paralegal->id,
            'status' => 'pending_amount',
        ]);

        $this->assertNull($honorarium->fresh()->amount);
    }

    public function test_payment_mode_accepts_direct_and_escrow_legacy(): void
    {
        $this->assertSame('direct', $this->case->fresh()->payment_mode);

        $legacy = LegalCase::create([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $this->client->id,
            'title' => 'Kasus legacy',
            'description' => 'Deskripsi kasus.',
            'category' => 'general',
        ]);
        $legacy->forceFill(['payment_mode' => 'escrow_legacy'])->save();

        $this->assertSame('escrow_legacy', $legacy->fresh()->payment_mode);
    }

    public function test_bank_account_numbers_are_hidden_from_serialization(): void
    {
        $profile = ExpertProfile::create([
            'user_id' => $this->paralegal->id,
            'license_number' => 'PARA-SCHEMA-001',
            'bank_name' => 'BCA',
            'bank_account_number' => '9876543210',
            'bank_account_holder' => 'Paralegal Uji',
        ]);

        $payment = $this->payment($this->engagement());

        $this->assertArrayNotHasKey('bank_account_number', $profile->toArray());
        $this->assertArrayNotHasKey('payee_account_number', $payment->toArray());
        $this->assertSame('9876543210', $profile->bank_account_number);
        $this->assertSame('1234567890', $payment->payee_account_number);
    }
}
