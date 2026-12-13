<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('progress_review_drafts', function (Blueprint $table) {
            if (! Schema::hasColumn('progress_review_drafts', 'draft_token')) {
                $table->string('draft_token', 64)->nullable()->after('author_id');
            }
            $table->unique(['apprentice_id', 'draft_token'], 'prd_apprentice_draft_token_unique');
        });
    }

    public function down(): void
    {
        Schema::table('progress_review_drafts', function (Blueprint $table) {
            $table->dropUnique('prd_apprentice_draft_token_unique');
            if (Schema::hasColumn('progress_review_drafts', 'draft_token')) {
                $table->dropColumn('draft_token');
            }
        });
    }
};
