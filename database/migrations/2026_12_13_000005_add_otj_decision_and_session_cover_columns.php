<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // D1/D6 boundary: keep existing otj_decision nullable with no backfill so legacy/1309 unconfirmed rows remain awaiting confirmation.
        Schema::table('attendance_marks', function (Blueprint $table): void {
            if (! Schema::hasColumn('attendance_marks', 'otj_decision')) {
                $table->string('otj_decision', 32)->nullable()->after('otj_confirmed');
            }
        });

        Schema::table('training_sessions', function (Blueprint $table): void {
            if (! Schema::hasColumn('training_sessions', 'cover_tutor_id')) {
                $table->unsignedBigInteger('cover_tutor_id')->nullable()->after('tutor_group_id');
            }
            if (! Schema::hasColumn('training_sessions', 'cover_authorized_by')) {
                $table->unsignedBigInteger('cover_authorized_by')->nullable()->after('cover_tutor_id');
            }
            if (! Schema::hasColumn('training_sessions', 'cover_authorized_at')) {
                $table->timestamp('cover_authorized_at')->nullable()->after('cover_authorized_by');
            }
            if (! Schema::hasColumn('training_sessions', 'cover_reason')) {
                $table->string('cover_reason', 500)->nullable()->after('cover_authorized_at');
            }
            if (! Schema::hasIndex('training_sessions', 'training_sessions_cover_tutor_idx')) {
                $table->index('cover_tutor_id', 'training_sessions_cover_tutor_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance_marks', function (Blueprint $table): void {
            if (Schema::hasColumn('attendance_marks', 'otj_decision')) {
                $table->dropColumn('otj_decision');
            }
        });

        Schema::table('training_sessions', function (Blueprint $table): void {
            if (Schema::hasIndex('training_sessions', 'training_sessions_cover_tutor_idx')) {
                $table->dropIndex('training_sessions_cover_tutor_idx');
            }
            $drops = array_values(array_filter(
                ['cover_tutor_id', 'cover_authorized_by', 'cover_authorized_at', 'cover_reason'],
                fn (string $col) => Schema::hasColumn('training_sessions', $col)
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });
    }
};
