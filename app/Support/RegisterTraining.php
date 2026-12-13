<?php

namespace App\Support;

use App\Models\RegisterTrainingRecord;
use App\Models\Apprentice;
use App\Models\TrainingSession;
use Illuminate\Validation\ValidationException;

final class RegisterTraining
{
    public const AREAS = ['vocational'=>'Vocational training','functional_skills'=>'English and maths',
        'themes'=>'Equality, diversity, British Values and Prevent'];

    public static function details(array $submitted, array $members, array $options = []): array
    {
        $items = [];
        $subjects = [];
        $seenLabels = [];
        foreach ($submitted['subjects'] ?? [] as $id) {
            $option = $options[$id] ?? null;
            if (! $option) {
                throw ValidationException::withMessages(['training.subjects' => 'A selected topic is outside the approved plans for the apprentices on this register. Reload the register.']);
            }
            $norm = mb_strtolower(trim($option['label']));
            $seenLabels[$norm] = true;
            $items[] = ['subjectId' => $id, 'label' => $option['label'], 'area' => $option['area'], 'coverage' => 'delivered'];
        }
        foreach ([...array_keys(self::AREAS), 'maths', 'english'] as $field) {
            $functional = in_array($field, ['maths', 'english'], true);
            $area = $functional ? 'functional_skills' : $field;
            foreach (array_unique(array_filter(array_map('trim', preg_split('/\R/u', $submitted[$field] ?? '')))) as $title) {
                $title = $functional ? RegisterTopicChoices::LABELS[$field].' — '.$title : $title;
                $norm = mb_strtolower(trim($title));
                if (isset($seenLabels[$norm])) {
                    continue;
                }
                $seenLabels[$norm] = true;
                $items[] = ['subjectId' => 'custom:'.hash('sha256', $area.'|'.$title),
                    'label' => $title, 'area' => $area, 'coverage' => 'delivered'];
            }
        }
        $exceptions = [];
        foreach ($submitted['exceptions'] ?? [] as $id => $areas) {
            if (!in_array((int) $id, $members, true)) {
                throw ValidationException::withMessages(['training'=>'An exception refers to an apprentice who is not on this register.']);
            }
            $entered = array_filter($areas);
            if (array_diff_key($entered, array_flip(array_column($items,'area')))) {
                throw ValidationException::withMessages(['training'=>'Record delivered training for the area before saving an exception.']);
            }
            if ($entered) {
                $exceptions[$id] = $entered;
            }
        }

        $topicExceptions = [];
        foreach ($submitted['topic_exceptions'] ?? [] as $id => $topics) {
            if (!in_array((int) $id, $members, true)) {
                throw ValidationException::withMessages(['training.topic_exceptions'=>'An exception refers to an apprentice who is not on this register.']);
            }
            $entered = array_filter($topics);
            if (array_diff_key($entered, array_flip(array_column($items, 'subjectId')))) {
                throw ValidationException::withMessages(['training.topic_exceptions'=>'Select the delivered topic before recording its exception.']);
            }
            if ($entered) {
                $topicExceptions[$id] = $entered;
            }
        }
        $out = $topicExceptions ? compact('items', 'exceptions', 'topicExceptions') : compact('items', 'exceptions');
        foreach (['embedded_maths_example', 'embedded_english_example'] as $exampleKey) {
            $exampleText = isset($submitted[$exampleKey]) ? trim((string) $submitted[$exampleKey]) : '';
            if ($exampleText !== '') {
                $out[$exampleKey] = $exampleText;
            }
        }
        if (! empty($submitted['scheme_of_work']) && is_array($submitted['scheme_of_work'])) {
            $out['scheme_of_work'] = $submitted['scheme_of_work'];
        }
        if (! empty($submitted['flexible_day'])) {
            $out['flexible_day'] = true;
        }
        if (! empty($submitted['individual_activities']) && is_array($submitted['individual_activities'])) {
            $individual = [];
            foreach ($submitted['individual_activities'] as $id => $entry) {
                if (! in_array((int) $id, $members, true)) {
                    throw ValidationException::withMessages(['training.individual_activities' => 'An individual activity refers to an apprentice who is not on this register.']);
                }
                if (! is_array($entry)) {
                    continue;
                }
                $clean = array_filter([
                    'subject' => isset($entry['subject']) ? trim((string) $entry['subject']) : '',
                    'block' => isset($entry['block']) && $entry['block'] !== '' ? (int) $entry['block'] : null,
                    'ksbs' => isset($entry['ksbs']) ? trim((string) $entry['ksbs']) : '',
                    'notes' => isset($entry['notes']) ? trim((string) $entry['notes']) : '',
                ], fn ($val) => $val !== null && $val !== '');
                if ($clean !== []) {
                    $individual[(int) $id] = $clean;
                }
            }
            if ($individual !== []) {
                $out['individual_activities'] = $individual;
            }
        }

        return $out;
    }

