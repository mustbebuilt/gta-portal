<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CareersPrompt extends Model
{
    protected $fillable=['apprentice_id','recipient_id','block','prompt_kind','start_date','plan_hash','source_key','linked_smart_action_id','closed_at','closed_by','closure_note'];

    protected function casts(): array
    {
        return ['recipient_id'=>'integer','apprentice_id'=>'integer','block'=>'integer','start_date'=>'date','seen_at'=>'datetime','linked_smart_action_id'=>'integer','closed_at'=>'datetime','closed_by'=>'integer'];
    }

    public function linkedSmartAction()
    {
        return $this->belongsTo(SmartAction::class, 'linked_smart_action_id');
    }
}
