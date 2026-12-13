<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\EmployerApprenticeGrant;
use App\Models\EmployerPortalAction;
use App\Models\LearningTask;
use App\Models\User;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class TaskPresentation
{
    public static function manifest(): array
    {
        static $manifest;

        return $manifest ??= json_decode(file_get_contents(resource_path('data/task-presentation.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function forTask(LearningTask $task): ?array
    {
        $manifest = self::manifest();
        $programme = TaskCatalogue::savedKey($task);
        $reference = $task->reference;
        $prefix = $programme.'-';
        if (str_starts_with($reference, $prefix)) {
            $reference = substr($reference, strlen($prefix));
        }

        return self::forSavedTask($manifest, $programme, $reference, $task->template);
    }

    public static function practicalBrief(LearningTask $task): ?array
    {
        if (($task->template['kind'] ?? null) !== 'practical') {
            return null;
        }

        $instructions = str_replace("\r", '', $task->template['instructions'] ?? '');
        $pattern = '/^TIME\n(?<time>.*?)\nEVIDENCE\n(?<evidence>.*?)\nPROGRAMME POINT\n(?<weeks>.*?)\n'
            .'Your task\n(?<scenario>.*?)\nWhat you must do\n(?<steps>.*?)\nWhat good evidence looks like\n(?<criteria>.*?)'
            .'\nYou will need\n(?<resources>.*?)\nSOW ALIGNMENT\n(?<alignment>[^\n]+\n[^\n]+\n[^\n]+)/ms';
        if (! preg_match($pattern, $instructions, $brief)) {
            return self::practicalObjectives($instructions);
        }

        preg_match_all('/^([A-Z ]+)\n(.+?)(?=\n[A-Z ]+\n|\z)/ms', $brief['criteria'], $criteria, PREG_SET_ORDER);
        $afterCover = preg_split('/^\h*Page 1 of \d+\h*$/m', $instructions, 2)[1] ?? '';
        $notes = explode("Use the apprentice's approved individual plan for actual block dates.", $afterCover, 2)[0];

        return [
            'time' => Str::squish($brief['time']),
            'evidence' => Str::squish($brief['evidence']),
            'weeks' => Str::squish($brief['weeks']),
            'scenario' => Str::squish($brief['scenario']),
            'steps' => preg_split('/(?:^|\n)\d+\n/', $brief['steps'], -1, PREG_SPLIT_NO_EMPTY),
            'criteria' => array_map(fn ($item) => ['title' => $item[1], 'detail' => Str::squish($item[2])], $criteria),
            'resources' => str_contains($brief['resources'], '•')
                ? preg_split('/(?:^|\n)•\s*/u', $brief['resources'], -1, PREG_SPLIT_NO_EMPTY)
                : [Str::squish($brief['resources'])],
            'alignment' => explode("\n", $brief['alignment']),
            'notes' => trim($notes),
        ];
    }

    private static function practicalObjectives(string $instructions): ?array
    {
        $pattern = '/^ +Block +(?<block>[^\n]+)\n +Weeks +(?<weeks>[^\n]+)\n'
            .' +Duties covered +(?<duties>[^\n]+)\n +KSBs covered +(?<ksbs>[^\n]+)\n'
            .' +Estimated duration +(?<time>[^\n]+)\n +Assessment type +(?<evidence>[^\n]+)\n'
            .'\s*Scenario\s*\n(?<scenario>.*?)\n +Objectives\s*\n(?<steps>.*?)'
            .'\n +Materials you need at the workstation\s*\n(?<resources>.*?)(?:\n\s*\n)/ms';
        if (! preg_match($pattern, $instructions, $brief)) {
            return null;
        }

        $items = static fn (string $lines): array => array_map([Str::class, 'squish'],
            preg_split('/(?:^|\n)\h*-\h+/', trim($lines), -1, PREG_SPLIT_NO_EMPTY));

        return [
            'time' => trim($brief['time']),
            'evidence' => trim($brief['evidence']),
            'weeks' => trim($brief['weeks']),
            'scenario' => Str::squish($brief['scenario']),
            'steps' => $items($brief['steps']),
            'criteria' => [],
            'resources' => $items($brief['resources']),
            'alignment' => [$brief['block'], 'Duties covered '.$brief['duties'], 'KSBs covered '.$brief['ksbs']],
        ];
    }

    public static function checklist(?array $presentation): array
    {
        return ($presentation['useExistingStructuredChecks'] ?? false) ? [] : ($presentation['checklist'] ?? []);
    }

    public static function decisionFields(LearningTask $task): array
    {
        $kind = $task->template['kind'] ?? null;
        $removed = match ($kind) {
            'practical' => [
                'assessor_mentor_notes', 'assessor_notes', 'observation_notes',
                'assessor_mentor_name', 'assessor_name', 'assessor_mentor_date', 'assessor_date', 'date',
                'evidence_ref', 'evidence_reference', 'assessment_ref', 'feedback', 'assessor_feedback',
            ],
            'jobcard' => [
                'mentor_confirmation', 'sign_mentor_name', 'sign_mentor_date',
                'assessor_mentor_name', 'assessor_mentor_date',
            ],
            default => [],
        };

        return array_values(array_filter($task->template['fields'] ?? [], fn (array $field) =>
            in_array($field['role'], ['trainer', 'observer'], true)
            && ! in_array($field['key'], $removed, true)
            && ! in_array($field['name'] ?? '', $removed, true)));
    }

    /**
     * Separate workplace mentor verification status shown to the tutor on workplace job cards.
     *
     * @return array{recorded: bool, label: string, detail: string}|null
     */
    public static function mentorVerificationStatus(LearningTask $task): ?array
    {
        if (($task->template['kind'] ?? null) !== 'jobcard') {
            return null;
        }

        $portalAction = EmployerPortalAction::where('apprentice_id', $task->apprentice_id)
            ->where('kind', 'task_verification')
            ->where('source_id', $task->id)
            ->where('state', '!=', 'Withdrawn')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($portalAction) {
            if (in_array($portalAction->state, ['Responded', 'Checked'], true)) {
                $responder = $portalAction->responded_by
                    ? User::find($portalAction->responded_by)?->name
                    : null;
                $detail = trim(collect([
                    $responder ?? 'Verified workplace mentor',
                    $portalAction->responded_at?->format('d M Y'),
                    $portalAction->response_note,
                ])->filter()->implode(' · '));

                return [
                    'recorded' => true,
                    'label' => 'Verified ('.$portalAction->response.')',
                    'detail' => $detail,
                    'action_id' => $portalAction->id,
                ];
            }

            if ($portalAction->state === 'Pending') {
                $grant = EmployerApprenticeGrant::find($portalAction->employer_apprentice_grant_id);
                $recipient = $grant ? User::find($grant->user_id)?->name : null;

                return [
                    'recorded' => false,
                    'pending' => true,
                    'label' => 'Verification requested',
                    'detail' => 'Awaiting response from '.($recipient ?? 'linked workplace mentor').'. Marking remains separate.',
                    'action_id' => $portalAction->id,
                ];
            }
        }

        $answers = is_array($task->answers) ? $task->answers : [];
        $latest = collect($task->submissions ?? [])->last();
        $source = is_array($latest['decision']['source_fields'] ?? null) ? $latest['decision']['source_fields'] : [];
        $submitted = is_array($latest['answers'] ?? null) ? $latest['answers'] : [];

        $mentorName = trim((string) ($source['sign_mentor_name'] ?? $submitted['sign_mentor_name'] ?? $answers['sign_mentor_name'] ?? ''));
        $mentorDate = trim((string) ($source['sign_mentor_date'] ?? $submitted['sign_mentor_date'] ?? $answers['sign_mentor_date'] ?? ''));
        $confirmed = ! empty($source['mentor_confirmation']) || ! empty($submitted['mentor_confirmation']) || ! empty($answers['mentor_confirmation']);

        if ($confirmed || ($mentorName !== '' && $mentorDate !== '')) {
            $detail = trim($mentorName.($mentorDate !== '' ? ' · '.$mentorDate : ''));

            return [
                'recorded' => true,
                'label' => 'Recorded',
                'detail' => $detail !== '' ? $detail : 'Workplace mentor verification recorded.',
            ];
        }

        return [
            'recorded' => false,
            'label' => 'Not yet recorded',
            'detail' => 'Workplace mentor verification is tracked separately and does not block tutor marking.',
        ];
    }

    public static function decisionFeedback(LearningTask $task, ?array $decision): ?string
    {
        $feedback = $decision['feedback'] ?? null;
        if (is_string($feedback) && filled($feedback)) {
            return $feedback;
        }

        if (($task->template['kind'] ?? null) === 'practical') {
            foreach ($task->template['fields'] as $field) {
                if (! in_array($field['role'], ['trainer', 'observer'], true)
                    || ! in_array($field['key'], ['feedback', 'assessor_feedback'], true)) {
                    continue;
                }

                $value = $decision['source_fields'][$field['name']] ?? null;
                if (is_string($value) && filled($value)) {
                    return $value;
                }
            }
        }

        return null;
    }

    public static function apprenticeFields(LearningTask $task, ?array $presentation): array
    {
        $fields = array_values(array_filter($task->template['fields'], fn ($field) => $field['role'] === 'apprentice'));
        if (($presentation['kind'] ?? null) !== 'practical') {
            return $fields;
        }

        $vehicle = [];
        $inspection = [];
        $other = [];
        foreach ($fields as $field) {
            $key = $field['key'];
            if ($field['section'] === 'Vehicle details' || str_starts_with($key, 'vehicle_')
                || in_array($key, ['chassis_number', 'mileage', 'job_card', 'panel_area',
                    'detail_1_right', 'detail_2_left', 'detail_2_right', 'detail_3_left', 'detail_3_right'], true)) {
                $field['section'] = TaskCatalogue::savedKey($task) === 'heavy-vehicle' ? 'Vehicle or trailer details' : 'Vehicle details';
                $vehicle[] = $field;
            } elseif (str_starts_with($field['section'], 'Inspection checklist')) {
                $inspection[] = $field;
            } else {
                $other[] = $field;
            }
        }

        return [...$vehicle, ...$inspection, ...$other];
    }

    public static function recordedActivities(array $answers): array
    {
        return $answers['_activities'] ?? [];
    }

    /**
     * Resolve optional presentation against the saved task template, not the
     * currently active programme or a template name supplied by the browser.
     */
    public static function forSavedTask(array $manifest, string $programme, string $reference, array $template): ?array
    {
        $entry = $manifest['programmes'][$programme]['tasks'][$reference] ?? null;
        if ($entry === null || $entry['kind'] !== ($template['kind'] ?? null)
            || $entry['filename'] !== ($template['filename'] ?? null)) {
            return null;
        }
        $hash = $template['sha256'] ?? null;
        return is_string($hash) && in_array($hash, $entry['templateHashes'], true) ? $entry : null;
    }

    /** Validate a complete checkbox list from a form that rendered the matched checklist. */
    public static function checkedSteps(array $presentation, array $posted): array
    {
        $steps = array_column($presentation['checklist'], 'id');
        $checked = [];
        foreach ($posted as $id) {
            if (!is_string($id) || !in_array($id, $steps, true)) {
                throw new InvalidArgumentException('Choose only activities listed on this task.');
            }
            $checked[$id] = true;
        }

        return array_values(array_filter($steps, static fn (string $id): bool => isset($checked[$id])));
    }
}
