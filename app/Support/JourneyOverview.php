<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\EmployerApprenticeGrant;
use App\Models\User;

/** Read-only presentation: plans are not achievements and appointments are not signed reviews. */
class JourneyOverview
{
    public static function allowed(User $user, Apprentice $a): bool
    {
        if (LearningAccess::training($user, $a)) {
            return true;
        }

        if ($user->role === 'employer' && $user->active) {
            EmployerTransferService::applyDue($a->id);
            $a->refresh();
            if (! $a->employer_id) {
                return false;
            }
            $grant = EmployerApprenticeGrant::where('user_id', $user->id)
                ->where('apprentice_id', $a->id)
                ->where('active', true)
                ->first();

            return $grant !== null
                && EmployerActions::valid($grant, $a)
                && (int) $grant->employer_id === (int) $a->employer_id;
        }

        return false;
    }

    public static function for(User $user, Apprentice $a): array
    {
        abort_unless(self::allowed($user, $a), 403);
        $hasTrainingAccess = LearningAccess::training($user, $a);

        $review = ReviewNextStep::for($user, $a);
        $rawEvents = JourneyEvents::sortEvents(array_merge(JourneyEvents::for($a), $review['milestones']));
        $events = JourneyEvents::filterForActor($user, $a, $rawEvents);
        $upcoming = JourneyEvents::upcoming($a, $user);
        $planStatus = DeliveryPlan::statusSummary($a);
        $position = ApprenticeExperience::home($a);
        $position['review'] = $review['cycle'];
        if (! $hasTrainingAccess) {
            $position['next'] = null;
        }

        $stageRoad = self::stageRoad($a, $position['blocks'] ?? [], $events);

        return [
            'events' => $events,
            'upcoming' => $upcoming,
            'planStatus' => $planStatus,
            'blocks' => $position['blocks'],
            'stageRoad' => $stageRoad,
            'nextStep' => $position,
            'appointment' => $review['appointment'],
            'appointmentLimited' => $review['limited'],
            'reviewChecks' => $review['checks'],
            'reviewSchedule' => $review,
            'hasTrainingAccess' => $hasTrainingAccess,
            'gatewaySummary' => GatewayReadiness::allowed($user, $a) ? GatewaySummary::for($user, $a) : null,
        ];
    }

    /**
     * Build the schematic stage road and latest milestone summary from the same unified event source and block schedule.
     * Road position reflects training stage only — never OTJ hours percentage or BRAG performance rating.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public static function stageRoad(Apprentice $a, array $blocks, array $events): array
    {
        $eventsCollection = collect($events);
        $inductionDone = $eventsCollection->contains(fn (array $e): bool => ($e['type'] ?? '') === 'Induction');
        $gatewayDone = $eventsCollection->contains(fn (array $e): bool => ($e['type'] ?? '') === 'Gateway');
        $completionDone = $eventsCollection->contains(fn (array $e): bool => ($e['type'] ?? '') === 'Close-down'
            && str_contains(strtolower((string) ($e['title'] ?? '')), 'closed'));

        $trainingBlocks = [];
        $activeBlocks = [];
        $futureBlocks = [];
        $currentBlockNumber = null;
        $allTrainingComplete = $blocks !== [];

        foreach ($blocks as $block) {
            $num = (int) ($block['block'] ?? $block['number'] ?? 0);
            if ($num < 1) {
                continue;
            }
            $complete = (bool) ($block['complete'] ?? false);
            $released = (bool) ($block['released'] ?? true);
            $title = BlockTitleResolver::format($a, $num);
            $enriched = [
                ...$block,
                'block' => $num,
                'formatted_title' => $title,
                'complete' => $complete,
                'released' => $released,
            ];

            if ($num <= 10) {
                $trainingBlocks[] = $enriched;
                if (! $complete) {
                    $allTrainingComplete = false;
                }
                if ($currentBlockNumber === null && ! $complete && (($block['allocated'] ?? 0) > 0)) {
                    $currentBlockNumber = $num;
                }
            }

            if ($complete || $released || ($currentBlockNumber !== null && $num === $currentBlockNumber)) {
                $activeBlocks[] = $enriched;
            } else {
                $futureBlocks[] = $enriched;
            }
        }

        if ($currentBlockNumber === null && ! $allTrainingComplete && $trainingBlocks !== []) {
            $currentBlockNumber = (int) $trainingBlocks[0]['block'];
        }

        if ($completionDone) {
            $stageKey = 'completion';
            $positionHeading = 'Completed';
            $currentStageTitle = 'Programme completed';
            $roadProgressX = 1008;
            $markerX = 1008;
            $markerY = 303;
        } elseif ($gatewayDone || ($allTrainingComplete && $trainingBlocks !== [])) {
            $stageKey = 'gateway';
            $positionHeading = $gatewayDone ? 'End-point assessment' : 'Block 11 of 12 · Gateway';
            $currentStageTitle = $gatewayDone ? 'Gateway confirmed — End-point assessment' : 'Gateway preparation';
            $roadProgressX = 789;
            $markerX = 789;
            $markerY = 303;
        } elseif ($currentBlockNumber !== null) {
            $stageKey = 'block';
            $positionHeading = 'Block '.$currentBlockNumber.' of 12';
            $currentStageTitle = BlockTitleResolver::format($a, $currentBlockNumber);
            $roadProgressX = 520;
            $markerX = 520;
            $markerY = 253;
        } else {
            $stageKey = 'induction';
            $positionHeading = $inductionDone ? 'Induction complete' : 'Awaiting induction';
            $currentStageTitle = $inductionDone ? 'Induction complete — awaiting block allocation' : 'Induction';
            $roadProgressX = 105;
            $markerX = 105;
            $markerY = 303;
        }

        $programme = $a->programmeRecord;
        $code = $programme && $programme->active ? strtoupper(trim((string) $programme->standard_code)) : null;
        $vehicleType = match ($code) {
            'ST0068' => 'lorry',
            'ST0033', 'ST0499', 'ST0403', 'ST0448' => 'car',
            default => 'neutral',
        };

        $latestMilestone = $eventsCollection->last();

        return [
            'stage_key' => $stageKey,
            'induction_done' => $inductionDone,
            'gateway_done' => $gatewayDone,
            'completion_done' => $completionDone,
            'current_block_number' => $currentBlockNumber,
            'current_stage_title' => $currentStageTitle,
            'position_heading' => $positionHeading,
            'road_progress_x' => $roadProgressX,
            'marker_x' => $markerX,
            'marker_y' => $markerY,
            'vehicle_type' => $vehicleType,
            'is_motor_vehicle' => $vehicleType !== 'neutral',
            'latest_milestone' => $latestMilestone,
            'active_blocks' => $activeBlocks,
            'future_blocks' => $futureBlocks,
        ];
    }
}
