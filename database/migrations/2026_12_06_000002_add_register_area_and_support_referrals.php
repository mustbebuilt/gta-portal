<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('support_concerns', 'register_area')) {
            Schema::table('support_concerns', function (Blueprint $table): void {
                $table->string('register_area', 20)->nullable()->after('other_code')->index();
            });
        }

        if (! Schema::hasColumn('support_marker_schedules71', 'register_area')) {
            Schema::table('support_marker_schedules71', function (Blueprint $table): void {
                $table->string('register_area', 20)->nullable()->after('profile_marker_code')->index();
            });
        }

        if (! Schema::hasColumn('apprentice_markers', 'register_area')) {
            Schema::table('apprentice_markers', function (Blueprint $table): void {
                $table->string('register_area', 20)->nullable()->after('code')->index();
            });
        }

        if (! Schema::hasTable('support_referrals')) {
            Schema::create('support_referrals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('apprentice_id')->constrained('apprentices')->cascadeOnDelete();
                $table->foreignId('referred_by')->constrained('users');
                $table->text('reason');
                $table->string('status', 32)->default('pending');
                $table->text('outcome_note')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users');
                $table->timestamp('reviewed_at')->nullable();
                $table->foreignId('support_plan_id')->nullable()->constrained('support_plans')->nullOnDelete();
                $table->foreignId('support_concern_id')->nullable()->constrained('support_concerns')->nullOnDelete();
                $table->string('request_token', 64)->unique();
                $table->unsignedInteger('version')->default(1);
                $table->json('history')->nullable();
                $table->timestamps();

                $table->index(['apprentice_id', 'status']);
                $table->index('status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_referrals');

        if (Schema::hasColumn('apprentice_markers', 'register_area')) {
            Schema::table('apprentice_markers', function (Blueprint $table): void {
                $table->dropIndex(['register_area']);
                $table->dropColumn('register_area');
            });
        }

        if (Schema::hasColumn('support_marker_schedules71', 'register_area')) {
            Schema::table('support_marker_schedules71', function (Blueprint $table): void {
                $table->dropIndex(['register_area']);
                $table->dropColumn('register_area');
            });
        }

        if (Schema::hasColumn('support_concerns', 'register_area')) {
            Schema::table('support_concerns', function (Blueprint $table): void {
                $table->dropIndex(['register_area']);
                $table->dropColumn('register_area');
            });
        }
    }
};
