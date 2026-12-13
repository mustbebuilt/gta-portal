<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vocational_fs_examples')
            && ! Schema::hasIndex('vocational_fs_examples', 'vocational_fs_apprentice_session_subject_unique')
            && DB::table('vocational_fs_examples')->count() === 0) {
            Schema::drop('vocational_fs_examples');
        }

        if (! Schema::hasTable('vocational_fs_examples')) {
            Schema::create('vocational_fs_examples', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('apprentice_id')->constrained('apprentices', 'id', 'vfse_apprentice_fk')->restrictOnDelete();
                $table->foreignId('training_session_id')->constrained('training_sessions', 'id', 'vfse_session_fk')->restrictOnDelete();
                $table->string('subject', 16);
                $table->date('session_date');
                $table->unsignedSmallInteger('block_number')->nullable();
                $table->string('block_title', 250)->nullable();
                $table->string('vocational_subject', 250)->nullable();
                $table->text('example_text');
                $table->foreignId('recorded_by')->constrained('users', 'id', 'vfse_recorded_by_fk')->restrictOnDelete();
                $table->string('status', 32)->default('active');
                $table->json('history');
                $table->timestamps();
                $table->unique(['apprentice_id', 'training_session_id', 'subject'], 'vocational_fs_apprentice_session_subject_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vocational_fs_examples');
    }
};