    public static function sessionSummary(TrainingSession $session, ?RegisterTrainingRecord $record, ?int $apprenticeId = null): array
    {
        $details = is_array($record?->details) ? $record->details : [];
        $sow = is_array($details['scheme_of_work'] ?? null) ? $details['scheme_of_work'] : null;
        $individual = $apprenticeId !== null ? ($details['individual_activities'][$apprenticeId] ?? null) : null;

        if (is_array($individual) && ! empty($individual)) {
            $parts = [];
            $prefix = ! empty($individual['block']) ? 'Block '.$individual['block'].' · ' : '';
            if (filled($individual['subject'] ?? null)) {
                $parts[] = $prefix.$individual['subject'];
            }
            if (filled($individual['ksbs'] ?? null)) {
                $parts[] = 'KSBs: '.$individual['ksbs'];
            }
            if (filled($individual['notes'] ?? null) && $parts === []) {
                $parts[] = $prefix.$individual['notes'];
            }
            $topicLabel = $parts ? implode('; ', $parts) : 'Individual flexible activity recorded';
            $outcomeKey = $sow['outcome'] ?? null;
            $outcomeLabel = $outcomeKey ? (SchemeOfWork120::OUTCOMES[$outcomeKey] ?? $outcomeKey) : 'Flexible training day';

            return [
                'subjects' => $parts,
                'subjects_label' => $parts ? implode('; ', $parts) : null,
                'topic_label' => $topicLabel,
                'delivery_status' => $outcomeLabel,
                'session_context' => filled($session->name) ? trim((string) $session->name) : null,
                'reason' => $individual['notes'] ?? ($sow['reason'] ?? null),
            ];
        }

        $items = is_array($details['items'] ?? null) ? $details['items'] : [];
        $exceptions = $apprenticeId !== null ? ($details['exceptions'][$apprenticeId] ?? []) : [];
        $topicExceptions = $apprenticeId !== null ? ($details['topicExceptions'][$apprenticeId] ?? []) : [];

        $subjects = [];
        $seen = [];

        $addUnique = function (string $label, ?string $subjectId = null) use (&$subjects, &$seen): void {
            $clean = trim($label);
            if ($clean === '') {
                return;
            }
            $norm = mb_strtolower($clean);
            if (isset($seen['norm:'.$norm])) {
                return;
            }
            if ($subjectId !== null && $subjectId !== '' && isset($seen['id:'.$subjectId])) {
                return;
            }
            // If a fuller Block/Week label already contains this subject (e.g. FS01 or Session title), do not repeat it.
            foreach ($subjects as $existing) {
                $existingNorm = mb_strtolower($existing);
                if (str_contains($existingNorm, $norm)) {
                    return;
                }
            }
            // Conversely, if the new label is fuller and contains an existing shorter subject, replace the shorter one in place.
            foreach ($subjects as $idx => $existing) {
                $existingNorm = mb_strtolower($existing);
                if (str_contains($norm, $existingNorm)) {
                    $subjects[$idx] = $clean;
                    $seen['norm:'.$norm] = true;
                    if ($subjectId !== null && $subjectId !== '') {
                        $seen['id:'.$subjectId] = true;
                    }

                    return;
                }
            }
            $seen['norm:'.$norm] = true;
            if ($subjectId !== null && $subjectId !== '') {
                $seen['id:'.$subjectId] = true;
            }
            $subjects[] = $clean;
        };

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $sid = (string) ($item['subjectId'] ?? '');
            $exc = $topicExceptions[$sid] ?? ($exceptions[$item['area'] ?? ''] ?? null);
            if ($exc === 'missed') {
                continue;
            }
            $label = trim((string) ($item['label'] ?? $item['topic'] ?? $item['title'] ?? ''));
            if ($label !== '') {
                $addUnique($label, $sid);
            }
        }

