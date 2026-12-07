<?php

use App\Models\ApprenticeSetupDraft68;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\User;
use App\Support\Rpl68;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('programme_setup_templates68') || ! Schema::hasTable('programmes')) {
            return;
        }

        $files = [
            'ST0499_v1.3_autocare.json',
            'ST0068_v1.5_heavy-vehicle.json',
            'ST0403_v1.3_panel.json',
            'ST0448_v1.2_paint.json',
        ];

        $actorId = User::whereIn('role', ['admin', 'ceo'])->where('active', true)->orderBy('id')->value('id');

        foreach ($files as $filename) {
            $path = resource_path('data/setup68-templates/'.$filename);
            if (! is_file($path)) {
                continue;
            }
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $stdCode = $data['standard_code'] ?? null;
            $stdVer = $data['standard_version'] ?? null;
            if (! $stdCode || ! $stdVer) {
                continue;
            }

            $programme = Programme::where('standard_code', $stdCode)
                ->where('version', $stdVer)
                ->where('active', true)
                ->first();
            if (! $programme) {
                continue;
            }

            $data['source_approval_ref'] = 'GTA-Patch-05.1-2026-12-07';
            $newHash = Rpl68::templateHash($data);

            DB::transaction(function () use ($programme, $data, $newHash, $actorId): void {
                $row = ProgrammeSetupTemplate68::where('programme_id', $programme->id)->lockForUpdate()->first();
                if ($row && $row->source_hash === $newHash && (float) ($row->template['full_hours'] ?? 0) === (float) ($data['full_hours'] ?? 0)) {
                    return;
                }

                $row ??= new ProgrammeSetupTemplate68(['programme_id' => $programme->id]);
                $row->template = $data;
                $row->source_hash = $newHash;
                $row->version = $row->exists ? $row->version + 1 : 1;
                $row->active = true;
                $row->save();

                if ($actorId && Schema::hasTable('setup_template_events68')) {
                    DB::table('setup_template_events68')->insert([
                        'actor_id' => $actorId,
                        'template_id' => $row->id,
                        'version' => $row->version,
                        'source_hash' => $row->source_hash,
                        'created_at' => now(),
                    ]);
                }

                // Reconcile open Draft setups referencing this template so they pick up the approved 626.50h baseline cleanly.
                if (Schema::hasTable('apprentice_setup_drafts68')) {
                    ApprenticeSetupDraft68::where('state', 'Draft')->get()->each(function (ApprenticeSetupDraft68 $draft) use ($row, $newHash): void {
                        $payload = $draft->payload ?? [];
                        if ((int) ($payload['programme']['template_id'] ?? 0) === (int) $row->id
                            && ($payload['programme']['template_hash'] ?? null) !== $newHash) {
                            $payload['programme']['template_hash'] = $newHash;
                            $draft->payload = $payload;
                            $draft->version++;
                            $draft->save();
                        }
                    });
                }
            });
        }
    }

    public function down(): void
    {
        // Controlled template sync preserves history and is intentionally non-destructive.
    }
};
