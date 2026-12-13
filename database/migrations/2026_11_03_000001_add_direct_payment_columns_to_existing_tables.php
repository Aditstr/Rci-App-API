<?php

use App\Models\LegalCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Transaction types that prove a case already used the legacy escrow flow.
     */
    private const ESCROW_TYPES = ['escrow_hold', 'payment_release', 'admin_fee', 'refund'];

    /**
     * Columns that let direct payment and legacy escrow coexist per case.
     */
    public function up(): void
    {
        // Plain columns only. A foreign key here would rebuild the table on
        // SQLite and silently drop the existing enum CHECK constraints.
        Schema::table('cases', function (Blueprint $table) {
            $table->string('payment_mode')->default('direct')->after('status');
            $table->uuid('public_ref')->nullable()->unique()->after('case_number');
            $table->timestamp('consultation_started_at')->nullable()->after('completed_at');
            $table->timestamp('consultation_consent_at')->nullable()->after('consultation_started_at');

            $table->index('payment_mode');
        });

        Schema::table('expert_profiles', function (Blueprint $table) {
            $table->string('bank_name')->nullable();
            $table->string('bank_account_number')->nullable();
            $table->string('bank_account_holder')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_shadow')->default(false);
        });

        $this->classifyPaymentMode();
    }

    /**
     * A case is escrow_legacy only when a real escrow transaction exists for it.
     * Order and amount are not used: the R0 inventory has not validated them.
     */
    private function classifyPaymentMode(): void
    {
        DB::table('cases')
            ->whereIn('id', function ($query) {
                $query->select('reference_id')
                    ->from('wallet_transactions')
                    ->where('reference_type', LegalCase::class)
                    ->whereIn('type', self::ESCROW_TYPES)
                    ->whereNotNull('reference_id');
            })
            ->update(['payment_mode' => 'escrow_legacy']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_shadow');
        });

        Schema::table('expert_profiles', function (Blueprint $table) {
            $table->dropColumn(['bank_name', 'bank_account_number', 'bank_account_holder']);
        });

        Schema::table('cases', function (Blueprint $table) {
            $table->dropUnique('cases_public_ref_unique');
            $table->dropIndex('cases_payment_mode_index');
        });

        foreach (['payment_mode', 'public_ref', 'consultation_started_at', 'consultation_consent_at'] as $column) {
            Schema::table('cases', function (Blueprint $table) use ($column) {
                $table->dropColumn($column);
            });
        }
    }
};
