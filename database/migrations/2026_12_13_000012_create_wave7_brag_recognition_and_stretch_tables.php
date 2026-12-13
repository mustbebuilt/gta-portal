<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('apprentice_brag_recognitions')) {
            Schema::create('apprentice_brag_recognitions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('apprentice_id')->constrained('apprentices', 'id', 'abr_apprentice_fk')->cascadeOnDelete();
                $table->string('rating', 16);
                $table->string('previous_rating', 16)->nullable();
                $table->string('source', 32);
                $table->foreignId('confirmed_by')->nullable()->constrained('users', 'id', 'abr_confirmed_by_fk')->nullOnDelete();
                $table->date('effective_date');
                $table->text('reason')->nullable();
                $table->json('evidence_items')->nullable();
                $table->boolean('milestone_preserved')->default(false);
                $table->boolean('revisit_at_next_review')->default(false);
                $table->boolean('is_current')->default(true);
                $table->unsignedInteger('version')->default(1);
                $table->json('history')->nullable();
                $table->timestamps();

                $table->index(['apprentice_id', 'is_current'], 'abr_app_current_idx');
                $table->index(['apprentice_id', 'effective_date'], 'abr_app_date_idx');
            });
        }

        if (! Schema::hasTable('programme_stretch_challenges')) {
            Schema::create('programme_stretch_challenges', function (Blueprint $table): void {
                $table->id();
                $table->string('programme_key', 40);
                $table->string('standard_code', 20);
                $table->string('standard_version', 20);
                $table->string('code', 40)->unique('psc_code_uniq');
                $table->string('title', 200);
                $table->text('prompt');
                $table->json('ksb_codes');
                $table->text('higher_grade_criteria');
                $table->boolean('active')->default(true);
                $table->timestamps();

                $table->index(['programme_key', 'active'], 'psc_prog_active_idx');
            });
        }

        if (! Schema::hasTable('apprentice_stretch_assignments')) {
            Schema::create('apprentice_stretch_assignments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('apprentice_id')->constrained('apprentices', 'id', 'asa_apprentice_fk')->cascadeOnDelete();
                $table->foreignId('challenge_id')->constrained('programme_stretch_challenges', 'id', 'asa_challenge_fk')->restrictOnDelete();
                $table->foreignId('offered_by')->constrained('users', 'id', 'asa_offered_by_fk')->restrictOnDelete();
                $table->string('offered_at_brag', 16);
                $table->string('status', 24)->default('Offered');
                $table->date('agreed_due_date')->nullable();
                $table->string('decline_note', 500)->nullable();
                $table->text('submission_text')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->text('tutor_feedback')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users', 'id', 'asa_reviewed_by_fk')->nullOnDelete();
                $table->timestamp('completed_at')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->json('history')->nullable();
                $table->timestamps();

                $table->index(['apprentice_id', 'status'], 'asa_app_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('apprentice_stretch_assignments');
        Schema::dropIfExists('programme_stretch_challenges');
        Schema::dropIfExists('apprentice_brag_recognitions');
    }
};
