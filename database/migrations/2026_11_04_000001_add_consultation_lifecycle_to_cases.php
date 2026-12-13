<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Plain nullable strings: the status values are owned by the model,
        // so no database enum is needed.
        Schema::table('cases', function (Blueprint $table) {
            $table->string('consultation_status')->nullable();
            $table->timestamp('consultation_completed_at')->nullable();
            $table->string('consultation_consent_version')->nullable();
            $table->index('consultation_status');
        });
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropIndex(['consultation_status']);
            $table->dropColumn([
                'consultation_status',
                'consultation_completed_at',
                'consultation_consent_version',
            ]);
        });
    }
};
