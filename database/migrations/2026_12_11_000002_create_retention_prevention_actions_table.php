<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('retention_prevention_actions')) {
            return;
        }

        Schema::create('retention_prevention_actions', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('what_will_change');
            $table->string('primary_reason', 64);
            $table->string('sub_reason', 80)->nullable();
            $table->string('contributing_factor', 64)->nullable();
            $table->char('baseline_month', 7);
            $table->char('baseline_compare_month', 7);
            $table->unsignedBigInteger('scope_programme_id')->nullable();
            $table->unsignedBigInteger('scope_group_id')->nullable();
            $table->string('scope_label', 200);
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->date('due_date');
            $table->date('review_date');
            $table->text('success_criterion');
            $table->string('delivery_status', 32)->default('Planned');
            $table->timestamp('completed_at')->nullable();
            $table->string('review_decision', 32)->nullable();
            $table->text('review_result')->nullable();
            $table->text('review_evidence')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->json('history')->nullable();
            $table->timestamps();

            $table->index(['baseline_month', 'primary_reason'], 'rpa_month_reason_idx');
            $table->index(['scope_group_id', 'delivery_status'], 'rpa_group_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_prevention_actions');
    }
};
