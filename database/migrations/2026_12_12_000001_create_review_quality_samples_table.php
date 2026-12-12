<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('review_quality_samples')) {
            return;
        }

        Schema::create('review_quality_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('signed_review_record_id')->constrained('signed_review_records')->restrictOnDelete();
            $table->uuid('packet_id');
            $table->foreignId('checker_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('sampled_at');
            $table->string('finding', 32);
            $table->text('notes');
            $table->text('follow_up')->nullable();
            $table->foreignId('follow_up_owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('follow_up_due')->nullable();
            $table->timestamps();

            $table->index(['signed_review_record_id', 'sampled_at'], 'rqs_record_sampled_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_quality_samples');
    }
};
