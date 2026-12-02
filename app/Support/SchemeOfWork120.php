<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\TutorGroup;

/** Scheme of Work catalogue, progress indicators and ED&P prompts for Pack 120 Area 3 & Pack 121. */
final class SchemeOfWork120
{
    public const OUTCOMES = [
        'full' => 'Delivered in full',
        'partial' => 'Partly delivered',
        'none' => 'Not delivered',
    ];

    public const BRITISH_VALUES = [
        'democracy' => 'Democracy',
        'law' => 'Rule of law',
        'liberty' => 'Individual liberty',
        'respect' => 'Mutual respect and tolerance of different faiths and beliefs',
    ];

    public static function catalogueKey(?TutorGroup $group, iterable $members = []): ?string
    {
        if ($group?->programme_id) {
            $key = TaskCatalogue::allocationKey(new Apprentice(['programme_id' => $group->programme_id]));
            if ($key !== null) {
                return $key;
            }
        }
        foreach ($members as $member) {
            $key = TaskCatalogue::allocationKey($member);
            if ($key !== null) {
                return $key;
            }
        }

        return null;
    }

    /** @return array{key: ?string, label: string, weeks: list<array{id: string, block: int, week: int, subject: string, description: string, label: string}>} */
    public static function catalogue(?TutorGroup $group, iterable $members = []): array
    {
        $key = self::catalogueKey($group, $members);
        if ($key === null || ! isset(TaskCatalogue::PROGRAMMES[$key])) {
            return ['key' => null, 'label' => 'Programme scheme of work', 'weeks' => []];
        }

        $programme = TaskCatalogue::PROGRAMMES[$key];
        if ($key === 'autocare') {
            return [
                'key' => $key,
                'label' => $programme['name'].' ('.$programme['code'].' v'.$programme['version'].') · Scheme of Work v4.4',
                'weeks' => self::autocareWeeks(),
            ];
        }
        $tasks = TaskCatalogue::tasks($key);
        $byBlock = [];
        foreach ($tasks as $task) {
            $byBlock[(int) $task['block']][] = $task;
        }
        ksort($byBlock);

        $weeks = [];
        foreach ($byBlock as $block => $items) {
            $weekNumber = 1;
            foreach ($items as $task) {
                $subject = trim((string) ($task['title'] ?? $task['id']));
                $description = trim((string) ($task['theme'] ?? 'Practical and knowledge delivery'));
                $id = $key.':b'.$block.'-w'.$weekNumber;
                $weeks[] = [
                    'id' => $id,
                    'block' => $block,
                    'week' => $weekNumber,
                    'subject' => $subject,
                    'description' => $description,
                    'label' => 'Block '.$block.' · Week '.$weekNumber.' · '.$subject.($description !== '' ? ' — '.$description : ''),
                ];
                $weekNumber++;
            }
        }

        return [
            'key' => $key,
            'label' => $programme['name'].' ('.$programme['code'].' v'.$programme['version'].')',
            'weeks' => $weeks,
        ];
    }

    private static function autocareWeeks(): array
    {
        $weeks = json_decode(file_get_contents(resource_path('data/autocare-sow-v4.4.json')), true, 512, JSON_THROW_ON_ERROR);

        return array_map(static function (array $week): array {
            $session = $week['session'] ?? null;

            return [
                ...$week,
                'id' => 'autocare:v44:b'.$week['block'].'-w'.$week['week'].($session ? '-'.strtolower($session) : ''),
                'description' => '',
                'label' => 'Block '.$week['block'].' · Week '.$week['week'].($session ? ' · Session '.$session : '').' · '.$week['subject'],
            ];
        }, $weeks);
    }

    public static function completedWeekIds(int $tutorGroupId, ?int $excludeSessionId = null, ?string $through = null): array
    {
        $sessionIds = TrainingSession::where('tutor_group_id', $tutorGroupId)
            ->where('state', '!=', 'Cancelled')
            ->when($through !== null, fn ($query) => $query->whereDate('session_date', '<=', $through))
            ->when($excludeSessionId !== null, fn ($q) => $q->where('id', '!=', $excludeSessionId))
            ->pluck('id');
        if ($sessionIds->isEmpty()) {
            return [];
        }

        $completed = [];
        foreach (RegisterTrainingRecord::whereIn('training_session_id', $sessionIds)->get(['details']) as $record) {
            $sow = $record->details['scheme_of_work'] ?? null;
            if (is_array($sow) && ($sow['outcome'] ?? null) === 'full' && ! empty($sow['week_id'])) {
                $completed[$sow['week_id']] = true;
            }
        }

        return array_keys($completed);
    }

