<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('learning_tasks', 'template_kind')) {
                $table->string('template_kind', 32)->nullable()->after('status');
            }
            if (! Schema::hasColumn('learning_tasks', 'template_sha256')) {
                $table->char('template_sha256', 64)->nullable()->after('template_kind');
            }
            $table->index(['apprentice_id', 'status', 'template_kind'], 'learning_tasks_apprentice_status_kind_idx');
        });

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("UPDATE learning_tasks SET template_kind = LEFT(JSON_UNQUOTE(JSON_EXTRACT(template, '$.kind')), 32), template_sha256 = LEFT(JSON_UNQUOTE(JSON_EXTRACT(template, '$.sha256')), 64) WHERE template IS NOT NULL AND (template_kind IS NULL OR template_sha256 IS NULL)");
        } else {
            DB::table('learning_tasks')->orderBy('id')->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $tpl = is_string($row->template) ? json_decode($row->template, true) : $row->template;
                    if (! is_array($tpl)) {
                        continue;
                    }
                    $kind = isset($tpl['kind']) ? substr((string) $tpl['kind'], 0, 32) : null;
                    $sha = isset($tpl['sha256']) ? substr((string) $tpl['sha256'], 0, 64) : null;
                    DB::table('learning_tasks')->where('id', $row->id)->update([
                        'template_kind' => $kind,
                        'template_sha256' => $sha,
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('learning_tasks', function (Blueprint $table) {
            $table->dropIndex('learning_tasks_apprentice_status_kind_idx');
            if (Schema::hasColumn('learning_tasks', 'template_sha256')) {
                $table->dropColumn('template_sha256');
            }
            if (Schema::hasColumn('learning_tasks', 'template_kind')) {
                $table->dropColumn('template_kind');
            }
        });
    }
};
