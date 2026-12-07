<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rol_rule_versions')) {
            Schema::create('rol_rule_versions', function (Blueprint $table): void {
                $table->id();
                $table->string('version_code', 40)->unique();
                $table->string('name', 120);
                $table->string('status', 20)->default('draft')->index(); // draft, active, archived
                $table->unsignedTinyInteger('review_threshold')->default(30);
                $table->unsignedTinyInteger('priority_threshold')->default(60);
                $table->unsignedTinyInteger('max_score')->default(99);
                $table->unsignedTinyInteger('lookback_months')->default(12);
                $table->unsignedSmallInteger('min_attendance_sessions')->default(1);
                $table->string('falling_score_policy', 32)->default('keep_open');
                $table->json('weights');
                $table->json('marker_configs');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('activated_at')->nullable();
                $table->text('change_notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rol_scores')) {
            Schema::create('rol_scores', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('apprentice_id')->constrained('apprentices')->cascadeOnDelete();
                $table->foreignId('rule_version_id')->constrained('rol_rule_versions');
                $table->string('rule_version_code', 40);
                $table->timestamp('calculated_at');
                $table->date('source_period_start')->nullable();
                $table->date('source_period_end')->nullable();
                $table->string('run_key', 64)->nullable()->index();
                $table->string('trigger_source', 32)->default('weekly_schedule');
                $table->boolean('assessed')->default(false);
                $table->unsignedTinyInteger('score')->nullable();
                $table->string('band', 24)->default('not_assessed'); // not_assessed, low, review, priority
                $table->json('points_by_factor');
                $table->json('reasons');
                $table->json('missing_inputs');
                $table->json('inputs_snapshot');
                $table->timestamps();

                $table->index(['apprentice_id', 'calculated_at']);
            });
        }

        if (! Schema::hasTable('rol_review_actions')) {
            Schema::create('rol_review_actions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('apprentice_id')->constrained('apprentices')->cascadeOnDelete();
                $table->string('concern_key', 48)->default('rol_retention_review');
                $table->string('status', 20)->default('open'); // open, closed
                $table->string('priority', 20)->default('standard'); // standard, high, urgent
                $table->foreignId('latest_rol_score_id')->nullable()->constrained('rol_scores')->nullOnDelete();
                $table->unsignedTinyInteger('latest_score')->nullable();
                $table->foreignId('support_concern_id')->nullable()->constrained('support_concerns')->nullOnDelete();
                $table->text('trigger_reason');
                $table->timestamp('opened_at');
                $table->timestamp('last_triggered_at');
                $table->timestamp('closed_at')->nullable();
                $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('closure_note')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->json('history')->nullable();
                $table->timestamps();

                $table->index(['apprentice_id', 'status']);
                $table->index(['status', 'priority']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rol_review_actions');
        Schema::dropIfExists('rol_scores');
        Schema::dropIfExists('rol_rule_versions');
    }
};
