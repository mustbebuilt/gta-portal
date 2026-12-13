<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_pdf_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('electronic_review_packet_id')->index();
            $table->foreignId('signed_review_record_id')->constrained('signed_review_records')->restrictOnDelete();
            $table->foreignId('apprentice_id')->constrained('apprentices')->restrictOnDelete();
            $table->string('recipient_role', 20);
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recipient_email', 254)->nullable();
            $table->string('delivery_key', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->text('hold_reason')->nullable();
            $table->string('provider_message_id', 191)->nullable();
            $table->string('pdf_sha256', 64);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('electronic_review_reminders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('electronic_review_packet_id')->index();
            $table->string('recipient_role', 20);
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stage', 30);
            $table->string('reminder_key', 64)->unique();
            $table->string('status', 20)->default('sent');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('electronic_review_reminders');
        Schema::dropIfExists('review_pdf_deliveries');
    }
};