        $sowSubject = trim((string) ($sow['subject'] ?? ''));
        $sowWeekId = (string) ($sow['week_id'] ?? '');
        $prependedSow = false;
        if ($sowSubject !== '') {
            $normSow = mb_strtolower($sowSubject);
            $coveredByItem = ($sowWeekId !== '' && isset($seen['id:'.$sowWeekId]))
                || isset($seen['norm:'.$normSow]);
            if (! $coveredByItem) {
                foreach ($subjects as $existing) {
                    if (str_contains(mb_strtolower($existing), $normSow)) {
                        $coveredByItem = true;
                        break;
                    }
                }
            }
            if (! $coveredByItem) {
                $seen['norm:'.$normSow] = true;
                if ($sowWeekId !== '') {
                    $seen['id:'.$sowWeekId] = true;
                }
                array_unshift($subjects, $sowSubject);
                $prependedSow = true;
            }
        }

        if (($subjects === [] || $sow === null) && filled($session->delivered_learning)) {
            foreach (array_filter(array_map('trim', preg_split('/\R/u', (string) $session->delivered_learning))) as $line) {
                $addUnique($line);
            }
        }

        $subjectsLabel = $subjects !== [] ? implode('; ', $subjects) : null;
        $topicSubjects = $subjects;
        if ($prependedSow && $sow !== null && isset($sow['block'], $sow['week'])) {
            $topicSubjects[0] = trim('Block '.$sow['block'].' · Week '.$sow['week'].(isset($sow['session']) ? ' · Session '.$sow['session'] : '').' · '.$sowSubject);
        }
        $topicLabel = $topicSubjects !== [] ? implode('; ', $topicSubjects) : 'Topic not recorded';
        $outcomeKey = $sow['outcome'] ?? null;
        $deliveryStatus = $outcomeKey ? (SchemeOfWork120::OUTCOMES[$outcomeKey] ?? $outcomeKey) : ($subjects !== [] ? 'Recorded' : null);

        $sessionName = trim((string) ($session->name ?? ''));
        $sessionContext = null;
        if ($sessionName !== '') {
            $normName = mb_strtolower($sessionName);
            $normTopic = mb_strtolower($topicLabel);
            if (! str_contains($normTopic, $normName) && ! str_contains($normName, $normTopic)) {
                $sessionContext = $sessionName;
            }
        }

