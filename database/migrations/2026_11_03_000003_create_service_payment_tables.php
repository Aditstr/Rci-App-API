<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_engagements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('professional_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('service_type'); // review, document_drafting
            $table->text('scope');
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3)->default('IDR');
            $table->text('fee_notes')->nullable();
            $table->string('status')->default('pending_client_approval'); // pending_client_approval, approved, rejected, superseded
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['case_id', 'status']);
        });

        Schema::create('service_payments', function (Blueprint $table) {
            $table->id();
            // shortcut: one approved engagement produces one full payment. Terms
            // are out of scope, so relax this unique index when installments arrive.
            $table->foreignId('service_engagement_id')->unique()->constrained('service_engagements')->cascadeOnDelete();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('payer_name')->nullable();
            $table->string('payer_relationship')->default('self'); // self, family, third_party
            $table->foreignId('payee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3)->default('IDR');
            // Copied at payment time so a later profile edit cannot change where
            // the client was told to send money.
            $table->string('payee_bank_name')->nullable();
            $table->string('payee_account_number')->nullable();
            $table->string('payee_account_holder')->nullable();
            $table->string('status')->default('awaiting_proof'); // awaiting_proof, proof_submitted, under_review, confirmed, refund_pending, refund_confirmed, refund_disputed, refund_resolved, cancelled
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->text('confirmation_note')->nullable();
            $table->timestamps();

            $table->index(['case_id', 'status']);
            $table->index('status');
        });

        Schema::create('payment_proofs', function (Blueprint $table) {
            $table->id();
            // Many rows per payment on purpose: a rejected proof is kept and
            // replaced by a new one instead of being overwritten.
            $table->foreignId('service_payment_id')->constrained('service_payments')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('path');
            $table->string('bank_name')->nullable();
            $table->string('sender_name')->nullable();
            $table->timestamp('claimed_paid_at')->nullable();
            $table->string('status')->default('submitted'); // submitted, accepted, rejected, superseded
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['service_payment_id', 'status']);
        });

        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_payment_id')->constrained('service_payments')->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3)->default('IDR');
            $table->timestamp('sent_at')->nullable();
            $table->string('proof_path')->nullable();
            $table->text('professional_note')->nullable();
            $table->timestamp('client_confirmed_at')->nullable();
            $table->text('client_note')->nullable();
            $table->string('status')->default('sent'); // sent, confirmed, disputed, resolved
            $table->text('admin_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['service_payment_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
        Schema::dropIfExists('payment_proofs');
        Schema::dropIfExists('service_payments');
        Schema::dropIfExists('service_engagements');
    }
};
