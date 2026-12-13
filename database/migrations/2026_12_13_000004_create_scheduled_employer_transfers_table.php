<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_employer_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('apprentice_id')->constrained('apprentices')->cascadeOnDelete();
            $table->foreignId('from_employer_id')->nullable()->constrained('employers')->nullOnDelete();
            $table->foreignId('to_employer_id')->constrained('employers')->cascadeOnDelete();
            $table->date('effective_on');
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'effective_on'], 'sched_emp_trans_status_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_employer_transfers');
    }
};