        return [
            'subjects' => $subjects,
            'subjects_label' => $subjectsLabel,
            'topic_label' => $topicLabel,
            'delivery_status' => $deliveryStatus,
            'session_context' => $sessionContext,
            'reason' => $sow['reason'] ?? null,
        ];
    }

    public static function save(?RegisterTrainingRecord $record, TrainingSession $session, array $details, int $actor, ?string $reason): void
    {
        if (! $record && empty($details['items']) && empty($details['scheme_of_work']) && empty($details['individual_activities']) && empty($details['embedded_maths_example']) && empty($details['embedded_english_example'])) {
            return;
        }
        $record ??= new RegisterTrainingRecord;
        if ($record->exists && $record->details === $details && $record->register_version === $session->version) {
            return;
        }
        $record->forceFill(['training_session_id'=>$session->id,'recorded_by'=>$actor,'register_version'=>$session->version,
            'version'=>($record->version ?? 0)+1,'details'=>$details,
            'history'=>[...($record->history ?? []), ['before'=>$record->getOriginal('details'),'by'=>$actor,'at'=>now()->toIso8601String(),'reason'=>$reason]]]);
        $record->save();
    }

    public static function options(iterable $members, array $saved = []): array
    {
        $topics = [];
        foreach ($members as $member) {
            $plan = DeliveryPlan::approved($member);
            foreach ($plan ? PlanCurriculum::requirements($plan) : [] as $topic) {
                $topics[$topic['subjectId']] = $topic;
            }
        }
        foreach ($saved['items'] ?? [] as $item) {
            if (!str_starts_with($item['subjectId'], 'custom:')) {
                $topics[$item['subjectId']] ??= $item;
            }
        }
        return $topics;
    }

    public static function coverage(Apprentice $apprentice, array $receipts, ?array $plan, ?string $date = null): array
    {
        $requirements = $plan ? PlanCurriculum::requirements($plan) : [];
        $secure = \App\Models\TrainingTopic::where('apprentice_id', $apprentice->id)->where('planned_hours', 0)
            ->get()->map(fn ($topic) => PlanCurriculum::keyForTopic($topic))->all();
        $requirements = array_filter($requirements, fn ($topic) => !in_array($topic['subjectId'], $secure, true));

        return TrainingCoverage::journey($requirements, $receipts, $date ?? today()->toDateString());
    }

    public static function receipts(int $apprenticeId, ?string $through = null): array
    {
        $sessions = TrainingSession::whereHas('marks', fn ($marks) => $marks->where('apprentice_id',$apprenticeId)->whereIn('code',['O','T']))
            ->where('state','!=','Cancelled')->whereDate('session_date','<=',$through ?? today())
            ->with(['group','marks'=>fn ($marks) => $marks->where('apprentice_id',$apprenticeId)])->get();
        $records = RegisterTrainingRecord::whereIn('training_session_id',$sessions->modelKeys())->get()->keyBy('training_session_id');
        $sources = [];
        foreach ($sessions as $session) {
            $record = $records->get($session->id);
            if (!$record || !$session->ended() || !in_array($apprenticeId, RegisterFollowup::roster($session)['ids'], true)) {
                continue;
            }
            $items = $record->details['items'];
            if (! empty($record->details['individual_activities'][$apprenticeId])) {
                $flexSummary = self::sessionSummary($session, $record, $apprenticeId);
                $items = [[
                    'subjectId' => 'flexible:'.$session->id.':'.$apprenticeId,
                    'label' => $flexSummary['topic_label'],
                    'area' => 'vocational',
                    'coverage' => 'delivered',
                ]];
            }
            $exceptions = $record->details['exceptions'][$apprenticeId] ?? [];
            $topicExceptions = $record->details['topicExceptions'][$apprenticeId] ?? [];
            $exception = fn ($item) => $topicExceptions[$item['subjectId']] ?? $exceptions[$item['area']] ?? null;
            $marks = $session->marks->map(fn ($mark) => ['id'=>$apprenticeId,'code'=>$mark->code,
                'missed'=>array_column(array_filter($items,fn ($item) => $exception($item) === 'missed'),'subjectId'),
                'partial'=>array_column(array_filter($items,fn ($item) => $exception($item) === 'partial'),'subjectId')])->all();
            $sources[] = ['id'=>$session->id,'date'=>$session->session_date->toDateString(),'group'=>$session->group?->name,
                'tutor'=>$record->recorded_by,'items'=>$items,'marks'=>$marks,'confirmed'=>true,
                'register_version'=>$session->version,'delivery_register_version'=>$record->register_version];
        }

        return TrainingCoverage::receipts((string) $apprenticeId,$sources,$through ?? today()->toDateString());
    }
}
