<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('apprentice_breaks')) {
            Schema::create('apprentice_breaks', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('apprentice_id');
                $table->unsignedBigInteger('recorded_by');
                $table->unsignedBigInteger('owner_user_id')->nullable();
                $table->date('start_date');
                $table->date('expected_return_date')->nullable();
                $table->date('next_contact_date')->nullable();
                $table->text('restricted_reason');
                $table->string('status', 24)->default('active');
                $table->string('apprentice_reply', 32)->nullable();
                $table->date('apprentice_proposed_date')->nullable();
                $table->timestamp('apprentice_replied_at')->nullable();
                $table->string('employer_reply', 32)->nullable();
                $table->date('employer_proposed_date')->nullable();
                $table->timestamp('employer_replied_at')->nullable();
                $table->timestamp('conflict_flagged_at')->nullable();
                $table->timestamp('conflict_resolved_at')->nullable();
                $table->date('prompt_anchor_date')->nullable();
                $table->timestamp('prompt_10d_sent_at')->nullable();
                $table->timestamp('prompt_5d_sent_at')->nullable();
                $table->timestamp('alert_2d_sent_at')->nullable();
                $table->date('actual_return_date')->nullable();
                $table->json('missed_learning_summary')->nullable();
                $table->date('suggested_revised_end_date')->nullable();
                $table->unsignedBigInteger('restarted_by')->nullable();
                $table->timestamp('restarted_at')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->timestamps();

                $table->index('apprentice_id', 'ab_apprentice_idx');
                $table->index(['status', 'expected_return_date'], 'ab_status_return_idx');
            });
        }

        if (! Schema::hasTable('post_completion_access')) {
            Schema::create('post_completion_access', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('apprentice_id')->unique('pca_apprentice_uniq');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('outcome_group', 24);
                $table->date('confirmed_exit_date');
                $table->date('read_only_until')->nullable();
                $table->string('certificate_arrangements', 255)->nullable();
                $table->boolean('contact_agreed')->default(true);
                $table->timestamp('destination_opt_out_at')->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamps();

                $table->index('user_id', 'pca_user_idx');
            });
        }

        if (! Schema::hasTable('destination_survey_stages')) {
            Schema::create('destination_survey_stages', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('apprentice_id');
                $table->string('outcome_group', 24);
                $table->string('stage', 16);
                $table->date('due_date');
                $table->string('token_hash', 64)->nullable()->unique('dss_token_hash_uniq');
                $table->timestamp('token_expires_at')->nullable();
                $table->unsignedInteger('token_version')->default(1);
                $table->string('status', 24)->default('scheduled');
                $table->string('delivery_state', 24)->default('pending');
                $table->timestamp('sent_at')->nullable();
                $table->date('reminder_due_date')->nullable();
                $table->timestamp('reminder_sent_at')->nullable();
                $table->timestamp('responded_at')->nullable();
                $table->string('main_activity', 24)->nullable();
                $table->boolean('in_motor_industry')->nullable();
                $table->boolean('promoted')->default(false);
                $table->boolean('wants_careers_advice')->default(false);
                $table->boolean('wants_further_training')->default(false);
                $table->boolean('prefer_not_to_say')->default(false);
                $table->unsignedBigInteger('careers_prompt_id')->nullable();
                $table->timestamps();

                $table->unique(['apprentice_id', 'stage'], 'dss_app_stage_uniq');
                $table->index(['status', 'due_date'], 'dss_status_due_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('destination_survey_stages');
        Schema::dropIfExists('post_completion_access');
        Schema::dropIfExists('apprentice_breaks');
    }
};
