<?php

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\User;
use App\Support\DeliveryPlan;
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
        $templatesByProgrammeId = [];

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

            $data['source_approval_ref'] = 'GTA-STG-01-2026-12-09';
            $newHash = Rpl68::templateHash($data);
            $templatesByProgrammeId[$programme->id] = $data;

            DB::transaction(function () use ($programme, $data, $newHash, $actorId): void {
                $row = ProgrammeSetupTemplate68::where('programme_id', $programme->id)->lockForUpdate()->first();
                if ($row && $row->source_hash === $newHash) {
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

                // Reconcile open Draft setups so they inherit the cleaned live template references cleanly.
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

        // Audibly reconcile existing IndividualDeliveryPlan rows that still contain staging/importer placeholder text.
        // Preserves approved hours, block dates, task deadlines, historical snapshots, and all signed review PDFs/evidence.
        if (! Schema::hasTable('individual_delivery_plans') || ! $templatesByProgrammeId) {
            return;
        }

        $refFields = ['source_ref', 'ksb_ref', 'qualifications_ref', 'release_ref'];

        IndividualDeliveryPlan::query()->orderBy('id')->chunkById(100, function ($plans) use ($templatesByProgrammeId, $refFields, $actorId): void {
            foreach ($plans as $plan) {
                $draftDetails = $plan->draft['details'] ?? null;
                $approvedDetails = $plan->approved['details'] ?? null;
                $draftHas = DeliveryPlan::hasStagingPlaceholderDetails($draftDetails);
                $approvedHas = DeliveryPlan::hasStagingPlaceholderDetails($approvedDetails);
                if (! $draftHas && ! $approvedHas) {
                    continue;
                }

                $apprentice = Apprentice::find($plan->apprentice_id);
                if (! $apprentice || ! isset($templatesByProgrammeId[$apprentice->programme_id])) {
                    continue;
                }
                $template = $templatesByProgrammeId[$apprentice->programme_id];

                DB::transaction(function () use ($plan, $template, $refFields, $actorId): void {
                    $locked = IndividualDeliveryPlan::whereKey($plan->id)->lockForUpdate()->first();
                    if (! $locked) {
                        return;
                    }

                    $changed = false;
                    $beforeApproved = $locked->approved;
                    $draft = $locked->draft ?? [];
                    $approved = $locked->approved;

                    if (is_array($draft['details'] ?? null)) {
                        foreach ($refFields as $field) {
                            if (DeliveryPlan::containsStagingPlaceholder($draft['details'][$field] ?? null) && ! empty($template[$field])) {
                                $draft['details'][$field] = $template[$field];
                                $changed = true;
                            }
                        }
                    }

                    if (is_array($approved['details'] ?? null)) {
                        $approvedChanged = false;
                        foreach ($refFields as $field) {
                            if (DeliveryPlan::containsStagingPlaceholder($approved['details'][$field] ?? null) && ! empty($template[$field])) {
                                $approved['details'][$field] = $template[$field];
                                $approvedChanged = true;
                                $changed = true;
                            }
                        }
                        if ($approvedChanged) {
                            unset($approved['hash']);
                            if (isset($approved['draft_hash']) && is_array($draft) && $draft !== []) {
                                $approved['draft_hash'] = DeliveryPlan::draftHash($draft);
                            }
                            $approved['hash'] = hash('sha256', json_encode($approved, JSON_THROW_ON_ERROR));
                        }
                    }

                    if (! $changed) {
                        return;
                    }

                    $locked->draft = $draft;
                    $locked->approved = $approved;
                    $locked->version = ($locked->version ?? 0) + 1;
                    $locked->history = [
                        ...($locked->history ?? []),
                        [
                            'event' => 'stg01_references_reconciled',
                            'by' => $actorId ?? 0,
                            'at' => now()->toIso8601String(),
                            'before' => $beforeApproved,
                            'approved_hash' => $approved['hash'] ?? null,
                        ],
                    ];
                    $locked->save();

                    if ($actorId && Schema::hasTable('learning_events')) {
                        DB::table('learning_events')->insert([
                            'user_id' => $actorId,
                            'apprentice_id' => $locked->apprentice_id,
                            'kind' => 'delivery_plan',
                            'record_id' => $locked->id,
                            'event' => 'stg01_references_reconciled',
                            'created_at' => now(),
                        ]);
                    }
                });
            }
        });
    }

    public function down(): void
    {
        // Controlled template & delivery plan reconciliation preserves history and is intentionally non-destructive.
    }
};
