<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('weekly_apprentice_summaries')) {
            Schema::create('weekly_apprentice_summaries', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('apprentice_id');
                $table->unsignedBigInteger('user_id');
                $table->date('week_commencing');
                $table->date('send_date');
                $table->string('summary_key', 64)->unique('was_summary_key_uniq');
                $table->string('status', 32)->default('prepared');
                $table->string('subject', 255);
                $table->text('payload')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('viewed_at')->nullable();
                $table->timestamps();

                $table->unique(['apprentice_id', 'week_commencing'], 'was_app_week_uniq');
                $table->index(['user_id', 'week_commencing'], 'was_user_week_idx');
            });
        }

        if (! Schema::hasTable('weekly_refresh_heartbeats')) {
            Schema::create('weekly_refresh_heartbeats', function (Blueprint $table): void {
                $table->id();
                $table->date('week_commencing')->unique('wrh_week_uniq');
                $table->timestamp('completed_at');
                $table->string('source', 40)->default('rol_weekly');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_refresh_heartbeats');
        Schema::dropIfExists('weekly_apprentice_summaries');
    }
};