    public static function suggestedNext(array $catalogue, int $tutorGroupId, ?int $excludeSessionId = null, ?string $through = null): ?array
    {
        if (! $catalogue['weeks']) {
            return null;
        }
        $completed = array_flip(self::completedWeekIds($tutorGroupId, $excludeSessionId, $through));
        foreach ($catalogue['weeks'] as $week) {
            if (! isset($completed[$week['id']])) {
                return $week;
            }
        }

        return null;
    }

    public static function findWeek(array $catalogue, ?string $weekId): ?array
    {
        if (! $weekId) {
            return null;
        }
        foreach ($catalogue['weeks'] as $week) {
            if ($week['id'] === $weekId) {
                return $week;
            }
        }

        return null;
    }

    /** @return array<int, array{tone: string, label: string}> */
    public static function progressIndicators(iterable $members): array
    {
        $ids = collect($members)->pluck('id')->all();
        if (! $ids) {
            return [];
        }
        $tasksByApprentice = LearningTask::whereIn('apprentice_id', $ids)
            ->get(['id', 'apprentice_id', 'status', 'due_date'])
            ->groupBy('apprentice_id');

        $today = today();
        $out = [];
        foreach ($ids as $id) {
            $tasks = $tasksByApprentice->get($id, collect());
            $due = $tasks->filter(fn ($t) => $t->due_date !== null && $t->due_date->lte($today));
            if ($due->isEmpty()) {
                $out[$id] = ['tone' => 'grey', 'label' => 'Not assessed'];

                continue;
            }
            $overdueIncomplete = $due->filter(fn ($t) => $t->status !== 'Approved' && $t->due_date->lt($today))->count();
            $ratio = $overdueIncomplete / max(1, $due->count());
            $out[$id] = match (true) {
                $overdueIncomplete === 0 => ['tone' => 'green', 'label' => 'On track'],
                $ratio >= 0.25 || $overdueIncomplete >= 3 => ['tone' => 'red', 'label' => 'Behind'],
                default => ['tone' => 'amber', 'label' => 'Needs attention'],
            };
        }

        return $out;
    }

    /** Curated GTA discussion bank used until a live regional news feed is configured. */
    public static function edDiscussionPrompts(): array
    {
        return [
            'apprenticeship' => [
                'label' => 'Linked to the apprenticeship',
                'items' => [
                    [
                        'id' => 'gta-work-1',
                        'area' => 'GTA topic bank',
                        'topic' => 'Fair access to shared workshop tools and protective equipment',
                        'value' => self::BRITISH_VALUES['respect'],
                        'question' => 'How can a workshop provide tools and PPE that fit different people while keeping the same safety standards for everyone?',
                    ],
                    [
                        'id' => 'gta-work-2',
                        'area' => 'GTA topic bank',
                        'topic' => 'Making workshop instructions and job cards accessible to every learner',
                        'value' => self::BRITISH_VALUES['liberty'],
                        'question' => 'How could a job card be clearer for learners with different reading needs while keeping all essential technical detail?',
                    ],
                    [
                        'id' => 'gta-work-3',
                        'area' => 'GTA topic bank',
                        'topic' => 'Challenging stereotypes in engineering and automotive apprenticeships',
                        'value' => self::BRITISH_VALUES['respect'],
                        'question' => 'What assumptions might discourage someone from applying for a technical trade, and how can a team make everyone feel welcome?',
                    ],
                ],
            ],
            'wider' => [
                'label' => 'Wider society',
                'items' => [
                    [
                        'id' => 'gta-society-1',
                        'area' => 'GTA topic bank',
                        'topic' => 'Whose voices count in local community decisions?',
                        'value' => self::BRITISH_VALUES['democracy'],
                        'question' => 'When a local council consults residents on a change, how should it make sure quieter or underrepresented groups are heard?',
                    ],
                    [
                        'id' => 'gta-society-2',
                        'area' => 'GTA topic bank',
                        'topic' => 'Personal choice, privacy and consent when sharing online',
                        'value' => self::BRITISH_VALUES['liberty'],
                        'question' => 'Where should personal freedom to post online stop when other people appear in a photo or video?',
                    ],
                    [
                        'id' => 'gta-society-3',
                        'area' => 'GTA topic bank',
                        'topic' => 'Fair rules and respectful behaviour in shared public spaces',
                        'value' => self::BRITISH_VALUES['law'],
                        'question' => 'How do clear, fairly applied rules protect everyone using a shared public space?',
                    ],
                ],
            ],
        ];
    }
}
