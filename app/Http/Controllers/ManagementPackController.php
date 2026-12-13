<?php
namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\ManagementPack;
use App\Models\ManagementReportCommentary;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\DirectoryCatalog;
use App\Support\LearningAccess;
use App\Support\ManagementPerformanceReportService;
use App\Support\ManagementSnapshot;
use App\Support\PortalPdf;
use App\Support\ReviewedImports;
use App\Support\TrusteeReportBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ManagementPackController extends Controller
{
    private function allowed(Request $r): void {abort_unless(LearningAccess::manager($r->user()),403);}
    private function people(Request $r)
    {
        $r->validate(['group'=>['nullable','integer','exists:tutor_groups,id']]);
        return Apprentice::with(['tutor','programmeRecord','employerRecord','groupRecord'])->when($r->filled('group'),fn($q)=>$q->where('tutor_group_id',$r->integer('group')))->orderBy('id')->get();
    }
    public function index(Request $r)
    {
        $this->allowed($r);
        $people = $this->people($r);
        $snapshot = \App\Support\ReportRead85::run($people, fn () => ManagementSnapshot::capture($people));
        $snapshot['retention_insights'] = \App\Support\MonthlyRetentionInsights::ceoSummary($r->user());
        return view('management.index',['snapshot'=>$snapshot,'groups'=>TutorGroup::orderBy('name')->get(),'packs'=>ManagementPack::orderByDesc('id')->paginate(15)]);
    }
    public function capture(Request $r)
    {
        $this->allowed($r);$r->validate(['title'=>['required','string','max:180'],'confirmed'=>['accepted']]);
        $pack=DB::transaction(function() use($r){
            $actor=\App\Models\User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();abort_unless(LearningAccess::manager($actor),403);
            $snapshot=ManagementSnapshot::capture($this->people($r));$snapshot['retention_insights']=\App\Support\MonthlyRetentionInsights::ceoSummary($actor);$snapshot['captured_actor']=['id'=>$actor->id,'name'=>$actor->name];
            $row=ManagementPack::create(['captured_by'=>$r->user()->id,'title'=>$r->input('title'),'snapshot'=>$snapshot,'snapshot_hash'=>ReviewedImports::hash($snapshot),'created_at'=>now()]);
            return $row;
        });
        return to_route('management.show',$pack)->with('status','Fixed operational management pack saved. Later source changes do not rewrite it. No external message or compliance approval recorded.');
    }
    public function show(Request $r,ManagementPack $pack)
    {
        $this->allowed($r);abort_unless(ReviewedImports::hash($pack->snapshot)===$pack->snapshot_hash,409);
        $commentaries = Schema::hasTable('management_report_commentaries')
            ? ManagementReportCommentary::with(['owner:id,name', 'recordedBy:id,name'])->where('management_pack_id', $pack->id)->orderBy('area_key')->get()->keyBy('area_key')
            : collect();
        $staffOwners = User::where('active', true)->whereIn('role', DirectoryCatalog::STAFF_ROLES)->orderBy('name')->get(['id', 'name', 'role']);
        $areas = ManagementPerformanceReportService::AREAS;

        return view('management.show', compact('pack', 'commentaries', 'staffOwners', 'areas'));
    }
    public function pdf(Request $r,ManagementPack $pack)
    {
        $this->allowed($r);abort_unless(ReviewedImports::hash($pack->snapshot)===$pack->snapshot_hash,409);
        return PortalPdf::response('pdf.management-pack',compact('pack'),'GTA-Management-Pack-'.$pack->id);
    }
    public function trustee(Request $r, ManagementPack $pack)
    {
        $this->allowed($r);
        $trustee = TrusteeReportBuilder::fromPack($pack);

        return response()
            ->view('management.trustee', compact('pack', 'trustee'))
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
    public function trusteePdf(Request $r, ManagementPack $pack)
    {
        $this->allowed($r);
        $trustee = TrusteeReportBuilder::fromPack($pack);

        return PortalPdf::response('pdf.trustee-report', compact('pack', 'trustee'), 'GTA-Trustee-Report-Pack-'.$pack->id);
    }
}
