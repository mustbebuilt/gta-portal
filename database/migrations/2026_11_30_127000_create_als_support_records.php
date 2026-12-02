<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('als_support_records', function (Blueprint $table): void {
            $table->foreignId('support_plan_id')->primary()->constrained()->restrictOnDelete();
            $table->unsignedInteger('version')->default(0);
            $table->longText('details');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('als_support_records');
    }
};
