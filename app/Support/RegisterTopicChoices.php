<?php

namespace App\Support;

final class RegisterTopicChoices
{
    public const LABELS = [
        'vocational' => 'Vocational training',
        'maths' => 'Maths',
        'english' => 'English',
        'themes' => 'Equality, Diversity and Prevent',
    ];

    public static function options(array $weeks): array
    {
        $bank = json_decode(file_get_contents(resource_path('data/register-topics.json')), true, 512, JSON_THROW_ON_ERROR);
        $options = [];
        foreach ($bank['standard'] as $group => $labels) {
            foreach ($labels as $label) {
                self::add($options, $group, $label);
            }
        }

        foreach ($weeks as $week) {
            $subject = preg_replace('/^Task \d+:\s*/i', '', $week['subject']);
            $matched = false;
            foreach ($bank['linked'] as $family) {
                if (preg_match('/'.$family['pattern'].'/i', $subject) !== 1) {
                    continue;
                }
                $matched = true;
                foreach ($family['areas'] as $group => $labels) {
                    foreach ($labels as $label) {
                        self::add($options, $group, $label, $week['id']);
                    }
                }
            }
            if (! $matched && $subject !== '') {
                self::add($options, 'maths', 'Identify a relevant measurement, unit or figure in '.$subject, $week['id']);
                self::add($options, 'english', 'Summarise the key information for '.$subject, $week['id']);
                self::add($options, 'themes', 'Discuss how to make learning accessible during '.$subject, $week['id']);
            }
        }

        return $options;
    }

    private static function add(array &$options, string $group, string $label, ?string $week = null): void
    {
        $id = 'register-'.$group.':'.hash('sha256', $label);
        $options[$id] ??= [
            'subjectId' => $id,
            'label' => $group === 'themes' ? $label : self::LABELS[$group].' — '.$label,
            'displayLabel' => $label,
            'area' => $group === 'themes' ? 'themes' : 'functional_skills',
            'picker' => $group,
            'weeks' => [],
        ];
        if ($week !== null) {
            $options[$id]['weeks'][] = $week;
        }
    }

    public static function picker(array $topic): string
    {
        if ($topic['area'] !== 'functional_skills') {
            return $topic['area'];
        }

        return str_contains(strtolower($topic['label']), 'maths') ? 'maths' : 'english';
    }

    public static function customPicker(array $topic): string
    {
        return match (true) {
            $topic['area'] !== 'functional_skills' => $topic['area'],
            str_starts_with($topic['label'], 'Maths — ') => 'maths',
            str_starts_with($topic['label'], 'English — ') => 'english',
            default => 'functional_skills',
        };
    }
}
