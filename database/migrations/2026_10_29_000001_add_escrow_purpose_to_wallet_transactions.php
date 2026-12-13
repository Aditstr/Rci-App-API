<?php

use App\Models\LegalCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Give every escrow hold an explicit payment purpose and a beneficiary,
     * and keep the paralegal on the case after an escalation.
     */
    public function up(): void
    {
        // No foreign keys here: on SQLite adding one rebuilds the table from the
        // schema builder and silently drops the enum CHECK constraints.
        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->string('purpose')->nullable()->after('type');
            $table->foreignId('beneficiary_id')->nullable()->after('purpose');

            $table->index('purpose');
        });

        Schema::table('cases', function (Blueprint $table) {
            $table->foreignId('paralegal_id')->nullable()->after('expert_id');
        });

        $this->backfillPendingHolds();
    }

    /**
     * Holds written before this migration have no purpose. The first Rp20.000
     * hold per case was the old case-submission fee, which is refundable and
     * was never a service fee. Any later hold was the service quotation.
     */
    private function backfillPendingHolds(): void
    {
        $caseIds = DB::table('wallet_transactions')
            ->where('type', 'escrow_hold')
            ->where('status', 'pending')
            ->whereNull('purpose')
            ->where('reference_type', LegalCase::class)
            ->distinct()
            ->pluck('reference_id');

        foreach ($caseIds as $caseId) {
            $holds = DB::table('wallet_transactions')
                ->where('type', 'escrow_hold')
                ->where('status', 'pending')
                ->where('reference_type', LegalCase::class)
                ->where('reference_id', $caseId)
                ->orderBy('id')
                ->get(['id', 'amount']);

            $expertId = DB::table('cases')->where('id', $caseId)->value('expert_id');
            $expertRole = $expertId
                ? DB::table('users')->where('id', $expertId)->value('role')
                : null;
            $servicePurpose = $expertRole === 'lawyer' ? 'lawyer_fee' : 'paralegal_service';

            foreach ($holds as $index => $hold) {
                $isLegacySubmissionFee = $index === 0
                    && bccomp((string) $hold->amount, '20000.00', 2) === 0;

                DB::table('wallet_transactions')->where('id', $hold->id)->update([
                    'purpose' => $isLegacySubmissionFee ? 'legacy_submission_fee' : $servicePurpose,
                    'beneficiary_id' => $isLegacySubmissionFee ? null : $expertId,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropColumn('paralegal_id');
        });

        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->dropIndex(['purpose']);
            $table->dropColumn(['purpose', 'beneficiary_id']);
        });
    }
};
