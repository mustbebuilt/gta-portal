<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * GTA final instructions (A2): a Manager may nominate an apprentice for Blue; only the Tutor confirms it.
 * Additive table; identifiers kept short for MySQL's 64-character limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('brag_blue_nominations')) {
            return;
        }
        Schema::create('brag_blue_nominations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('apprentice_id')->constrained('apprentices', 'id', 'bbn_apprentice_fk')->cascadeOnDelete();
            $table->foreignId('nominated_by')->constrained('users', 'id', 'bbn_nominator_fk')->restrictOnDelete();
            $table->json('evidence_items');
            $table->text('note');
            $table->string('status', 16)->default('Pending');
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'bbn_decider_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedBigInteger('recognition_id')->nullable();
            $table->timestamps();
            $table->index(['apprentice_id', 'status'], 'bbn_apprentice_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brag_blue_nominations');
    }
};
