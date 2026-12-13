<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vocational_fs_examples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('apprentice_id')->constrained('apprentices')->restrictOnDelete();
            $table->foreignId('training_session_id')->constrained('training_sessions')->restrictOnDelete();
            $table->string('subject', 16);
            $table->date('session_date');
            $table->unsignedSmallInteger('block_number')->nullable();
            $table->string('block_title', 250)->nullable();
            $table->string('vocational_subject', 250)->nullable();
            $table->text('example_text');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 32)->default('active');
            $table->json('history');
            $table->timestamps();
            $table->unique(['apprentice_id', 'training_session_id', 'subject'], 'vocational_fs_apprentice_session_subject_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vocational_fs_examples');
    }
};
