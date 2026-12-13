<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('scheduled_employer_transfers')) {
            if (! Schema::hasIndex('scheduled_employer_transfers', 'sched_emp_trans_status_date_idx')
                && DB::table('scheduled_employer_transfers')->count() === 0) {
                Schema::drop('scheduled_employer_transfers');
            } else {
                return;
            }
        }

        Schema::create('scheduled_employer_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('apprentice_id')->constrained('apprentices', 'id', 'set_apprentice_fk')->cascadeOnDelete();
            $table->foreignId('from_employer_id')->nullable()->constrained('employers', 'id', 'set_from_emp_fk')->nullOnDelete();
            $table->foreignId('to_employer_id')->constrained('employers', 'id', 'set_to_emp_fk')->cascadeOnDelete();
            $table->date('effective_on');
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->foreignId('created_by')->constrained('users', 'id', 'set_created_by_fk')->cascadeOnDelete();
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
