<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('apprentices', function (Blueprint $table): void {
            if (! Schema::hasColumn('apprentices', 'next_action_number')) {
                $table->unsignedInteger('next_action_number')->default(1);
            }
        });

        Schema::table('smart_actions', function (Blueprint $table): void {
            if (! Schema::hasColumn('smart_actions', 'action_number')) {
                $table->unsignedInteger('action_number')->nullable();
            }
            if (! Schema::hasColumn('smart_actions', 'creation_token')) {
                $table->string('creation_token', 64)->nullable();
            }
            if (! Schema::hasIndex('smart_actions', 'smart_actions_apprentice_number_unique')) {
                $table->unique(['apprentice_id', 'action_number'], 'smart_actions_apprentice_number_unique');
            }
            if (! Schema::hasIndex('smart_actions', 'smart_actions_apprentice_token_unique')) {
                $table->unique(['apprentice_id', 'creation_token'], 'smart_actions_apprentice_token_unique');
            }
        });

        Schema::table('progress_review_drafts', function (Blueprint $table): void {
            if (! Schema::hasColumn('progress_review_drafts', 'review_appointment_id')) {
                $table->uuid('review_appointment_id')->nullable()->index('prd_review_appt_idx');
            }
        });

        Schema::table('electronic_review_signers', function (Blueprint $table): void {
            if (! Schema::hasColumn('electronic_review_signers', 'signing_mode')) {
                $table->string('signing_mode', 20)->nullable();
            }
            if (! Schema::hasColumn('electronic_review_signers', 'signature_svg')) {
                $table->text('signature_svg')->nullable();
            }
            if (! Schema::hasColumn('electronic_review_signers', 'signature_hash')) {
                $table->string('signature_hash', 64)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('electronic_review_signers', function (Blueprint $table): void {
            $drops = array_values(array_filter(
                ['signing_mode', 'signature_svg', 'signature_hash'],
                fn (string $col) => Schema::hasColumn('electronic_review_signers', $col)
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });

        Schema::table('progress_review_drafts', function (Blueprint $table): void {
            if (Schema::hasColumn('progress_review_drafts', 'review_appointment_id')) {
                if (Schema::hasIndex('progress_review_drafts', 'prd_review_appt_idx')) {
                    $table->dropIndex('prd_review_appt_idx');
                } elseif (Schema::hasIndex('progress_review_drafts', 'progress_review_drafts_review_appointment_id_index')) {
                    $table->dropIndex('progress_review_drafts_review_appointment_id_index');
                }
                $table->dropColumn('review_appointment_id');
            }
        });

        Schema::table('smart_actions', function (Blueprint $table): void {
            if (Schema::hasIndex('smart_actions', 'smart_actions_apprentice_number_unique')) {
                $table->dropUnique('smart_actions_apprentice_number_unique');
            }
            if (Schema::hasIndex('smart_actions', 'smart_actions_apprentice_token_unique')) {
                $table->dropUnique('smart_actions_apprentice_token_unique');
            }
            $drops = array_values(array_filter(
                ['action_number', 'creation_token'],
                fn (string $col) => Schema::hasColumn('smart_actions', $col)
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });

        Schema::table('apprentices', function (Blueprint $table): void {
            if (Schema::hasColumn('apprentices', 'next_action_number')) {
                $table->dropColumn('next_action_number');
            }
        });
    }
};
