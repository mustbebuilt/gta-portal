<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('delivery_plan_quality_samples')) {
            if (DB::table('delivery_plan_quality_samples')->count() === 0) {
                Schema::drop('delivery_plan_quality_samples');
            } else {
                return;
            }
        }

        Schema::create('delivery_plan_quality_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('individual_delivery_plan_id')->constrained('individual_delivery_plans', 'id', 'dpqs_plan_id_fk')->cascadeOnDelete();
            $table->foreignId('apprentice_id')->constrained('apprentices', 'id', 'dpqs_apprentice_id_fk')->cascadeOnDelete();
            $table->string('plan_hash', 64);
            $table->foreignId('sampled_by')->constrained('users', 'id', 'dpqs_sampled_by_fk')->cascadeOnDelete();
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
