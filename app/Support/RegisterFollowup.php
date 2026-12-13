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
    public static function readiness(TrainingSession $s,?array $knownIds=null): array
    {
        $roster=self::roster($s);$ids=array_values(array_unique($roster['ids']));$knownIds??=Apprentice::whereIn('id',$ids)->pluck('id')->all();$missingPeople=count(array_diff($ids,$knownIds));$marks=$s->marks;$by=$marks->keyBy('apprentice_id');$coded=0;$unknown=0;
        foreach($ids as $id){$code=$by->get($id)?->code;if($code!==null && $code!==''){if(array_key_exists($code,AttendanceMath::CODES)){$coded++;}else{$unknown++;}}}
        $outside=$marks->filter(fn($m)=>!in_array((int)$m->apprentice_id,$ids,true))->count();$duplicateMarks=$marks->count()!==$marks->pluck('apprentice_id')->unique()->count();
        $problems=!$roster['shape'] || $roster['duplicates'] || !$ids || $missingPeople || $unknown || $outside || $duplicateMarks;
        $ended=false;$timing=true;try{$ended=$s->ended();}catch(\Throwable){$problems=true;$timing=false;}
        $issues=[];foreach(['Invalid apprentice list on the saved register'=>!$roster['shape'],'Duplicate apprentices on the saved register'=>$roster['duplicates'],'No apprentices on the saved register'=>!$ids,'Listed apprentice records not found'=>$missingPeople>0,'Unrecognised attendance codes'=>$unknown>0,'Marks for apprentices outside the saved register'=>$outside>0,'Duplicate mark records'=>$duplicateMarks,'Marks recorded before session end'=>!$ended && $marks->isNotEmpty(),'Unrecognised saved session state'=>!in_array($s->state,['Planned','Cancelled'],true),'Session timing needs checking'=>!$timing] as $label=>$problem){if($problem){$issues[]=$label;}}
        $bucket=$s->state==='Cancelled'?'cancelled':((!in_array($s->state,['Planned'],true) || $problems || (!$ended && $marks->isNotEmpty()))?'checks':(!$ended?'not-ended':($coded<count($ids)?'needs-register':'recorded')));
        return ['bucket'=>$bucket,'roster'=>count($ids),'coded'=>$coded,'missing_codes'=>max(0,count($ids)-$coded),'missing_people'=>$missingPeople,'unknown_codes'=>$unknown,'outside_marks'=>$outside,'roster_shape_ok'=>$roster['shape'],'duplicate_roster'=>$roster['duplicates'],'can_open'=>$roster['shape'] && $timing,'ended'=>$ended,'issues'=>$issues];
    }
    public static function canOpen(User $user, TrainingSession $session): bool
    {
        if (LearningAccess::manager($user)) {
            return true;
        }

        return $user->active && $user->role === 'tutor' && $session->group->tutor_id === $user->id
            && self::roster($session)['shape']
            && Apprentice::whereIn('id', $session->members)
                ->where(fn ($q) => $q->whereNull('tutor_id')->orWhere('tutor_id', '!=', $user->id))->doesntExist();
    }

    public static function visible(User $u, bool $includeInactive = false): array
    {
        abort_unless($u->active && (LearningAccess::manager($u) || $u->role==='tutor'),403);
        $manager=LearningAccess::manager($u);$groups=TutorGroup::where(fn ($q) => $q->where('active', true)->when($includeInactive, fn ($q) => $q->orWhereNotNull('weekly_register')))->when(!$manager,fn($q)=>$q->where('tutor_id',$u->id))->orderBy('name')->get();
        $sessions = TrainingSession::with(['group', 'marks' => fn ($q) => $q->select('id', 'training_session_id', 'apprentice_id', 'code')])
            ->whereIn('tutor_group_id', $groups->pluck('id'))
            ->get(['id', 'tutor_group_id', 'name', 'session_date', 'start_time', 'end_time', 'state', 'members', 'version', 'regular_week']);
        $sessions = $sessions->filter(fn (TrainingSession $session): bool => self::canOpen($u, $session));
        return ['groups'=>$groups,'sessions'=>$sessions];
    }
    public static function for(Collection $sessions): array
    {
        $ids=$sessions->flatMap(fn($s)=>self::roster($s)['ids'])->unique()->values();$known=Apprentice::whereIn('id',$ids)->pluck('id')->all();$rows=[];
        foreach($sessions as $s){$r=self::readiness($s,$known);$rows[]=['session'=>$s,...$r];}
        // Build each sort key once (not inside the comparator, which formats dates on every comparison).
        $rank=['needs-register'=>0,'checks'=>1,'not-ended'=>2,'recorded'=>3,'cancelled'=>4];foreach($rows as $i=>$row){$rows[$i]['_sort']=[$rank[$row['bucket']],$row['session']->session_date->toDateString(),$row['session']->start_time,$row['session']->id];}usort($rows,fn($a,$b)=>$a['_sort']<=>$b['_sort']);foreach($rows as $i=>$row){unset($rows[$i]['_sort']);}$rows=collect($rows);$counts=['all'=>$rows->count()];foreach(self::VIEWS as $key){if($key!=='all'){$counts[$key]=$rows->where('bucket',$key)->count();}}
        return ['rows'=>$rows,'counts'=>$counts];
    }
}
