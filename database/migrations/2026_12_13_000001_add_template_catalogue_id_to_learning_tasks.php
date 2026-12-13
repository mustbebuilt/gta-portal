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
            if (! Schema::hasColumn('learning_tasks', 'template_catalogue_id')) {
                $table->string('template_catalogue_id', 32)->nullable()->after('template_kind');
            }
            if (! Schema::hasIndex('learning_tasks', 'learning_tasks_apprentice_status_due_idx')) {
                $table->index(['apprentice_id', 'status', 'due_date'], 'learning_tasks_apprentice_status_due_idx');
            }
        });

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("UPDATE learning_tasks SET template_catalogue_id = LEFT(JSON_UNQUOTE(JSON_EXTRACT(template, '$.catalogueId')), 32) WHERE template IS NOT NULL AND template_catalogue_id IS NULL");
        } else {
            DB::table('learning_tasks')->orderBy('id')->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $tpl = is_string($row->template) ? json_decode($row->template, true) : $row->template;
                    if (! is_array($tpl) || ! isset($tpl['catalogueId'])) {
                        continue;
                    }
                    DB::table('learning_tasks')->where('id', $row->id)->update([
                        'template_catalogue_id' => substr((string) $tpl['catalogueId'], 0, 32),
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('learning_tasks', function (Blueprint $table) {
            if (Schema::hasIndex('learning_tasks', 'learning_tasks_apprentice_status_due_idx')) {
                $table->dropIndex('learning_tasks_apprentice_status_due_idx');
            }
            if (Schema::hasColumn('learning_tasks', 'template_catalogue_id')) {
                $table->dropColumn('template_catalogue_id');
            }
        });
    }
};
