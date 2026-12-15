<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('training_sessions')) {
            Schema::table('training_sessions', function (Blueprint $table): void {
                if (! Schema::hasColumn('training_sessions', 'replaces_session_id')) {
                    $table->unsignedBigInteger('replaces_session_id')->nullable();
                    $table->index('replaces_session_id', 'ts_replaces_session_idx');
                }
                if (! Schema::hasColumn('training_sessions', 'centre_name')) {
                    $table->string('centre_name', 120)->nullable();
                }
                if (! Schema::hasColumn('training_sessions', 'room_name')) {
                    $table->string('room_name', 120)->nullable();
                }
                if (! Schema::hasColumn('training_sessions', 'delivery_mode')) {
                    $table->string('delivery_mode', 24)->nullable();
                }
            });
        }

        if (! Schema::hasTable('session_change_revisions')) {
            Schema::create('session_change_revisions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('training_session_id');
                $table->unsignedInteger('revision_number');
                $table->unsignedBigInteger('actor_user_id');
                $table->string('change_type', 32);
                $table->json('changed_fields');
                $table->json('before_snapshot');
                $table->json('after_snapshot');
                $table->string('urgency_tier', 24);
                $table->boolean('is_emergency')->default(false);
                $table->string('undo_token', 64)->nullable();
                $table->timestamp('undo_expires_at')->nullable();
                $table->timestamp('undone_at')->nullable();
                $table->unsignedBigInteger('undone_by')->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->unsignedBigInteger('replacement_session_id')->nullable();
                $table->unsignedInteger('recipient_count')->default(0);
                $table->string('preview_audience_hash', 64)->nullable();
                $table->string('request_token', 64)->nullable();
                $table->text('note')->nullable();
                $table->timestamps();

                $table->foreign('training_session_id', 'scr_session_fk')
                    ->references('id')
                    ->on('training_sessions')
                    ->onDelete('cascade');
                $table->unique(['training_session_id', 'revision_number'], 'screv_session_rev_uniq');
                $table->index('undo_token', 'screv_undo_token_idx');
                $table->index('request_token', 'screv_req_token_idx');
            });
        }

        if (! Schema::hasTable('session_change_receipts')) {
            Schema::create('session_change_receipts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('revision_id');
                $table->unsignedBigInteger('recipient_user_id');
                $table->string('recipient_role', 40);
                $table->string('channel', 24);
                $table->string('status', 24)->default('issued');
                $table->timestamp('acknowledged_at')->nullable();
                $table->unsignedBigInteger('called_by')->nullable();
                $table->timestamp('called_at')->nullable();
                $table->string('call_outcome', 255)->nullable();
                $table->timestamp('escalated_at')->nullable();
                $table->unsignedBigInteger('escalated_to')->nullable();
                $table->timestamps();

                $table->foreign('revision_id', 'screc_revision_fk')
                    ->references('id')
                    ->on('session_change_revisions')
                    ->onDelete('cascade');
                $table->unique(['revision_id', 'recipient_user_id'], 'scr_rev_user_uniq');
                $table->index(['revision_id', 'status'], 'scr_rev_status_idx');
            });
        }

        if (! Schema::hasTable('senior_broadcasts')) {
            Schema::create('senior_broadcasts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('actor_user_id');
                $table->string('target_scope', 32);
                $table->json('target_filter')->nullable();
                $table->string('subject', 255);
                $table->text('message');
                $table->unsignedInteger('recipient_count')->default(0);
                $table->string('urgency', 24)->default('routine');
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamps();

                $table->index(['target_scope', 'dispatched_at'], 'sb_scope_disp_idx');
            });
        }

        if (! Schema::hasTable('confidential_support_messages')) {
            Schema::create('confidential_support_messages', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('support_concern_id')->nullable();
                $table->unsignedBigInteger('apprentice_id');
                $table->unsignedBigInteger('sender_user_id');
                $table->unsignedBigInteger('recipient_user_id');
                $table->text('body');
                $table->timestamp('read_at')->nullable();
                $table->boolean('is_urgent_safeguarding')->default(false);
                $table->timestamp('escalated_to_dsl_at')->nullable();
                $table->unsignedBigInteger('escalated_to_user_id')->nullable();
                $table->timestamps();

                $table->index('support_concern_id', 'csm_concern_idx');
                $table->index('apprentice_id', 'csm_apprentice_idx');
                $table->index(['apprentice_id', 'created_at'], 'csm_app_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('confidential_support_messages');
        Schema::dropIfExists('senior_broadcasts');
        Schema::dropIfExists('session_change_receipts');
        Schema::dropIfExists('session_change_revisions');

        if (Schema::hasTable('training_sessions')) {
            Schema::table('training_sessions', function (Blueprint $table): void {
                if (Schema::hasIndex('training_sessions', 'ts_replaces_session_idx')) {
                    $table->dropIndex('ts_replaces_session_idx');
                }
                foreach (['replaces_session_id', 'centre_name', 'room_name', 'delivery_mode'] as $column) {
                    if (Schema::hasColumn('training_sessions', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
