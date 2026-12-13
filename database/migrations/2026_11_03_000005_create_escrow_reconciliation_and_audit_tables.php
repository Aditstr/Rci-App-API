<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('escrow_reconciliation_items', function (Blueprint $table) {
            $table->id();
            // One decision per historical hold, so re-running the reconciliation
            // cannot move the same money twice.
            $table->foreignId('wallet_transaction_id')->unique()->constrained('wallet_transactions')->cascadeOnDelete();
            $table->foreignId('case_id')->nullable()->constrained('cases')->nullOnDelete();
            $table->foreignId('beneficiary_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3)->default('IDR');
            $table->string('decision')->default('exception'); // release, refund, exception
            $table->jsonb('evidence')->nullable();
            $table->string('status')->default('pending'); // pending, approved, executed, exception
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['status', 'decision']);
        });

        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->nullableMorphs('subject');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            // Status metadata only. Never chat content, document names, or account numbers.
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->string('reason_code')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('action');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('escrow_reconciliation_items');
    }
};
