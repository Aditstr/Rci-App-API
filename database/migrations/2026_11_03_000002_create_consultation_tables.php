<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consultation_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('paralegal_id')->nullable()->constrained('users')->nullOnDelete();
            // Holds case_id while the assignment is active and is cleared on
            // release. The unique index is what stops two active assignments
            // for one case without relying on a partial index.
            $table->foreignId('active_case_id')->nullable()->unique()->constrained('cases')->nullOnDelete();
            $table->string('status')->default('active'); // active, released, completed
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason')->nullable();
            $table->string('accepted_via')->nullable();
            $table->timestamps();

            $table->index(['case_id', 'status']);
            $table->index('paralegal_id');
        });

        Schema::create('honorarium_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number')->unique();
            $table->foreignId('paralegal_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->string('currency', 3)->default('IDR');
            $table->string('status')->default('draft'); // draft, sent, paid, void
            $table->timestamp('due_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('proof_path')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['paralegal_id', 'status']);
        });

        Schema::create('consultation_honoraria', function (Blueprint $table) {
            $table->id();
            // One honorarium per assignment, not per case: a released
            // consultation can be accepted by another paralegal later.
            $table->foreignId('consultation_assignment_id')->unique()->constrained('consultation_assignments')->cascadeOnDelete();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('paralegal_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('period', 7)->nullable(); // YYYY-MM
            // No default on purpose: the business has not set the amount yet.
            $table->decimal('amount', 15, 2)->nullable();
            $table->string('currency', 3)->default('IDR');
            $table->string('status')->default('pending_amount'); // pending_amount, accrued, invoiced, paid, void
            $table->foreignId('honorarium_invoice_id')->nullable()->constrained('honorarium_invoices')->nullOnDelete();
            $table->string('funding_source')->default('membership');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['paralegal_id', 'status']);
            $table->index('period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultation_honoraria');
        Schema::dropIfExists('honorarium_invoices');
        Schema::dropIfExists('consultation_assignments');
    }
};
