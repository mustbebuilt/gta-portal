<?php
namespace App\Http\Controllers;

use App\Models\ProgressReviewDraft;
use App\Models\SignedReviewRecord;
use App\Support\LearningAccess;
use App\Support\PrivateEvidence;
use App\Support\ReviewPdfDistribution;
use App\Support\ReviewQualitySamples;
use App\Support\SignedReviews;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SignedReviewController extends Controller
{
    public function form(Request $r,ProgressReviewDraft $review)
    {
        $a=$review->apprentice;abort_unless(SignedReviews::allowed($r->user(),$a),403);
        $records=SignedReviewRecord::where('progress_review_draft_id',$review->id)->orderByDesc('id')->get();
        $manager=LearningAccess::manager($r->user());
        return view('reviews.signed',['review'=>$review,'apprentice'=>$a,'records'=>$records,'manager'=>$manager,'canConfirm'=>SignedReviews::canConfirm($r->user(),$a),'cycle'=>SignedReviews::cycle($a),
            'deliveries'=>ReviewPdfDistribution::forRecords($records->pluck('id')->all()),
            'samples'=>$manager?ReviewQualitySamples::forRecords($records->pluck('id')->all()):collect(),
            'sampleOwners'=>$manager?\App\Models\User::where('active',true)->whereIn('role',['admin','ceo','tutor'])->orderBy('name')->get(['id','name']):collect()]);
    }
    public function upload(Request $r,ProgressReviewDraft $review)
    {
        abort_unless(SignedReviews::canConfirm($r->user(),$review->apprentice),403);
        $rules=['version'=>['required','integer'],'file'=>['required','file','mimes:pdf','extensions:pdf','max:15360'],'source_reference'=>['required','string','max:2000'],'identity_reference'=>['required','string','max:2000'],'copy_checked'=>['accepted'],'signatures_checked'=>['accepted']];
        foreach(['apprentice','employer','mentor'] as $role){$rules[$role.'_name']=['required','string','max:300'];$rules[$role.'_date']=['required','date_format:Y-m-d','before_or_equal:today'];}
        $data=$r->validate($rules);
        $record=SignedReviews::prepare($review,$r->user(),$r->file('file'),$data);
        ReviewPdfDistribution::dispatchForPaper($record,$r->user());
        return back()->with('status','Signed review confirmed and complete. The next review is due '.$record->meeting_date->copy()->addDays(70)->format('j F Y').', 70 days after the meeting. A copy of the signed PDF has been sent to the Tutor, the apprentice and the authorised employer representative where their details are current.');
    }
    public function confirm(Request $r,SignedReviewRecord $record)
    {
        $a=\App\Models\Apprentice::findOrFail($record->apprentice_id);
        abort_unless(SignedReviews::canConfirm($r->user(),$a),403);
        $r->validate(['version'=>['required','integer'],'content_checked'=>['accepted'],'identity_checked'=>['accepted'],'signatures_checked'=>['accepted']]);
        SignedReviews::confirm($record,$r->user(),$r->integer('version'));
        ReviewPdfDistribution::dispatchForPaper($record->fresh(),$r->user());
        return back()->with('status','Signed review confirmed and complete. The next review is due 70 days after the meeting date.');
    }
    public function retryPdf(Request $r,SignedReviewRecord $record)
    {
        $a=\App\Models\Apprentice::findOrFail($record->apprentice_id);
        abort_unless(SignedReviews::canConfirm($r->user(),$a),403);
        abort_unless($record->checked_at && !$record->withdrawn_at && ($record->snapshot['origin']??null)!=='electronic',409,'Only a completed paper review can resend its PDF.');
        abort_unless(ReviewPdfDistribution::forRecords([$record->id])->whereIn('status',['held','failed'])->isNotEmpty(),409,'There is no held or failed PDF copy to resend.');
        ReviewPdfDistribution::dispatchForPaper($record,$r->user());
        return back()->with('status','Held or failed PDF copies were retried. Copies already sent were not sent again.');
    }
    public function sample(Request $r,SignedReviewRecord $record)
    {
        abort_unless(LearningAccess::manager($r->user()),403);
        $d=$r->validate(['version'=>['required','integer','min:1'],'finding'=>['required',Rule::in(ReviewQualitySamples::FINDINGS)],'notes'=>['required','string','max:4000'],'follow_up'=>['nullable','required_if:finding,Follow-up needed','string','max:4000'],'follow_up_owner_id'=>['nullable','required_if:finding,Follow-up needed','integer',Rule::exists('users','id')->where('active',true)],'follow_up_due'=>['nullable','required_if:finding,Follow-up needed','date_format:Y-m-d','after_or_equal:today']]);
        ReviewQualitySamples::recordForPaper($r->user(),(int)$r->session()->get('auth_version',0),$record,$d);
        return back()->with('status','Quality sample recorded separately. The completed review, its signatures, PDF and dates are unchanged.');
    }
    public function withdraw(Request $r,SignedReviewRecord $record)
    {
        abort_unless(LearningAccess::manager($r->user()),403);
        $data=$r->validate(['version'=>['required','integer'],'reason'=>['required','string','max:2000']]);SignedReviews::withdraw($record,$r->user(),$data['version'],$data['reason']);
        return back()->with('status','Signed-copy confirmation/evidence withdrawn. File and history remain; the tracked reference is recalculated from remaining checked meetings.');
    }
    public function download(Request $r,SignedReviewRecord $record)
    {
        $a=\App\Models\Apprentice::findOrFail($record->apprentice_id);abort_unless(SignedReviews::allowed($r->user(),$a),403);
        abort_unless(SignedReviews::intact($record),409);abort_unless(PrivateEvidence::exists($record->file),404);abort_unless(PrivateEvidence::matchesHash($record->file),409);
        return PrivateEvidence::download($record->file);
    }

    public function reconciliationAddendum(Request $r, SignedReviewRecord $record)
    {
        $a = \App\Models\Apprentice::findOrFail($record->apprentice_id);
        abort_unless(SignedReviews::allowed($r->user(), $a), 403);
        abort_unless(SignedReviews::intact($record), 409);
        abort_unless(PrivateEvidence::exists($record->file), 404);
        abort_unless(PrivateEvidence::matchesHash($record->file), 409);
        $chronology = \App\Support\ElectronicReviews::reconciliationChronology(null, $record);
        abort_unless($chronology !== null, 404);

        return \App\Support\PortalPdf::response(
            'pdf.review-reconciliation-addendum',
            ['chronology' => $chronology, 'issuedAt' => now()],
            'GTA-reconciliation-addendum-review-'.$record->progress_review_draft_id.'-v'.$record->review_version
        );
    }
}
