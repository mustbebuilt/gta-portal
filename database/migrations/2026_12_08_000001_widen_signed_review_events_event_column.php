<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signed_review_events', function (Blueprint $table): void {
            // 'electronic_signatures_confirmed' is 31 chars; original VARCHAR(30) threw MySQL 1406 HTTP 500 on confirm.
            $table->string('event', 64)->change();
        });
    }

    public function down(): void
    {
        Schema::table('signed_review_events', function (Blueprint $table): void {
            $table->string('event', 30)->change();
        });
    }
};
