<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('communication_deliveries')) {
            Schema::create('communication_deliveries', function (Blueprint $table): void {
                $table->id();
                $table->string('send_key', 64)->unique('cd_send_key_uniq');
                $table->string('event_code', 16);
                $table->string('workflow', 40);
                $table->string('source_type', 64)->nullable();
                $table->unsignedBigInteger('source_id')->nullable();
                $table->unsignedInteger('source_version')->default(1);
                $table->string('stage', 40)->default('initial');
                $table->string('channel', 16);
                $table->unsignedBigInteger('recipient_user_id')->nullable();
                $table->string('recipient_role', 40)->nullable();
                $table->string('recipient_email_hash', 64)->nullable();
                $table->string('subject', 255)->nullable();
                $table->string('action_url', 500)->nullable();
                $table->string('status', 24)->default('queued');
                $table->string('undo_token', 64)->nullable();
                $table->timestamp('undo_expires_at')->nullable();
                $table->timestamp('scheduled_for')->nullable();
                $table->timestamp('attempted_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('acknowledged_at')->nullable();
                $table->string('provider_ref', 128)->nullable();
                $table->string('failure_reason', 255)->nullable();
                $table->unsignedBigInteger('actor_user_id')->nullable();
                $table->text('payload')->nullable();
                $table->timestamps();

                $table->index(['event_code', 'status'], 'cd_event_status_idx');
                $table->index(['recipient_user_id', 'status'], 'cd_recipient_status_idx');
                $table->index(['undo_token'], 'cd_undo_token_idx');
            });
        }

        if (! Schema::hasTable('communication_events')) {
            Schema::create('communication_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('delivery_id');
                $table->string('event', 40);
                $table->unsignedBigInteger('actor_user_id')->nullable();
                $table->string('detail', 255)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('delivery_id', 'ce_delivery_fk')
                    ->references('id')
                    ->on('communication_deliveries')
                    ->onDelete('cascade');
                $table->index(['delivery_id', 'event'], 'ce_delivery_event_idx');
            });
        }

        if (! Schema::hasTable('invitation_tracking')) {
            Schema::create('invitation_tracking', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('purpose', 32);
                $table->unsignedBigInteger('invited_by')->nullable();
                $table->timestamp('original_invited_at')->nullable();
                $table->timestamp('latest_invited_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('reminder_24h_sent_at')->nullable();
                $table->timestamp('reminder_day3_sent_at')->nullable();
                $table->timestamp('escalated_day5_at')->nullable();
                $table->string('delivery_status', 24)->default('sent');
                $table->unsignedInteger('resend_count')->default(0);
                $table->string('last_error_code', 64)->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'purpose'], 'it_user_purpose_uniq');
            });
        }

        if (! Schema::hasTable('uk_calendar_holidays')) {
            Schema::create('uk_calendar_holidays', function (Blueprint $table): void {
                $table->id();
                $table->date('holiday_date')->unique('uch_date_uniq');
                $table->string('name', 120);
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('uk_calendar_holidays');
        Schema::dropIfExists('invitation_tracking');
        Schema::dropIfExists('communication_events');
        Schema::dropIfExists('communication_deliveries');
    }
};
