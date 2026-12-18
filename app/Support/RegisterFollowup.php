<?php
namespace App\Support;

use App\Models\{Apprentice,TrainingSession,TutorGroup,User};
use Illuminate\Support\Collection;

class RegisterFollowup
{
    public const VIEWS=['all','needs-register','recorded','not-ended','cancelled','checks'];
    public static function roster(TrainingSession $s): array
    {
        $raw=$s->members;$ids=[];$shape=is_array($raw) && array_is_list($raw);
        if($shape){foreach($raw as $id){if((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int)$id<1 || (is_string($id) && (string)(int)$id!==ltrim($id,'0'))){$shape=false;break;}$ids[]=(int)$id;}}
        return ['ids'=>$ids,'shape'=>$shape,'duplicates'=>count($ids)!==count(array_unique($ids))];
    }
    public static function readiness(TrainingSession $s, ?array $knownIds = null): array
    {
        $roster = self::roster($s);
        $ids = array_values(array_unique($roster['ids']));
        $knownIds ??= Apprentice::whereIn('id', $ids)->pluck('id')->all();
        $tz = config('app.timezone');

        return self::readinessFor($s, $roster, $ids, array_flip($knownIds), $s->marks, now($tz)->toDateString())['result'];
    }

    /**
     * Evaluate one session's register readiness using plain mark iteration and date fast paths
     * when running across many sessions on staff lists.
     *
     * @return array{result: array<string, mixed>, date: string}
     */
    private static function readinessFor(
        TrainingSession $s,
        array $roster,
        array $uniqueIds,
        array $knownSet,
        iterable $marks,
        string $todayDate
    ): array {
        $missingPeople = 0;
        foreach ($uniqueIds as $id) {
            if (! isset($knownSet[$id])) {
                $missingPeople++;
            }
        }
        $idSet = array_flip($uniqueIds);
        $seenMarks = [];
        $markByApprentice = [];
        $outside = 0;
        $duplicateMarks = false;
        $markCount = 0;
        foreach ($marks as $m) {
            $markCount++;
            $aid = (int) $m->apprentice_id;
            if (! isset($idSet[$aid])) {
                $outside++;
            }
            if (isset($seenMarks[$aid])) {
                $duplicateMarks = true;
            }
            $seenMarks[$aid] = true;
            $markByApprentice[$aid] = $m->code;
        }
        $coded = 0;
        $unknown = 0;
        foreach ($uniqueIds as $id) {
            $code = $markByApprentice[$id] ?? null;
            if ($code !== null && $code !== '') {
                if (isset(AttendanceMath::CODES[$code])) {
                    $coded++;
                } else {
                    $unknown++;
                }
            }
        }
        $problems = ! $roster['shape'] || $roster['duplicates'] || ! $uniqueIds || $missingPeople || $unknown || $outside || $duplicateMarks;
        $rawDate = $s->getRawOriginal('session_date');
        $dateStr = is_string($rawDate) && preg_match('/^\d{4}-\d{2}-\d{2}/', $rawDate)
            ? substr($rawDate, 0, 10)
            : $s->session_date->toDateString();
        $validCalDate = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateStr, $dm)
            && checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1]);
        $validEndTime = preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', (string) $s->end_time) === 1;
        $ended = false;
        $timing = true;
        if ($validCalDate && $validEndTime && $dateStr < $todayDate) {
            $ended = true;
        } elseif ($validCalDate && $validEndTime && $dateStr > $todayDate) {
            $ended = false;
        } else {
            try {
                $ended = $s->ended();
            } catch (\Throwable) {
                $problems = true;
                $timing = false;
            }
        }
        $issues = [];
        foreach ([
            'Invalid apprentice list on the saved register' => ! $roster['shape'],
            'Duplicate apprentices on the saved register' => $roster['duplicates'],
            'No apprentices on the saved register' => ! $uniqueIds,
            'Listed apprentice records not found' => $missingPeople > 0,
            'Unrecognised attendance codes' => $unknown > 0,
            'Marks for apprentices outside the saved register' => $outside > 0,
            'Duplicate mark records' => $duplicateMarks,
            'Marks recorded before session end' => ! $ended && $markCount > 0,
            'Unrecognised saved session state' => ! in_array($s->state, ['Planned', 'Cancelled'], true),
            'Session timing needs checking' => ! $timing,
        ] as $label => $problem) {
            if ($problem) {
                $issues[] = $label;
            }
        }
        $bucket = $s->state === 'Cancelled'
            ? 'cancelled'
            : ((! in_array($s->state, ['Planned'], true) || $problems || (! $ended && $markCount > 0))
                ? 'checks'
                : (! $ended ? 'not-ended' : ($coded < count($uniqueIds) ? 'needs-register' : 'recorded')));

        return [
            'date' => $dateStr,
            'result' => [
                'bucket' => $bucket, 'roster' => count($uniqueIds), 'coded' => $coded,
                'missing_codes' => max(0, count($uniqueIds) - $coded), 'missing_people' => $missingPeople,
                'unknown_codes' => $unknown, 'outside_marks' => $outside,
                'roster_shape_ok' => $roster['shape'], 'duplicate_roster' => $roster['duplicates'],
                'can_open' => $roster['shape'] && $timing, 'ended' => $ended, 'issues' => $issues,
            ],
        ];
    }
    public static function canOpen(User $user, TrainingSession $session, ?array $memberTutors = null): bool
    {
        if (LearningAccess::manager($user)) {
            return true;
        }
        if (! $user->active || $user->role !== 'tutor' || ! self::roster($session)['shape']) {
            return false;
        }
        if ((int) $session->cover_tutor_id === (int) $user->id) {
            return true;
        }

        if ($session->group?->tutor_id !== $user->id) {
            return false;
        }

        if ($memberTutors !== null) {
            foreach ($session->members ?? [] as $memberId) {
                $id = (int) $memberId;
                if (array_key_exists($id, $memberTutors) && (int) ($memberTutors[$id] ?? 0) !== (int) $user->id) {
                    return false;
                }
            }

            return true;
        }

        return Apprentice::whereIn('id', $session->members)
            ->where(fn ($q) => $q->whereNull('tutor_id')->orWhere('tutor_id', '!=', $user->id))->doesntExist();
    }

    public static function visible(User $u, bool $includeInactive = false, bool $hydrateMarks = true, ?string $fromDate = null, ?string $toDate = null): array
    {
        abort_unless($u->active && (LearningAccess::manager($u) || $u->role === 'tutor'), 403);
        $manager = LearningAccess::manager($u);
        $groups = TutorGroup::with('tutor:id,name')
            ->where(fn ($q) => $q->where('active', true)->when($includeInactive, fn ($q) => $q->orWhereNotNull('weekly_register')))
            ->when(! $manager, fn ($q) => $q->where('tutor_id', $u->id))
            ->orderBy('name')->get();
        $groupsById = $groups->keyBy('id');
        $query = TrainingSession::query();
        if ($manager) {
            $query->whereIn('tutor_group_id', $groups->pluck('id'));
        } else {
            $query->where(fn ($q) => $q->whereIn('tutor_group_id', $groups->pluck('id'))->orWhere('cover_tutor_id', $u->id));
        }
        if ($fromDate !== null) {
            $query->whereDate('session_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $query->whereDate('session_date', '<=', $toDate);
        }
        if ($hydrateMarks) {
            $query->with(['marks' => fn ($q) => $q->select('id', 'training_session_id', 'apprentice_id', 'code')]);
        }
        $sessions = $query->get(['id', 'tutor_group_id', 'cover_tutor_id', 'name', 'session_date', 'start_time', 'end_time', 'state', 'members', 'version', 'regular_week']);
        $extraGroupIds = $sessions->pluck('tutor_group_id')->unique()->reject(fn ($id) => $groupsById->has($id))->values();
        if ($extraGroupIds->isNotEmpty()) {
            foreach (TutorGroup::with('tutor:id,name')->whereIn('id', $extraGroupIds)->get() as $extraGroup) {
                $groupsById->put($extraGroup->id, $extraGroup);
            }
        }
        foreach ($sessions as $session) {
            if ($group = $groupsById->get($session->tutor_group_id)) {
                $session->setRelation('group', $group);
            }
        }
        $memberTutors = null;
        if (! $manager && $sessions->isNotEmpty()) {
            $allMemberIds = $sessions
                ->filter(fn (TrainingSession $s): bool => is_array($s->members))
                ->flatMap(fn (TrainingSession $s): array => array_map('intval', $s->members))
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();
            $memberTutors = $allMemberIds === []
                ? []
                : Apprentice::whereIn('id', $allMemberIds)->pluck('tutor_id', 'id')->all();
        }
        $sessions = $sessions->filter(fn (TrainingSession $session): bool => self::canOpen($u, $session, $memberTutors));
        if ($fromDate !== null) {
            $query->whereDate('session_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $query->whereDate('session_date', '<=', $toDate);
        }
        if ($hydrateMarks) {
            return ['groups' => $groups, 'sessions' => $sessions];
        }
        $sessionIds = $sessions->pluck('id');
        $marksBySession = $sessionIds->isEmpty()
            ? collect()
            : \Illuminate\Support\Facades\DB::table('attendance_marks')
                ->whereIn('training_session_id', $sessionIds)
                ->get(['training_session_id', 'apprentice_id', 'code'])
                ->groupBy('training_session_id');

        return ['groups' => $groups, 'sessions' => $sessions, 'marksBySession' => $marksBySession];
    }
    public static function for(Collection $sessions, ?Collection $marksBySession = null): array
    {
        $rosters = [];
        $idMap = [];
        foreach ($sessions as $s) {
            $roster = self::roster($s);
            $uniqueIds = array_values(array_unique($roster['ids']));
            $rosters[$s->id] = [$roster, $uniqueIds];
            foreach ($uniqueIds as $id) {
                $idMap[$id] = true;
            }
        }
        $ids = array_keys($idMap);
        $knownSet = $ids ? array_flip(Apprentice::whereIn('id', $ids)->pluck('id')->all()) : [];
        $todayDate = now(config('app.timezone'))->toDateString();
        $rank = ['needs-register' => 0, 'checks' => 1, 'not-ended' => 2, 'recorded' => 3, 'cancelled' => 4];
        $rows = [];
        $counts = array_fill_keys(self::VIEWS, 0);
        foreach ($sessions as $s) {
            [$roster, $uniqueIds] = $rosters[$s->id];
            $marks = $marksBySession !== null ? $marksBySession->get($s->id, []) : $s->marks;
            $eval = self::readinessFor($s, $roster, $uniqueIds, $knownSet, $marks, $todayDate);
            $r = $eval['result'];
            $counts['all']++;
            $counts[$r['bucket']] = ($counts[$r['bucket']] ?? 0) + 1;
            $rows[] = ['session' => $s, ...$r, '_sort' => [$rank[$r['bucket']], $eval['date'], $s->start_time, $s->id]];
        }
        usort($rows, fn ($a, $b) => $a['_sort'] <=> $b['_sort']);
        foreach ($rows as $i => $row) {
            unset($rows[$i]['_sort']);
        }

        return ['rows' => collect($rows), 'counts' => $counts];
    }
}
