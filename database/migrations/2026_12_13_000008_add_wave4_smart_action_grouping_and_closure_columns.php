<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smart_actions', function (Blueprint $table): void {
            if (! Schema::hasColumn('smart_actions', 'linked_task_ids')) {
                $table->json('linked_task_ids')->nullable();
            }
            if (! Schema::hasColumn('smart_actions', 'closure_reason')) {
                $table->string('closure_reason', 2000)->nullable();
            }
            if (! Schema::hasColumn('smart_actions', 'closed_without_achievement_at')) {
                $table->timestamp('closed_without_achievement_at')->nullable();
            }
            if (! Schema::hasColumn('smart_actions', 'closed_by')) {
                $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('smart_actions', 'completion_source')) {
                $table->string('completion_source', 100)->nullable();
            }
        });

        Schema::create('smart_action_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('apprentice_id')->constrained('apprentices')->cascadeOnDelete();
            $table->string('suggestion_key', 64);
            $table->foreignId('dismissed_by')->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->unique(['apprentice_id', 'suggestion_key'], 'smart_action_dismissals_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smart_action_dismissals');

        Schema::table('smart_actions', function (Blueprint $table): void {
            if (Schema::hasColumn('smart_actions', 'closed_by')) {
                $table->dropConstrainedForeignId('closed_by');
            }
            $drops = array_values(array_filter(
                ['linked_task_ids', 'closure_reason', 'closed_without_achievement_at', 'completion_source'],
                fn (string $col) => Schema::hasColumn('smart_actions', $col)
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });
    }
};
