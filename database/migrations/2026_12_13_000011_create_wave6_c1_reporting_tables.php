<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('report_configurable_targets')
            && ! Schema::hasIndex('report_configurable_targets', 'rct_metric_uniq')
            && ! Schema::hasIndex('report_configurable_targets', 'report_configurable_targets_metric_key_unique')
            && DB::table('report_configurable_targets')->count() === 0) {
            Schema::drop('report_configurable_targets');
        }

        if (! Schema::hasTable('report_configurable_targets')) {
            Schema::create('report_configurable_targets', function (Blueprint $table): void {
                $table->id();
                $table->string('metric_key', 64)->unique('rct_metric_uniq');
                $table->string('label', 120);
                $table->decimal('target_value', 6, 2);
                $table->decimal('amber_floor', 6, 2)->nullable();
                $table->string('direction', 16)->default('min');
                $table->string('unit', 16)->default('%');
                $table->foreignId('updated_by')->nullable()->constrained('users', 'id', 'rct_updated_by_fk')->nullOnDelete();
                $table->text('reason')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->json('history')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('saved_report_filters')
            && ! Schema::hasIndex('saved_report_filters', 'srf_user_report_idx')
            && ! Schema::hasIndex('saved_report_filters', 'saved_report_filters_user_id_report_key_index')
            && DB::table('saved_report_filters')->count() === 0) {
            Schema::drop('saved_report_filters');
        }

        if (! Schema::hasTable('saved_report_filters')) {
            Schema::create('saved_report_filters', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users', 'id', 'srf_user_fk')->cascadeOnDelete();
                $table->string('report_key', 64);
                $table->string('name', 120);
                $table->json('filters');
                $table->timestamps();
                $table->index(['user_id', 'report_key'], 'srf_user_report_idx');
            });
        }

        if (Schema::hasTable('management_report_commentaries')
            && ! Schema::hasIndex('management_report_commentaries', 'mrc_pack_area_idx')
            && ! Schema::hasIndex('management_report_commentaries', 'management_report_commentaries_management_pack_id_area_key_index')
            && DB::table('management_report_commentaries')->count() === 0) {
            Schema::drop('management_report_commentaries');
        }

        if (! Schema::hasTable('management_report_commentaries')) {
            Schema::create('management_report_commentaries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('management_pack_id')->nullable()->constrained('management_packs', 'id', 'mrc_pack_fk')->cascadeOnDelete();
                $table->string('period_key', 32);
                $table->string('area_key', 64);
                $table->text('reason_for_change');
                $table->text('action_text');
                $table->foreignId('owner_id')->constrained('users', 'id', 'mrc_owner_fk')->restrictOnDelete();
                $table->date('expected_improvement_date');
                $table->foreignId('recorded_by')->constrained('users', 'id', 'mrc_recorded_by_fk')->restrictOnDelete();
                $table->unsignedInteger('version')->default(1);
                $table->json('history')->nullable();
                $table->timestamps();
                $table->index(['period_key', 'area_key'], 'mrc_period_area_idx');
                $table->index(['management_pack_id', 'area_key'], 'mrc_pack_area_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('management_report_commentaries');
        Schema::dropIfExists('saved_report_filters');
        Schema::dropIfExists('report_configurable_targets');
    }
};
