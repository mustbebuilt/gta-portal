<?php

namespace App\Support;

use App\Models\LearningTask;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class BlockReflection
{
    public const BASELINE = '_reflection_start';

    private const START_LABELS = [
        'start_existing_ksb' => 'What can you already do?',
        'start_experience' => 'What can you already do?',
        'start_development_priority' => 'What’s one thing you want to get better at in this block?',
        'development_priority' => 'What’s one thing you want to get better at in this block?',
    ];

    public static function applies(LearningTask $task): bool
    {
        return ($task->template['kind'] ?? null) === 'impact'
            && (bool) preg_match('/(?:^|-)b\d+-t5$/', $task->reference)
            && self::startFields($task->template['fields'] ?? []) !== [];
    }

    public static function startFields(array $fields): array
    {
        $start = array_filter($fields, fn (array $field) => $field['role'] === 'apprentice'
            && (isset(self::START_LABELS[$field['key']]) || self::isStartScore($field)));

        return array_map(static function (array $field): array {
            if (isset(self::START_LABELS[$field['key']])) {
                $field['label'] = self::START_LABELS[$field['key']];
            }

            return $field;
        }, array_values($start));
    }

    public static function isStartScore(array $field): bool
    {
        return $field['type'] === 'score' && (bool) preg_match('/(?:^|_)start_score_\d+$/', $field['key']);
    }

    public static function dates(LearningTask $task): array
    {
        $block = collect(DeliveryPlan::approved($task->apprentice)['blocks'] ?? [])->firstWhere('number', $task->block);

        return [
            'start' => $block['start'] ?? null,
            'end' => $block['end'] ?? null,
        ];
    }

    public static function endIsOpen(LearningTask $task, ?string $end): bool
    {
        // Keep existing submitted work available for revisions after plan changes.
        if ($task->submissions) {
            return true;
        }
        // Approved delivery plans store a block end date without a time; open on the block end / due date.
        if ($end !== null && today()->toDateString() >= $end) {
            return true;
        }

        $catalogue = TaskCatalogue::savedKey($task);
        if (! isset(TaskCatalogue::PROGRAMMES[$catalogue])) {
            return false;
        }
        $required = collect(TaskCatalogue::tasks($catalogue))
            ->filter(fn ($row) => (int) $row['block'] === $task->block && in_array((int) $row['task'], [1, 2, 3, 4], true))
            ->pluck('id')->unique();
        if ($required->count() !== 4) {
            return false;
        }

        return LearningTask::where('apprentice_id', $task->apprentice_id)
            ->where('block', $task->block)->whereIn('reference', $required)
            ->where('status', 'Approved')->get()
            ->filter(fn ($row) => TaskCatalogue::savedKey($row) === $catalogue
                && ($row->template['kind'] ?? 'source-pending') !== 'source-pending')
            ->pluck('reference')->unique()->count() === 4;
    }

    public static function canContinue(LearningTask $task, bool $blockReleased): bool
    {
        $canStart = $blockReleased && ! isset($task->answers[self::BASELINE]) && ! $task->submissions;

        return $canStart || self::endIsOpen($task, self::dates($task)['end']);
    }

    public static function window(LearningTask $task, array $answers): array
    {
        $briefs = json_decode(file_get_contents(resource_path('data/block-reflection-briefs.json')), true, flags: JSON_THROW_ON_ERROR);
        $dates = self::dates($task);
        $baseline = $answers[self::BASELINE]['saved_at'] ?? null;
        $first = self::firstRecordedSession($task);
        $today = today()->toDateString();
        if ($baseline) {
            $saved = CarbonImmutable::parse($baseline)->setTimezone(config('app.timezone'));
            $label = match (true) {
                $first !== null && $saved->gte($first) => 'Recorded after training started',
                $first !== null => 'Recorded before the first linked teaching session',
                $dates['start'] !== null && $saved->toDateString() < $dates['start'] => 'Recorded before the planned start',
                default => 'Saved · first teaching session timing unverified',
            };
        } elseif (array_filter(self::startFields($task->template['fields']), fn ($field) => filled($answers[$field['name']] ?? null))) {
            $label = 'Earlier answers · timing unverified';
        } else {
            $label = match (true) {
                $first !== null => 'Missing · training has started',
                $dates['start'] !== null && $today > $dates['start'] => 'Missing · planned start has passed',
                default => 'Due before the first teaching session',
            };
        }

        return [
            ...$dates,
            'brief' => $briefs[TaskCatalogue::savedKey($task)][$task->block] ?? null,
            'end_open' => self::endIsOpen($task, $dates['end']),
            'baseline' => isset($saved) ? $saved->format('j M Y, H:i') : null,
            'label' => $label,
        ];
    }

    private static function firstRecordedSession(LearningTask $task): ?CarbonImmutable
    {
        $sessions = TrainingSession::query()
            ->where(fn ($q) => $q->whereJsonContains('members', $task->apprentice_id)
                ->orWhereJsonContains('members', (string) $task->apprentice_id))
            ->where('state', '!=', 'Cancelled')
            ->whereDate('session_date', '<=', today())
            ->orderBy('session_date')->orderBy('start_time')
            ->get(['id', 'session_date', 'start_time', 'end_time']);
        $records = RegisterTrainingRecord::whereIn('training_session_id', $sessions->modelKeys())->get()->keyBy('training_session_id');
        $catalogue = TaskCatalogue::savedKey($task);
        foreach ($sessions as $session) {
            $sow = $records->get($session->id)?->details['scheme_of_work'] ?? [];
            if (($sow['catalogue'] ?? null) === $catalogue && (int) ($sow['block'] ?? 0) === $task->block && in_array($sow['outcome'] ?? null, ['full', 'partial'], true) && $session->ended()) {
                return CarbonImmutable::parse($session->session_date->toDateString().' '.$session->start_time, config('app.timezone'));
            }
        }

        return null;
    }

    public static function registerStarts(TrainingSession $session, array $week, Collection $members, User $user): array
    {
        if ((int) ($week['block_week'] ?? $week['week'] ?? 0) !== 1 || empty($week['block']) || empty($week['catalogue'])) {
            return [];
        }

        $ids = $members->filter(fn ($a) => LearningAccess::manager($user) || LearningAccess::tutor($user, $a))->modelKeys();
        $start = CarbonImmutable::parse($session->session_date->toDateString().' '.$session->start_time, config('app.timezone'));

        return LearningTask::whereIn('apprentice_id', $ids)->where('block', $week['block'])->get()
            ->filter(fn ($task) => self::applies($task) && TaskCatalogue::savedKey($task) === $week['catalogue'])
            ->mapWithKeys(function ($task) use ($start): array {
                $answers = $task->answers ?? [];
                $stamp = $answers[self::BASELINE]['saved_at'] ?? null;
                $label = match (true) {
                    $stamp !== null => CarbonImmutable::parse($stamp)->lt($start) ? 'Saved before this session' : 'Saved after this session started',
                    (bool) array_filter(self::startFields($task->template['fields']), fn ($field) => filled($answers[$field['name']] ?? null)) => 'Earlier answers · timing unverified',
                    now()->gte($start) => 'Starting assessment missing',
                    default => 'Due before this session',
                };

                return [$task->apprentice_id => ['task' => $task->id, 'label' => $label]];
            })->all();
    }

    public static function summary(Collection $tasks, ?string $from, ?string $to): array
    {
        if (! $from || ! $to) {
            return [];
        }

        return $tasks->filter(fn (LearningTask $task) => self::applies($task)
                && in_array($task->status, ['Approved', 'Awaiting marking'], true))
            ->map(function (LearningTask $task) use ($from, $to): ?array {
                $attempt = collect($task->submissions ?? [])->last();
                if (! isset($attempt['submitted_at'])) {
                    return null;
                }
                $submitted = CarbonImmutable::parse($attempt['submitted_at'])->setTimezone(config('app.timezone'))->toDateString();
                $decision = $attempt['decision']['date'] ?? $submitted;
                if ($submitted > $to || max($submitted, $decision) < $from) {
                    return null;
                }
                $field = collect($task->template['fields'])->first(fn ($f) => $f['role'] === 'apprentice'
                    && in_array($f['key'], ['end_new_capability', 'end_reflection'], true));
                $text = $field ? trim((string) ($attempt['answers'][$field['name']] ?? '')) : '';
                if ($text === '') {
                    return null;
                }

                return [
                    'block' => $task->block,
                    'title' => $task->theme,
                    'capability' => Str::limit(Str::squish($text), 400),
                    'status' => $task->status === 'Approved' && $decision <= $to ? 'Approved' : 'Awaiting marking',
                ];
            })->filter()->sortBy('block')->values()->all();
    }
}
