<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('support_concerns')) {
            Schema::table('support_concerns', function (Blueprint $table): void {
                if (! Schema::hasColumn('support_concerns', 'referral_type')) {
                    $table->string('referral_type', 40)->nullable()->after('other_code');
                }
                if (! Schema::hasColumn('support_concerns', 'urgency')) {
                    $table->string('urgency', 20)->nullable()->after('referral_type');
                }
                if (! Schema::hasColumn('support_concerns', 'action_taken')) {
                    $table->text('action_taken')->nullable()->after('urgency');
                }
                if (! Schema::hasColumn('support_concerns', 'referrer_status_note')) {
                    $table->string('referrer_status_note', 500)->nullable()->after('action_taken');
                }
                if (! Schema::hasColumn('support_concerns', 'request_token')) {
                    $table->string('request_token', 64)->nullable()->after('referrer_status_note');
                }
                if (! Schema::hasColumn('support_concerns', 'training_session_id')) {
                    $table->unsignedBigInteger('training_session_id')->nullable()->after('request_token');
                }
            });

            if (Schema::hasColumn('support_concerns', 'request_token') && ! Schema::hasIndex('support_concerns', 'sup_concerns_req_tok_idx')) {
                Schema::table('support_concerns', function (Blueprint $table): void {
                    $table->index('request_token', 'sup_concerns_req_tok_idx');
                });
            }
            if (Schema::hasColumn('support_concerns', 'training_session_id') && ! Schema::hasIndex('support_concerns', 'sup_concerns_sess_idx')) {
                Schema::table('support_concerns', function (Blueprint $table): void {
                    $table->index('training_session_id', 'sup_concerns_sess_idx');
                });
            }
        }

        if (! Schema::hasTable('support_weekly_meeting_entries')) {
            Schema::create('support_weekly_meeting_entries', function (Blueprint $table): void {
                $table->id();
                $table->date('meeting_date');
                $table->foreignId('apprentice_id')->constrained('apprentices')->cascadeOnDelete();
                $table->string('register_scope', 20);
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->unsignedBigInteger('owner_id')->nullable();
                $table->string('request_token', 64)->nullable();
                $table->json('agenda_reasons');
                $table->string('outcome_code', 40);
                $table->string('impact_rating', 30)->nullable();
                $table->date('next_review_date')->nullable();
                $table->date('action_due_date')->nullable();
                $table->unsignedBigInteger('support_shared_action_id')->nullable();
                $table->text('private_notes')->nullable();
                $table->string('shareable_summary', 1000)->nullable();
                $table->json('reminder_history')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->json('history')->nullable();
                $table->timestamps();

                $table->unique(['meeting_date', 'apprentice_id', 'register_scope'], 'swme_date_app_scope_uq');
                $table->index('request_token', 'swme_req_tok_idx');
                $table->index(['apprentice_id', 'meeting_date'], 'swme_app_date_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_weekly_meeting_entries');

        if (Schema::hasTable('support_concerns')) {
            if (Schema::hasIndex('support_concerns', 'sup_concerns_req_tok_idx')) {
                Schema::table('support_concerns', function (Blueprint $table): void {
                    $table->dropIndex('sup_concerns_req_tok_idx');
                });
            }
            if (Schema::hasIndex('support_concerns', 'sup_concerns_sess_idx')) {
                Schema::table('support_concerns', function (Blueprint $table): void {
                    $table->dropIndex('sup_concerns_sess_idx');
                });
            }
            $columns = array_values(array_filter([
                'referral_type',
                'urgency',
                'action_taken',
                'referrer_status_note',
                'request_token',
                'training_session_id',
            ], fn (string $col): bool => Schema::hasColumn('support_concerns', $col)));
            if ($columns !== []) {
                Schema::table('support_concerns', function (Blueprint $table) use ($columns): void {
                    $table->dropColumn($columns);
                });
            }
        }
    }
};
