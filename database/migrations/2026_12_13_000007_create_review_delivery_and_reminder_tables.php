<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('review_pdf_deliveries')
            && ! Schema::hasIndex('review_pdf_deliveries', 'rpd_key_uniq')
            && ! Schema::hasIndex('review_pdf_deliveries', 'review_pdf_deliveries_delivery_key_unique')
            && DB::table('review_pdf_deliveries')->count() === 0) {
            Schema::drop('review_pdf_deliveries');
        }

        if (! Schema::hasTable('review_pdf_deliveries')) {
            Schema::create('review_pdf_deliveries', function (Blueprint $table): void {
                $table->id();
                $table->uuid('electronic_review_packet_id')->index('rpd_packet_idx');
                $table->foreignId('signed_review_record_id')->constrained('signed_review_records', 'id', 'rpd_signed_rec_fk')->restrictOnDelete();
                $table->foreignId('apprentice_id')->constrained('apprentices', 'id', 'rpd_apprentice_fk')->restrictOnDelete();
                $table->string('recipient_role', 20);
                $table->foreignId('recipient_user_id')->nullable()->constrained('users', 'id', 'rpd_user_fk')->nullOnDelete();
                $table->string('recipient_email', 254)->nullable();
                $table->string('delivery_key', 64)->unique('rpd_key_uniq');
                $table->string('status', 20)->default('pending');
                $table->text('hold_reason')->nullable();
                $table->string('provider_message_id', 191)->nullable();
                $table->string('pdf_sha256', 64);
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('sent_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('electronic_review_reminders')
            && ! Schema::hasIndex('electronic_review_reminders', 'err_key_uniq')
            && ! Schema::hasIndex('electronic_review_reminders', 'electronic_review_reminders_reminder_key_unique')
            && DB::table('electronic_review_reminders')->count() === 0) {
            Schema::drop('electronic_review_reminders');
        }

        if (! Schema::hasTable('electronic_review_reminders')) {
            Schema::create('electronic_review_reminders', function (Blueprint $table): void {
                $table->id();
                $table->uuid('electronic_review_packet_id')->index('err_packet_idx');
                $table->string('recipient_role', 20);
                $table->foreignId('recipient_user_id')->nullable()->constrained('users', 'id', 'err_user_fk')->nullOnDelete();
                $table->string('stage', 30);
                $table->string('reminder_key', 64)->unique('err_key_uniq');
                $table->string('status', 20)->default('sent');
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('electronic_review_reminders');
        Schema::dropIfExists('review_pdf_deliveries');
    }
};
