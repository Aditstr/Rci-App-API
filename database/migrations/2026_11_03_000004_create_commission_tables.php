<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_invoices', function (Blueprint $table) {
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

        Schema::create('commission_items', function (Blueprint $table) {
            $table->id();
            // One payment produces exactly one commission line.
            $table->foreignId('service_payment_id')->unique()->constrained('service_payments')->cascadeOnDelete();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('paralegal_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('base_amount', 15, 2);
            $table->decimal('rate', 5, 4); // 0.2000 = the agreed 20% paralegal commission
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3)->default('IDR');
            $table->string('status')->default('accrued'); // accrued, invoiced, paid, void
            $table->foreignId('commission_invoice_id')->nullable()->constrained('commission_invoices')->nullOnDelete();
            $table->timestamps();

            $table->index(['paralegal_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_items');
        Schema::dropIfExists('commission_invoices');
    }
};
