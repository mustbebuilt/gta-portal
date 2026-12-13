<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('careers_prompts')) {
            Schema::table('careers_prompts', function (Blueprint $table): void {
                if (! Schema::hasColumn('careers_prompts', 'prompt_kind')) {
                    $table->string('prompt_kind', 32)->default('block')->after('block');
                }
                if (! Schema::hasColumn('careers_prompts', 'linked_smart_action_id')) {
                    $table->unsignedBigInteger('linked_smart_action_id')->nullable()->after('seen_at');
                }
                if (! Schema::hasColumn('careers_prompts', 'closed_at')) {
                    $table->timestamp('closed_at')->nullable()->after('linked_smart_action_id');
                }
                if (! Schema::hasColumn('careers_prompts', 'closed_by')) {
                    $table->unsignedBigInteger('closed_by')->nullable()->after('closed_at');
                }
                if (! Schema::hasColumn('careers_prompts', 'closure_note')) {
                    $table->text('closure_note')->nullable()->after('closed_by');
                }
            });

            if (! Schema::hasIndex('careers_prompts', 'cp_linked_smart_act_idx')) {
                Schema::table('careers_prompts', function (Blueprint $table): void {
                    $table->index('linked_smart_action_id', 'cp_linked_smart_act_idx');
                });
            }
        }

        if (Schema::hasTable('portal_questionnaire_assignments')) {
            Schema::table('portal_questionnaire_assignments', function (Blueprint $table): void {
                if (! Schema::hasColumn('portal_questionnaire_assignments', 'available_from')) {
                    $table->date('available_from')->nullable()->after('cycle_code');
                }
                if (! Schema::hasColumn('portal_questionnaire_assignments', 'opened_at')) {
                    $table->timestamp('opened_at')->nullable()->after('due_date');
                }
                if (! Schema::hasColumn('portal_questionnaire_assignments', 'stage_code')) {
                    $table->string('stage_code', 32)->nullable()->after('cycle_code');
                }
                if (! Schema::hasColumn('portal_questionnaire_assignments', 'reminder_days_before')) {
                    $table->unsignedSmallInteger('reminder_days_before')->nullable()->after('due_date');
                }
            });

            if (! Schema::hasIndex('portal_questionnaire_assignments', 'pqa_avail_from_idx')) {
                Schema::table('portal_questionnaire_assignments', function (Blueprint $table): void {
                    $table->index('available_from', 'pqa_avail_from_idx');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('portal_questionnaire_assignments')) {
            if (Schema::hasIndex('portal_questionnaire_assignments', 'pqa_avail_from_idx')) {
                Schema::table('portal_questionnaire_assignments', function (Blueprint $table): void {
                    $table->dropIndex('pqa_avail_from_idx');
                });
            }
            Schema::table('portal_questionnaire_assignments', function (Blueprint $table): void {
                foreach (['available_from', 'opened_at', 'stage_code', 'reminder_days_before'] as $col) {
                    if (Schema::hasColumn('portal_questionnaire_assignments', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('careers_prompts')) {
            if (Schema::hasIndex('careers_prompts', 'cp_linked_smart_act_idx')) {
                Schema::table('careers_prompts', function (Blueprint $table): void {
                    $table->dropIndex('cp_linked_smart_act_idx');
                });
            }
            Schema::table('careers_prompts', function (Blueprint $table): void {
                foreach (['prompt_kind', 'linked_smart_action_id', 'closed_at', 'closed_by', 'closure_note'] as $col) {
                    if (Schema::hasColumn('careers_prompts', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
