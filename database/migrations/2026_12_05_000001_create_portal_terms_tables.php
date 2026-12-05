<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_terms_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('version', 40)->unique();
            $table->date('effective_date');
            $table->longText('body');
            $table->string('body_hash', 64);
            $table->string('state', 20)->default('Draft');
            $table->boolean('enabled')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('portal_terms_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('terms_version_id');
            $table->foreign('terms_version_id')->references('id')->on('portal_terms_versions')->cascadeOnDelete();
            $table->string('version', 40);
            $table->string('body_hash', 64);
            $table->string('decision', 20);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('decided_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'terms_version_id', 'decided_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('terms_locked_at')->nullable()->after('auth_version');
            $table->uuid('terms_locked_version_id')->nullable()->after('terms_locked_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['terms_locked_at', 'terms_locked_version_id']);
        });
        Schema::dropIfExists('portal_terms_decisions');
        Schema::dropIfExists('portal_terms_versions');
    }
};
