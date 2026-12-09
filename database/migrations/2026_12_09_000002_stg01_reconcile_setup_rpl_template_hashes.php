<?php

use App\Models\IndividualDeliveryPlan;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\TrainingPlanWorkspace;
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
        if (! Schema::hasTable('training_plan_workspaces') || ! Schema::hasTable('programme_setup_templates68')) {
            return;
        }

        $actorId = User::whereIn('role', ['admin', 'ceo'])->where('active', true)->orderBy('id')->value('id');

        TrainingPlanWorkspace::query()
            ->whereNotNull('setup_rpl')
            ->orderBy('id')
            ->chunkById(100, function ($workspaces) use ($actorId): void {
                foreach ($workspaces as $workspace) {
                    $setup = $workspace->setup_rpl;
                    if (! is_array($setup) || empty($setup['template_id']) || empty($setup['template_hash'])) {
                        continue;
                    }

                    $template = ProgrammeSetupTemplate68::find((int) $setup['template_id']);
                    if (! $template || ! $template->active || ! Rpl68::templateMatches($template)) {
                        continue;
                    }

                    if ($setup['template_hash'] === $template->source_hash) {
                        continue;
                    }

                    // Only rebind when the template's baseline hours and KSB count are unchanged
                    // (i.e. text-only STG-01 reference reconciliation, never silent hours changes).
                    $calc = $setup['calculation'] ?? [];
                    $templateHours = (float) ($template->template['full_hours'] ?? 0);
                    $templateKsbCount = count($template->template['ksbs'] ?? []);
                    if (abs((float) ($calc['original_hours'] ?? -1) - $templateHours) > 0.001
                        || (int) ($calc['ksb_count'] ?? -1) !== $templateKsbCount) {
                        continue;
                    }

                    DB::transaction(function () use ($workspace, $template, $actorId): void {
                        $lockedWorkspace = TrainingPlanWorkspace::whereKey($workspace->id)->lockForUpdate()->first();
                        if (! $lockedWorkspace || ! is_array($lockedWorkspace->setup_rpl)) {
                            return;
                        }

                        $setup = $lockedWorkspace->setup_rpl;
                        if (($setup['template_hash'] ?? null) === $template->source_hash) {
                            return;
                        }

                        $oldBinding = Rpl68::hash($setup);
                        $setup['template_hash'] = $template->source_hash;
                        $setup['template_version'] = $template->version;
                        $newBinding = Rpl68::hash($setup);

                        $lockedWorkspace->setup_rpl = $setup;
                        $lockedWorkspace->save();

                        if (! Schema::hasTable('individual_delivery_plans')) {
                            return;
                        }

                        $plan = IndividualDeliveryPlan::where('apprentice_id', $lockedWorkspace->apprentice_id)
                            ->lockForUpdate()
                            ->first();
                        if (! $plan) {
                            return;
                        }

                        $draft = $plan->draft ?? [];
                        $approved = $plan->approved;
                        $beforeApproved = $approved;
                        $planChanged = false;

                        if (is_array($draft) && ($draft['rpl_binding'] ?? null) === $oldBinding) {
                            $draft['rpl_binding'] = $newBinding;
                            $planChanged = true;
                        }

                        if (is_array($approved) && ($approved['rpl_binding'] ?? null) === $oldBinding) {
                            $approved['rpl_binding'] = $newBinding;
                            unset($approved['hash']);
                            if (isset($approved['draft_hash']) && is_array($draft) && $draft !== []) {
                                $approved['draft_hash'] = DeliveryPlan::draftHash($draft);
                            }
                            $approved['hash'] = hash('sha256', json_encode($approved, JSON_THROW_ON_ERROR));
                            $planChanged = true;
                        }

                        if (! $planChanged) {
                            return;
                        }

                        $plan->draft = $draft;
                        $plan->approved = $approved;
                        $plan->version = ($plan->version ?? 0) + 1;
                        $plan->history = [
                            ...($plan->history ?? []),
                            [
                                'event' => 'stg01_rpl_binding_reconciled',
                                'by' => $actorId ?? 0,
                                'at' => now()->toIso8601String(),
                                'before' => $beforeApproved,
                                'approved_hash' => $approved['hash'] ?? null,
                            ],
                        ];
                        $plan->save();

                        if ($actorId && Schema::hasTable('learning_events')) {
                            DB::table('learning_events')->insert([
                                'user_id' => $actorId,
                                'apprentice_id' => $plan->apprentice_id,
                                'kind' => 'delivery_plan',
                                'record_id' => $plan->id,
                                'event' => 'stg01_rpl_binding_reconciled',
                                'created_at' => now(),
                            ]);
                        }
                    });
                }
            });
    }

    public function down(): void
    {
        // Controlled reconciliation preserves history and is intentionally non-destructive.
    }
};
