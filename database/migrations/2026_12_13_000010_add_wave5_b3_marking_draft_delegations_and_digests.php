<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_tasks', function (Blueprint $table): void {
            if (! Schema::hasColumn('learning_tasks', 'marking_draft')) {
                $table->json('marking_draft')->nullable()->after('submissions');
            }
            if (! Schema::hasColumn('learning_tasks', 'resit_date')) {
                $table->date('resit_date')->nullable()->after('due_date');
            }
            if (! Schema::hasColumn('learning_tasks', 'stretch_due_date')) {
                $table->date('stretch_due_date')->nullable()->after('resit_date');
            }
        });

        if (Schema::hasTable('staff_temporary_delegations')
            && ! Schema::hasIndex('staff_temporary_delegations', 'std_delegate_expires_idx')
            && DB::table('staff_temporary_delegations')->count() === 0) {
            Schema::drop('staff_temporary_delegations');
        }

        if (! Schema::hasTable('staff_temporary_delegations')) {
            Schema::create('staff_temporary_delegations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('apprentice_id')->constrained('apprentices', 'id', 'std_apprentice_fk')->restrictOnDelete();
                $table->foreignId('from_user_id')->nullable()->constrained('users', 'id', 'std_from_user_fk')->nullOnDelete();
                $table->foreignId('delegate_user_id')->constrained('users', 'id', 'std_delegate_fk')->restrictOnDelete();
                $table->string('scope', 32)->default('tutor_all');
                $table->timestamp('starts_at');
                $table->timestamp('expires_at');
                $table->text('reason');
                $table->foreignId('created_by')->constrained('users', 'id', 'std_created_by_fk')->restrictOnDelete();
                $table->timestamp('revoked_at')->nullable();
                $table->foreignId('revoked_by')->nullable()->constrained('users', 'id', 'std_revoked_by_fk')->nullOnDelete();
                $table->json('history');
                $table->timestamps();

                $table->index(['delegate_user_id', 'expires_at'], 'std_delegate_expires_idx');
                $table->index(['apprentice_id', 'delegate_user_id'], 'std_apprentice_delegate_idx');
            });
        }

        if (Schema::hasTable('daily_priority_digests')
            && ! Schema::hasIndex('daily_priority_digests', 'dpd_user_date_channel_unique')
            && DB::table('daily_priority_digests')->count() === 0) {
            Schema::drop('daily_priority_digests');
        }

        if (! Schema::hasTable('daily_priority_digests')) {
            Schema::create('daily_priority_digests', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users', 'id', 'dpd_user_fk')->restrictOnDelete();
                $table->date('digest_date');
                $table->string('notification_key', 64)->unique('dpd_notif_key_uniq');
                $table->string('channel', 20)->default('portal');
                $table->unsignedInteger('item_count');
                $table->json('items');
                $table->timestamp('sent_at');
                $table->timestamps();

                $table->unique(['user_id', 'digest_date', 'channel'], 'dpd_user_date_channel_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_priority_digests');
        Schema::dropIfExists('staff_temporary_delegations');

        Schema::table('learning_tasks', function (Blueprint $table): void {
            $drops = array_values(array_filter(
                ['marking_draft', 'resit_date', 'stretch_due_date'],
                fn (string $col) => Schema::hasColumn('learning_tasks', $col)
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });
    }
};
