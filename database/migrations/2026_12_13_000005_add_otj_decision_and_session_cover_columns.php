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
            $table->string('otj_decision', 32)->nullable()->after('otj_confirmed');
        });

        Schema::table('training_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('cover_tutor_id')->nullable()->after('tutor_group_id');
            $table->unsignedBigInteger('cover_authorized_by')->nullable()->after('cover_tutor_id');
            $table->timestamp('cover_authorized_at')->nullable()->after('cover_authorized_by');
            $table->string('cover_reason', 500)->nullable()->after('cover_authorized_at');

            $table->index('cover_tutor_id', 'training_sessions_cover_tutor_idx');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_marks', function (Blueprint $table): void {
            $table->dropColumn('otj_decision');
        });

        Schema::table('training_sessions', function (Blueprint $table): void {
            $table->dropIndex('training_sessions_cover_tutor_idx');
            $table->dropColumn(['cover_tutor_id', 'cover_authorized_by', 'cover_authorized_at', 'cover_reason']);
        });
    }
};
