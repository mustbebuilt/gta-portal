<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('historical_retention_imports')) {
            Schema::create('historical_retention_imports', function (Blueprint $table) {
                $table->id();
                $table->uuid('batch_uuid')->unique();
                $table->string('source_reference', 200);
                $table->string('filename', 255);
                $table->char('file_sha256', 64);
                $table->date('date_from')->nullable();
                $table->date('date_to')->nullable();
                $table->json('mapping')->nullable();
                $table->string('status', 24)->default('applied');
                $table->json('row_counts')->nullable();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('applied_at')->nullable();
                $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('historical_retention_observations')) {
            Schema::create('historical_retention_observations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('import_id')->constrained('historical_retention_imports')->cascadeOnDelete();
                $table->foreignId('apprentice_id')->nullable()->constrained('apprentices')->nullOnDelete();
                $table->string('episode_reference', 64);
                $table->string('observation_type', 32)->default('episode_outcome');
                $table->date('effective_date');
                $table->date('evidence_available_date')->nullable();
                $table->string('outcome_status', 32)->nullable();
                $table->string('programme_label', 150)->nullable();
                $table->string('employment_status', 24)->default('unknown');
                $table->date('employment_loss_date')->nullable();
                $table->string('support_marker_flag', 16)->default('unknown');
                $table->string('age_band', 16)->default('unknown');
                $table->unsignedTinyInteger('imd_decile')->nullable();
                $table->string('imd_band', 24)->default('unmatched');
                $table->string('imd_lookup_version', 40)->nullable();
                $table->string('primary_reason', 64)->nullable();
                $table->string('sub_reason', 80)->nullable();
                $table->foreignId('last_employer_id')->nullable()->constrained('employers')->nullOnDelete();
                $table->string('last_employer_raw', 200)->nullable();
                $table->unsignedTinyInteger('pre_exit_score')->nullable();
                $table->json('aggregate_payload')->nullable();
                $table->char('row_hash', 64);
                $table->string('status', 24)->default('active');
                $table->timestamps();

                $table->index(['episode_reference', 'observation_type', 'effective_date'], 'hro_episode_type_date_idx');
                $table->index(['import_id', 'status'], 'hro_import_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('historical_retention_observations');
        Schema::dropIfExists('historical_retention_imports');
    }
};
