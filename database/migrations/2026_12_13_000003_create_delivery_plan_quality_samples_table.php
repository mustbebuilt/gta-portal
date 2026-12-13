<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_plan_quality_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('individual_delivery_plan_id')->constrained('individual_delivery_plans')->cascadeOnDelete();
            $table->foreignId('apprentice_id')->constrained('apprentices')->cascadeOnDelete();
            $table->string('plan_hash', 64);
            $table->foreignId('sampled_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('sampled_at');
            $table->string('finding', 32);
            $table->text('notes')->nullable();
            $table->text('follow_up_action')->nullable();
            $table->timestamps();

            $table->index(['apprentice_id', 'sampled_at'], 'dpqs_apprentice_sampled_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_plan_quality_samples');
    }
};
