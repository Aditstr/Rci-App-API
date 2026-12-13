<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const STATUSES = [
        'submitted',
        'pending',
        'ai_analyzing',
        'assigned',
        'bidding',
        'active',
        'in_progress',
        'reviewing',
        'on_hold',
        'escalated',
        'awaiting_confirmation',
        'completed',
        'cancelled',
        'dispute',
    ];

    private const PREVIOUS_STATUSES = [
        'submitted',
        'pending',
        'ai_analyzing',
        'assigned',
        'bidding',
        'active',
        'in_progress',
        'reviewing',
        'escalated',
        'awaiting_confirmation',
        'completed',
        'cancelled',
        'dispute',
    ];

    private const CATEGORIES = [
        'corporate',
        'criminal',
        'family',
        'property',
        'labor',
        'immigration',
        'intellectual_property',
        'tax',
        'general',
    ];

    private const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $values = implode(',', array_map(fn (string $s): string => "'{$s}'", self::STATUSES));

            DB::statement('ALTER TABLE cases DROP CONSTRAINT IF EXISTS cases_status_check');
            DB::statement(
                "ALTER TABLE cases ADD CONSTRAINT cases_status_check CHECK (status::text = ANY (ARRAY[{$values}]::text[]))"
            );

            return;
        }

        if ($driver === 'mysql') {
            $values = implode(',', array_map(fn (string $s): string => "'{$s}'", self::STATUSES));
            DB::statement("ALTER TABLE cases MODIFY COLUMN status ENUM({$values}) DEFAULT 'submitted'");

            return;
        }

        Schema::table('cases', function (Blueprint $table) {
            $table->enum('status', self::STATUSES)->default('submitted')->change();
            // SQLite rebuilds the table on change(); re-declare other enums to preserve their CHECK constraints.
            $table->enum('category', self::CATEGORIES)->default('general')->change();
            $table->enum('priority', self::PRIORITIES)->default('medium')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('cases')->where('status', 'on_hold')->exists()) {
            throw new RuntimeException('Rollback dibatalkan: masih ada kasus berstatus on_hold.');
        }

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $values = implode(',', array_map(fn (string $s): string => "'{$s}'", self::PREVIOUS_STATUSES));

            DB::statement('ALTER TABLE cases DROP CONSTRAINT IF EXISTS cases_status_check');
            DB::statement(
                "ALTER TABLE cases ADD CONSTRAINT cases_status_check CHECK (status::text = ANY (ARRAY[{$values}]::text[]))"
            );

            return;
        }

        if ($driver === 'mysql') {
            $values = implode(',', array_map(fn (string $s): string => "'{$s}'", self::PREVIOUS_STATUSES));
            DB::statement("ALTER TABLE cases MODIFY COLUMN status ENUM({$values}) DEFAULT 'submitted'");

            return;
        }

        Schema::table('cases', function (Blueprint $table) {
            $table->enum('status', self::PREVIOUS_STATUSES)->default('submitted')->change();
            $table->enum('category', self::CATEGORIES)->default('general')->change();
            $table->enum('priority', self::PRIORITIES)->default('medium')->change();
        });
    }
};
