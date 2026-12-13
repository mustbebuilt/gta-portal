<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_configurable_targets', function (Blueprint $table): void {
            $table->id();
            $table->string('metric_key', 64)->unique();
            $table->string('label', 120);
            $table->decimal('target_value', 6, 2);
            $table->decimal('amber_floor', 6, 2)->nullable();
            $table->string('direction', 16)->default('min');
            $table->string('unit', 16)->default('%');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->json('history')->nullable();
            $table->timestamps();
        });

        Schema::create('saved_report_filters', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('report_key', 64);
            $table->string('name', 120);
            $table->json('filters');
            $table->timestamps();
            $table->index(['user_id', 'report_key']);
        });

        Schema::create('management_report_commentaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('management_pack_id')->nullable()->constrained('management_packs')->cascadeOnDelete();
            $table->string('period_key', 32);
            $table->string('area_key', 64);
            $table->text('reason_for_change');
            $table->text('action_text');
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->date('expected_improvement_date');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->json('history')->nullable();
            $table->timestamps();
            $table->index(['period_key', 'area_key']);
            $table->index(['management_pack_id', 'area_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('management_report_commentaries');
        Schema::dropIfExists('saved_report_filters');
        Schema::dropIfExists('report_configurable_targets');
    }
};
