<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * GTA final instructions (Patches 08/08.1): paper progress reviews use the same PDF distribution and optional
 * quality sampling as electronic reviews. Paper records have no electronic packet, so the packet references
 * become nullable. Additive and reversible; no data is changed or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('review_pdf_deliveries') && Schema::hasColumn('review_pdf_deliveries', 'electronic_review_packet_id')) {
            Schema::table('review_pdf_deliveries', function (Blueprint $table): void {
                $table->uuid('electronic_review_packet_id')->nullable()->change();
            });
        }
        if (Schema::hasTable('review_quality_samples') && Schema::hasColumn('review_quality_samples', 'packet_id')) {
            Schema::table('review_quality_samples', function (Blueprint $table): void {
                $table->uuid('packet_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Leave the columns nullable: paper rows without a packet may exist and must not be lost.
    }
};
