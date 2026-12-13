<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\CareersPrompt;
use App\Models\IndividualDeliveryPlan;
use App\Models\ProgrammeOutcome;
use App\Models\SmartAction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CareersPrompts
{
    public static function source(Apprentice $a, array $plan, array $block): array
    {
        $source=['apprentice_id'=>$a->id,'recipient_id'=>$a->careers_adviser_id,'block'=>$block['number'],'prompt_kind'=>'block','start_date'=>$block['start'],'plan_hash'=>$plan['hash']];
        $key=[$a->id,$a->careers_adviser_id,$block['number'],$block['start'],$plan['hash']];
        $owner=$a->careers_adviser_id ? User::find($a->careers_adviser_id) : null;
        if($owner && ($binding=StaffDuties::binding($owner,'careers_adviser'))!==null){$key[]=$binding;}
        $source['source_key']=hash('sha256',json_encode($key,JSON_THROW_ON_ERROR));return $source;
    }

    public static function completionSource(Apprentice $a): ?array
    {
        $outcome = ProgrammeOutcome::where('apprentice_id', $a->id)->first();
        $ctx = is_array($outcome?->context) ? $outcome->context : [];
        $endDate = $ctx['endDate'] ?? null;
        if (($ctx['status'] ?? null) !== 'Completed' || ! is_string($endDate) || $endDate === '' || $endDate > today()->toDateString()) {
            return null;
        }

        return [
            'apprentice_id' => $a->id,
            'recipient_id' => $a->careers_adviser_id,
            'block' => 12,
            'prompt_kind' => 'completion',
            'start_date' => $endDate,
            'plan_hash' => 'programme-completion',
            'source_key' => hash('sha256', json_encode(['programme-completion', $a->id], JSON_THROW_ON_ERROR)),
        ];
    }

    public static function recordCompletionPrompt(Apprentice $a, ?User $actor = null): ?CareersPrompt
    {
        $comp = self::completionSource($a);
        if (! $comp) {
            return null;
        }
        $existing = CareersPrompt::where('source_key', $comp['source_key'])->first();
        if ($existing) {
            return $existing;
        }
        $owner = $a->careers_adviser_id ? User::find($a->careers_adviser_id) : null;
        if (! $owner || ! StaffDuties::has($owner, 'careers_adviser')) {
            return null;
        }
        $comp['recipient_id'] = $owner->id;
        $prompt = CareersPrompt::create($comp);
        self::event($prompt, $actor?->id, 'recorded', $actor ? 'completion' : 'command');

        return $prompt;
    }

    public static function resolveFollowupItem(Apprentice $a, User $actor): CareersPrompt
    {
        if ($comp = self::recordCompletionPrompt($a, $actor)) {
            return $comp;
        }
        $existing = CareersPrompt::where('apprentice_id', $a->id)
            ->orderByRaw("case when prompt_kind = 'completion' then 0 else 1 end")
            ->orderByDesc('id')
            ->first();
        if ($existing) {
            return $existing;
        }
        $recipientId = $a->careers_adviser_id ?: $actor->id;
        $sourceKey = hash('sha256', json_encode(['careers-followup', $a->id], JSON_THROW_ON_ERROR));
        $prompt = CareersPrompt::firstOrCreate(
            ['source_key' => $sourceKey],
            [
                'apprentice_id' => $a->id,
                'recipient_id' => $recipientId,
                'block' => 12,
                'prompt_kind' => 'followup',
                'start_date' => today()->toDateString(),
                'plan_hash' => 'careers-followup',
            ]
        );
        if ($prompt->wasRecentlyCreated) {
            self::event($prompt, $actor->id, 'recorded', 'followup');
        }

        return $prompt;
    }

    public static function linkSmartAction(Apprentice $a, User $actor, int $smartActionId): CareersPrompt
    {
        return DB::transaction(function () use ($a, $actor, $smartActionId): CareersPrompt {
            $action = SmartAction::where('apprentice_id', $a->id)->whereKey($smartActionId)->first();
            if (! $action) {
                throw ValidationException::withMessages([
                    'smart_action_id' => 'Choose an existing SMART action belonging to this apprentice.',
                ]);
            }
            $prompt = self::resolveFollowupItem($a, $actor);
            $prompt->linked_smart_action_id = $action->id;
            $prompt->save();
            self::event($prompt, $actor->id, 'action_linked', 'adviser');

            return $prompt->fresh(['linkedSmartAction']);
        });
    }

    public static function closeItem(Apprentice $a, User $actor, string $note): CareersPrompt
    {
        return DB::transaction(function () use ($a, $actor, $note): CareersPrompt {
            $prompt = self::resolveFollowupItem($a, $actor);
            $prompt->closed_at = now();
            $prompt->closed_by = $actor->id;
            $prompt->closure_note = trim($note);
            if (! $prompt->seen_at) {
                $prompt->seen_at = now();
            }
            $prompt->save();
            self::event($prompt, $actor->id, 'item_closed', 'adviser');

            return $prompt->fresh(['linkedSmartAction']);
        });
    }

    public static function due(Apprentice $a): array
    {
        $plan=DeliveryPlan::approved($a);
        if (! $plan) { return []; }
        return array_values(array_filter($plan['blocks'],fn($b)=>in_array($b['number'],[10,11],true) && $b['start']<=today()->toDateString()));
    }

    public static function worklist($apprentices): array
    {
        $items=[];
        foreach($apprentices as $a) {
            $plan=DeliveryPlan::approved($a);if(! $plan){continue;}
            $adviser=$a->careersAdviser;
            foreach(self::due($a) as $block) {
                $valid= $adviser && StaffDuties::has($adviser,'careers_adviser');
                $source=$valid ? self::source($a,$plan,$block) : null;
                $items[]=['apprentice'=>$a,'block'=>$block,'source'=>$source,'prompt'=>$source ? CareersPrompt::where('source_key',$source['source_key'])->first() : null,'owner_ok'=>$valid];
            }
        }
        return $items;
    }

    public static function generate(bool $record=false, ?User $actor=null): array
    {
        if($actor){abort_unless(LearningAccess::manager($actor),403);}
        $run=function() use($record,$actor): array {
            if($record && $actor){$actor=User::whereKey($actor->id)->lockForUpdate()->firstOrFail();abort_unless(LearningAccess::manager($actor),403);}
            $counts=['due'=>0,'eligible'=>0,'owner_checks'=>0,'already_recorded'=>0,'created'=>0];
            Apprentice::orderBy('id')->chunkById(50,function($people) use(&$counts,$record,$actor): void {
                foreach($people as $a) {
                    if($record){$a=Apprentice::whereKey($a->id)->lockForUpdate()->firstOrFail();if($a->programme_id){$a->programmeRecord()->lockForUpdate()->first();}IndividualDeliveryPlan::where('apprentice_id',$a->id)->lockForUpdate()->first();}
                    $owner=$a->careers_adviser_id ? User::whereKey($a->careers_adviser_id)->when($record,fn($q)=>$q->lockForUpdate())->first() : null;
                    $comp = self::completionSource($a);
                    if ($comp) {
                        $counts['due']++;
                        if (! $owner || ! StaffDuties::has($owner, 'careers_adviser')) {
                            $counts['owner_checks']++;
                        } else {
                            $counts['eligible']++;
                            $comp['recipient_id'] = $owner->id;
                            if (CareersPrompt::where('source_key', $comp['source_key'])->exists()) {
                                $counts['already_recorded']++;
                            } elseif ($record) {
                                $p = CareersPrompt::create($comp);
                                self::event($p, $actor?->id, 'recorded', $actor ? 'administrator' : 'command');
                                $counts['created']++;
                            }
                        }
                    }
                    $plan=DeliveryPlan::approved($a);if(! $plan){continue;}
                    foreach(self::due($a) as $b) {
                        $counts['due']++;
                        if(! $owner || ! StaffDuties::has($owner,'careers_adviser')){$counts['owner_checks']++;continue;}
                        $counts['eligible']++;$source=self::source($a,$plan,$b);
                        if(CareersPrompt::where('source_key',$source['source_key'])->exists()){$counts['already_recorded']++;continue;}
                        if($record){$p=CareersPrompt::create($source);self::event($p,$actor?->id,'recorded',$actor?'administrator':'command');$counts['created']++;}
                    }
                }
            });
            return $counts;
        };
        return $record ? DB::transaction($run) : $run();
    }

    public static function seen(CareersPrompt $prompt, User $user): void
    {
        abort_unless(StaffDuties::has($user,'careers_adviser') && $prompt->recipient_id===$user->id,403);
        DB::transaction(function() use($prompt,$user): void {
            $a=Apprentice::whereKey($prompt->apprentice_id)->lockForUpdate()->firstOrFail();
            if($a->programme_id){$a->programmeRecord()->lockForUpdate()->first();}
            IndividualDeliveryPlan::where('apprentice_id',$a->id)->lockForUpdate()->first();
            $fresh=User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless(StaffDuties::has($fresh,'careers_adviser') && $a->careers_adviser_id===$fresh->id,403);
            $p=CareersPrompt::whereKey($prompt->id)->lockForUpdate()->firstOrFail();$plan=DeliveryPlan::approved($a);
            $b=collect(self::due($a))->firstWhere('number',$p->block);
            abort_unless($plan && $b && self::source($a,$plan,$b)['source_key']===$p->source_key,403);
            if(! $p->seen_at){$p->seen_at=now();$p->save();self::event($p,$fresh->id,'seen','adviser');}
        });
    }

    private static function event(CareersPrompt $p, ?int $actor, string $event, string $origin): void
    {
        DB::table('careers_prompt_events')->insert(['careers_prompt_id'=>$p->id,'actor_id'=>$actor,'event'=>$event,'origin'=>$origin,'created_at'=>now()]);
    }
}
