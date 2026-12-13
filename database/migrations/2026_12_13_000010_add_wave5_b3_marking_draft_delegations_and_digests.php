<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_tasks', function (Blueprint $table): void {
            $table->json('marking_draft')->nullable()->after('submissions');
            $table->date('resit_date')->nullable()->after('due_date');
            $table->date('stretch_due_date')->nullable()->after('resit_date');
        });

        Schema::create('staff_temporary_delegations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('apprentice_id')->constrained('apprentices')->restrictOnDelete();
            $table->foreignId('from_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('delegate_user_id')->constrained('users')->restrictOnDelete();
            $table->string('scope', 32)->default('tutor_all');
            $table->timestamp('starts_at');
            $table->timestamp('expires_at');
            $table->text('reason');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('history');
            $table->timestamps();

            $table->index(['delegate_user_id', 'expires_at'], 'std_delegate_expires_idx');
            $table->index(['apprentice_id', 'delegate_user_id'], 'std_apprentice_delegate_idx');
        });

        Schema::create('daily_priority_digests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('digest_date');
            $table->string('notification_key', 64)->unique();
            $table->string('channel', 20)->default('portal');
            $table->unsignedInteger('item_count');
            $table->json('items');
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['user_id', 'digest_date', 'channel'], 'dpd_user_date_channel_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_priority_digests');
        Schema::dropIfExists('staff_temporary_delegations');

        Schema::table('learning_tasks', function (Blueprint $table): void {
            $table->dropColumn(['marking_draft', 'resit_date', 'stretch_due_date']);
        });
    }
};
