<?php
namespace Tests\Feature;

use App\Models\ManagementPack;
use App\Models\ProgressReviewDraft;
use App\Models\SignedReviewRecord;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Support\PrivateEvidence;
use App\Support\ReviewNextStep;
use App\Support\SignedReviews;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

/** Paper progress reviews: the Tutor (or an Administrator/CEO) uploads, checks all three signatures and confirms once. */
class SignedReviewRecordTest extends TestCase
{
    use LazilyRefreshDatabase,CreatesOperationalPlan;

    private function readyFixture(int $daysAgo=10): array
    {
        Storage::fake('local');$f=$this->approvedFixture();[$a,$admin,$ceo,$tutor,$learner,$adviser,$plan]=$f;
        $mentor=$this->newActor('mentor');$a->mentor_id=$mentor->id;$a->save();
        $review=$this->readyReview($a,$tutor,$mentor,$daysAgo);
        return [...$f,$mentor,$review];
    }
    private function readyReview($a,$tutor,$mentor,int $daysAgo): ProgressReviewDraft
    {
        $date=today()->subDays($daysAgo)->toDateString();
        $fields=['reviewDate'=>$date,'trainingFrom'=>today()->subDays($daysAgo+60)->toDateString(),'mentor'=>$mentor->name,'tutor'=>$tutor->name,'employerRep'=>'Fictional Employer Representative','method'=>'Face to face','attendance'=>'Present','judgement'=>'Behind plan','previousCheck'=>'Existing action plan checked','planChange'=>'No','summary'=>'Fictional recorded three-way review','learning'=>'Recorded learning checked','progressDiscussion'=>'Evidence and gaps discussed','previousNotes'=>'N/A','planChangeNotes'=>'N/A','sharedSupport'=>'N/A','absence'=>'N/A','newNeeds'=>'No','trainingChecked'=>1,'targetsAgreed'=>1,'providerPrepared'=>1, 'safetyAnswer'=>'no'];
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews',['fields'=>$fields])->assertSessionHasNoErrors();
        $r=ProgressReviewDraft::where('apprentice_id',$a->id)->latest('id')->firstOrFail();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$r->id.'/ready',['version'=>1,'confirmed'=>1])->assertSessionHasNoErrors();return $r->fresh();
    }
    private function copyData($a,$review): array
    {
        $pdf=$this->actingAs($a->tutor)->get('/apprentices/'.$a->id.'/reviews/'.$review->id.'/draft.pdf')->assertOk()->getContent();
        // Fictional PDF fixture exercises storage/binding. It does not validate real signatures.
        return ['version'=>$review->version,'file'=>UploadedFile::fake()->createWithContent('fictional-review-copy.pdf',$pdf),'source_reference'=>'Fictional externally signed source R'.$review->id,'identity_reference'=>'Fictional learner / authorised employer / mentor record checks','copy_checked'=>1,'signatures_checked'=>1,'apprentice_name'=>$a->first_name.' '.$a->last_name,'apprentice_date'=>today()->toDateString(),'employer_name'=>$review->fields['employerRep'],'employer_date'=>today()->toDateString(),'mentor_name'=>$review->fields['mentor'],'mentor_date'=>today()->toDateString()];
    }
    private function uploadCopy($a,$r,$actor): SignedReviewRecord
    {
        $data=$this->copyData($a,$r);$this->actingAs($actor)->post('/review-signed-copies/'.$r->id,$data)->assertSessionHasNoErrors();
        return SignedReviewRecord::where('progress_review_draft_id',$r->id)->latest('id')->firstOrFail();
    }
    private function checks($r): array {return ['version'=>$r->version,'content_checked'=>1,'identity_checked'=>1,'signatures_checked'=>1];}

    public function test_tutor_upload_confirms_once_completes_and_tracks_meeting_plus_seventy_without_rewriting_frozen_content(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();$before=$r->getAttributes();
        $this->assertNull(SignedReviews::cycle($a)['next_due']);
        $data=$this->copyData($a,$r);unset($data['signatures_checked']);
        $this->actingAs($tutor)->post('/review-signed-copies/'.$r->id,$data)->assertSessionHasErrors('signatures_checked');
        $this->assertDatabaseCount('signed_review_records',0);

        $record=$this->uploadCopy($a,$r,$tutor);
        $this->assertNotNull($record->checked_at);
        $this->assertSame($tutor->id,$record->checked_by);
        $this->assertSame($tutor->id,$record->prepared_by);
        $this->assertSame('tutor_confirmation',$record->snapshot['completion_basis']);
        $this->assertSame(['copy_prepared','signed_copy_confirmed'],array_column($record->history,'event'));
        $this->assertSame($tutor->name,$record->history[1]['name']);
        $cycle=SignedReviews::cycle($a);$this->assertSame(today()->subDays(10)->addDays(70)->toDateString(),$cycle['next_due']);$this->assertSame(1,$cycle['confirmed_count']);$this->assertSame($before,$r->fresh()->getAttributes());
        $this->assertSame(0,ReviewNextStep::for($tutor,$a)['checks']);
        $this->assertCount(1,ReviewNextStep::for($tutor,$a)['milestones']);
        $this->actingAs($tutor)->get('/reviews')->assertOk()->assertSee($cycle['next_due']);$this->get('/apprentices/'.$a->id.'/reviews/'.$r->id)->assertOk()->assertSee('Signed review source content');
        $this->get('/review-signed-copies/'.$r->id)->assertOk()->assertSee('Complete · signed copy confirmed')->assertSee('Confirmed by '.$tutor->name)->assertDontSee('different administrator');
        $this->get('/signed-review-records/'.$record->id.'/source.pdf')->assertOk()->assertDownload();
        // Already complete: no second confirmation.
        $this->actingAs($ceo)->post('/signed-review-records/'.$record->id.'/confirm',$this->checks($record))->assertSessionHasErrors('version');
        $this->assertSame(1,DB::table('signed_review_events')->where('signed_review_record_id',$record->id)->where('event','signed_copy_confirmed')->count());
        if($dir=getenv('GTA_QA_EXPORT_DIR')){$pdf=$this->get('/apprentices/'.$a->id.'/reviews/'.$r->id.'/draft.pdf')->assertOk();file_put_contents($dir.'/review-for-external-signing.pdf',$pdf->getContent());}
    }

    public function test_administrator_may_confirm_as_fallback_and_legacy_pending_copy_is_confirmed_once_by_its_tutor(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();
        $record=$this->uploadCopy($a,$r,$admin);
        $this->assertSame($admin->id,$record->checked_by);
        $this->assertNotNull(SignedReviews::cycle($a)['next_due']);

        // A copy uploaded before single confirmation existed (still pending) is confirmed once by the Tutor.
        $record->refresh();
        $this->actingAs($admin)->post('/signed-review-records/'.$record->id.'/withdraw',['version'=>$record->version,'reason'=>'Fictional: simulate legacy pending copy'])->assertSessionHasNoErrors();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$r->id.'/reopen',['version'=>$r->version,'reason'=>'Fictional legacy setup'])->assertSessionHasNoErrors();
        $legacyReview=$this->readyReview($a,$tutor,$mentor,9);
        $legacy=$this->uploadCopy($a,$legacyReview,$tutor);
        DB::table('signed_review_records')->where('id',$legacy->id)->update(['checked_at'=>null,'checked_by'=>null]);
        $legacy->refresh();
        $this->assertNull($legacy->checked_at);
        $this->actingAs($tutor)->post('/signed-review-records/'.$legacy->id.'/confirm',$this->checks($legacy))->assertSessionHasNoErrors();
        $this->assertSame($tutor->id,$legacy->fresh()->checked_by);
        $this->actingAs($tutor)->post('/signed-review-records/'.$legacy->id.'/confirm',$this->checks($legacy->fresh()))->assertSessionHasErrors('version');
    }

    public function test_register_correction_updates_current_otj_but_preserves_checked_review(): void
    {
        Storage::fake('local');
        [$a, $admin, $ceo, $tutor] = $this->approvedFixture();
        $mentor = $this->newActor('mentor');
        $a->update(['mentor_id' => $mentor->id]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $a->programme_id]);
        $session = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id, 'members' => [$a->id],
            'session_date' => today()->subDays(12), 'start_time' => '09:00', 'end_time' => '16:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
        ]);
        $marks = [
            'version' => $session->version, 'delivered_learning' => 'Fictional brake inspection practice',
            'marks' => [$a->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1]],
        ];
        $save = route('attendance.save', $session);
        $this->actingAs($tutor)->post($save, $marks)->assertSessionHasNoErrors();
        $review = $this->readyReview($a, $tutor, $mentor, 10);
        $before = $review->source_snapshot;
        $this->assertSame(360, $before['review_summary']['period_otj_minutes']);
        $record = $this->uploadCopy($a, $review, $tutor);
        $this->assertNotNull($record->fresh()->checked_at);
        $pdf = route('reviews.signed.download', $record);

        $marks['version'] = $session->fresh()->version;
        $marks['correction_reason'] = 'Checked the original arrival record.';
        $marks['marks'][$a->id]['arrival'] = '10:00';
        $this->actingAs($tutor)->post($save, $marks)->assertSessionHasNoErrors();
        $this->get(route('otj.show', $a))->assertOk()->assertSee('5.00');
        $current = $this->get(route('reviews.create', $a))->assertOk()->viewData('snapshot');
        $this->assertSame(300, $current['otj_position']['recorded_minutes']);
        $frozen = $this->get(route('reviews.edit', [$a, $review]))->assertOk()->viewData('snapshot');
        $this->assertSame($before, $frozen);
        $this->get($pdf)->assertOk()->assertDownload();
    }

    public function test_required_checks_signer_identity_dates_and_frozen_state_are_enforced(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();$data=$this->copyData($a,$r);
        $this->actingAs($tutor)->post('/review-signed-copies/'.$r->id,[...$data,'employer_name'=>'Other person'])->assertSessionHasErrors('version');
        $data=$this->copyData($a,$r);$this->actingAs($tutor)->post('/review-signed-copies/'.$r->id,[...$data,'mentor_date'=>today()->subDays(11)->toDateString()])->assertSessionHasErrors('version');
        $data=$this->copyData($a,$r);$this->actingAs($tutor)->post('/review-signed-copies/'.$r->id,[...$data,'copy_checked'=>null])->assertSessionHasErrors('copy_checked');
        $this->assertDatabaseCount('signed_review_records',0);$record=$this->uploadCopy($a,$r,$tutor);
        $this->actingAs($admin)->post('/signed-review-records/'.$record->id.'/confirm',['version'=>1])->assertSessionHasErrors('content_checked');
        $this->post('/apprentices/'.$a->id.'/reviews/'.$r->id.'/reopen',['version'=>$r->version,'reason'=>'Fictional correction'])->assertSessionHasErrors('version');
        $this->post('/signed-review-records/'.$record->id.'/withdraw',['version'=>$record->fresh()->version,'reason'=>'Wrong signed source selected'])->assertSessionHasNoErrors();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$r->id.'/reopen',['version'=>$r->version,'reason'=>'Correct the source revision'])->assertSessionHasNoErrors();
        $data=$this->copyData($a,$r->fresh());$this->actingAs($tutor)->post('/review-signed-copies/'.$r->id,$data)->assertSessionHasErrors('version');
    }

    public function test_current_assignments_and_private_download_scope_do_not_expand_to_other_roles(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();
        // The mentor is a signatory: they can view and download, but cannot upload or confirm.
        $mentorAttempt=$this->copyData($a,$r);
        $this->actingAs($mentor)->post('/review-signed-copies/'.$r->id,$mentorAttempt)->assertForbidden();
        $record=$this->uploadCopy($a,$r,$tutor);
        foreach([$learner,$adviser,$this->newActor('tutor'),$this->newActor('mentor')] as $u){
            $this->actingAs($u)->get('/review-signed-copies/'.$r->id)->assertForbidden();$this->get('/signed-review-records/'.$record->id.'/source.pdf')->assertForbidden();$this->post('/signed-review-records/'.$record->id.'/confirm',$this->checks($record))->assertForbidden();
            $this->post('/signed-review-records/'.$record->id.'/retry-pdf')->assertForbidden();$this->post('/signed-review-records/'.$record->id.'/sample',['version'=>1,'finding'=>'No issues','notes'=>'x'])->assertForbidden();
        }
        $this->actingAs($mentor)->get('/review-signed-copies/'.$r->id)->assertOk();$this->get('/signed-review-records/'.$record->id.'/source.pdf')->assertOk();
        $this->post('/signed-review-records/'.$record->id.'/confirm',$this->checks($record))->assertForbidden();
        $replacement=$this->newActor('tutor');$a->tutor_id=$replacement->id;$a->save();$this->actingAs($tutor)->get('/signed-review-records/'.$record->id.'/source.pdf')->assertForbidden();
        $this->actingAs($admin)->post('/signed-review-records/'.$record->id.'/confirm',$this->checks($record))->assertSessionHasErrors('version');
    }

    public function test_file_integrity_and_current_plan_binding_are_checked_before_download_or_upload(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();$record=$this->uploadCopy($a,$r,$tutor);
        Storage::disk('local')->put($record->file['path'],'changed bytes');
        $this->actingAs($admin)->get('/signed-review-records/'.$record->id.'/source.pdf')->assertStatus(409);
        Storage::disk('local')->delete($record->file['path']);$this->get('/signed-review-records/'.$record->id.'/source.pdf')->assertNotFound();
        $this->post('/signed-review-records/'.$record->id.'/withdraw',['version'=>$record->fresh()->version,'reason'=>'Replace unavailable file'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post('/apprentices/'.$a->id.'/delivery-plan/withdraw',['version'=>3,'reason'=>'Source applicability changed'])->assertSessionHasNoErrors();
        $this->actingAs($tutor)->post('/review-signed-copies/'.$r->id,$this->copyData($a,$r))->assertSessionHasErrors('version');
        $this->assertSame(1,SignedReviewRecord::where('progress_review_draft_id',$r->id)->count());
    }

    public function test_audit_failure_does_not_leave_orphan_files_or_partial_completion_and_duplicates_are_refused(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();$data=$this->copyData($a,$r);
        \Tests\Support\AuditFault::install('reject_signed_event','signed_review_events','Fictional audit failure');
        $this->actingAs($tutor)->post('/review-signed-copies/'.$r->id,$data)->assertStatus(500);$this->assertDatabaseCount('signed_review_records',0);$this->assertCount(0,Storage::disk('local')->allFiles('signed-review-evidence'));
        DB::statement('DROP TRIGGER reject_signed_event');$record=$this->uploadCopy($a,$r,$tutor);$data=$this->copyData($a,$r);
        $this->assertNotNull($record->checked_at);
        $this->actingAs($tutor)->post('/review-signed-copies/'.$r->id,$data)->assertSessionHasErrors('version');$this->assertCount(1,Storage::disk('local')->allFiles('signed-review-evidence'));
        \Tests\Support\AuditFault::install('reject_signed_event','signed_review_events','Fictional audit failure');
        $this->actingAs($admin)->post('/signed-review-records/'.$record->id.'/withdraw',['version'=>$record->fresh()->version,'reason'=>'Fictional withdrawal'])->assertStatus(500);$this->assertNull($record->fresh()->withdrawn_at);
    }

    public function test_latest_meeting_not_upload_date_drives_cycle_and_withdrawal_retains_history_and_old_packs(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$recent]=$this->readyFixture(10);
        $new=$this->uploadCopy($a,$recent,$tutor);
        $expected=SignedReviews::cycle($a)['next_due'];$old=$this->readyReview($a,$tutor,$mentor,100);$this->uploadCopy($a,$old,$tutor);
        $this->assertSame($expected,SignedReviews::cycle($a)['next_due']);
        $this->actingAs($admin)->post('/reports/management-packs',['title'=>'Fictional signed review position','confirmed'=>1])->assertSessionHasNoErrors();$pack=ManagementPack::firstOrFail();$snapshot=$pack->snapshot;
        $this->assertSame(2,$snapshot['apprentices'][0]['reviews']['confirmed_copies']);$this->assertSame(0,$snapshot['apprentices'][0]['reviews']['ready_for_signatures']);
        $new->refresh();$this->post('/signed-review-records/'.$new->id.'/withdraw',['version'=>$new->version,'reason'=>'Fictional source correction'])->assertSessionHasNoErrors();
        $cycle=SignedReviews::cycle($a);$this->assertSame(today()->subDays(30)->toDateString(),$cycle['next_due']);$this->assertSame('Overdue tracked reference',$cycle['status']);$this->assertSame($snapshot,$pack->fresh()->snapshot);
        $this->get('/signed-review-records/'.$new->id.'/source.pdf')->assertOk();$this->assertCount(3,$new->fresh()->history);
    }

    public function test_snapshot_corruption_is_not_a_valid_cycle_and_draft_readiness_alone_never_resets_reference(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();$this->assertNull(SignedReviews::cycle($a)['next_due']);
        $record=$this->uploadCopy($a,$r,$tutor);
        $s=$record->snapshot;$s['fields']['summary']='Unexpected edit';$record->snapshot=$s;$record->save();
        $cycle=SignedReviews::cycle($a);$this->assertSame(1,$cycle['integrity_checks']);$this->assertNull($cycle['next_due']);$this->actingAs($tutor)->get('/signed-review-records/'.$record->id.'/source.pdf')->assertStatus(409);
    }

    public function test_duplicate_completed_meeting_date_is_rejected_at_upload_and_signature_dates_do_not_extend_the_cycle(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();
        $this->uploadCopy($a,$r,$tutor);
        // A second frozen draft for the same meeting date (model level, independent of F14's UI guard).
        $again = ProgressReviewDraft::create(['apprentice_id' => $a->id, 'author_id' => $tutor->id, 'fields' => $r->fields, 'source_snapshot' => $r->source_snapshot]);
        $again->state = 'Ready for signatures';
        $again->version = 2;
        $again->save();
        $this->actingAs($tutor)->post('/review-signed-copies/'.$again->id,$this->copyData($a,$again))->assertSessionHasErrors('version');
        $this->assertSame(1,SignedReviewRecord::where('apprentice_id',$a->id)->count());
        $this->assertSame(1,SignedReviews::cycle($a)['confirmed_count']);$this->assertSame(today()->addDays(60)->toDateString(),SignedReviews::cycle($a)['next_due']);
    }

    public function test_retained_signed_source_uses_its_pinned_private_disk_after_default_upload_location_changes(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();
        config(['filesystems.disks.signed_archive'=>['driver'=>'local','root'=>storage_path('app/signed-archive'),'visibility'=>'private'],'evidence.private_disks'=>['local','signed_archive'],'evidence.disk'=>'signed_archive']);Storage::fake('signed_archive');
        $record=$this->uploadCopy($a,$r,$tutor);$this->assertSame('signed_archive',$record->file['disk']);config(['evidence.disk'=>'local']);
        $this->actingAs($admin)->get('/signed-review-records/'.$record->id.'/source.pdf')->assertOk()->assertDownload();$this->assertTrue(PrivateEvidence::matchesHash($record->file));
    }

    public function test_completed_paper_review_sends_the_signed_pdf_once_per_recipient_and_retries_only_held_copies(): void
    {
        Mail::fake();
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();
        $tutor->forceFill(['email_verified_at'=>now()])->save();$learner->forceFill(['email_verified_at'=>now()])->save();
        $record=$this->uploadCopy($a,$r,$tutor);
        $deliveries=DB::table('review_pdf_deliveries')->where('signed_review_record_id',$record->id)->get()->keyBy('recipient_role');
        $this->assertSame(['apprentice','employer','tutor'],$deliveries->keys()->sort()->values()->all());
        $this->assertTrue($deliveries->every(fn($d)=>$d->electronic_review_packet_id===null));
        $this->assertSame(['sent','sent'],[$deliveries['tutor']->status,$deliveries['apprentice']->status]);
        // No authorised employer signing authority on this fictional record: held with a reason, never guessed.
        $this->assertSame('held',$deliveries['employer']->status);
        $this->assertStringContainsString('employer',strtolower((string)$deliveries['employer']->hold_reason));
        Mail::assertSent(\App\Mail\CompletedProgressReviewMail::class,2);

        $this->actingAs($tutor)->get('/review-signed-copies/'.$r->id)->assertOk()->assertSee('PDF copies sent')->assertSee('Resend held or failed copies only');
        $this->post('/signed-review-records/'.$record->id.'/retry-pdf')->assertSessionHasNoErrors();
        Mail::assertSent(\App\Mail\CompletedProgressReviewMail::class,2);
        $this->assertSame(3,DB::table('review_pdf_deliveries')->where('signed_review_record_id',$record->id)->count());
    }

    public function test_optional_quality_sample_of_a_paper_review_changes_neither_record_pdf_nor_dates(): void
    {
        [$a,$admin,$ceo,$tutor,$learner,$adviser,$plan,$mentor,$r]=$this->readyFixture();
        $record=$this->uploadCopy($a,$r,$tutor)->fresh();
        $before=$record->getAttributes();$due=SignedReviews::cycle($a)['next_due'];$fileSha=$record->file['sha256'];
        $this->actingAs($tutor)->post('/signed-review-records/'.$record->id.'/sample',['version'=>$record->version,'finding'=>'No issues','notes'=>'Tutor cannot sample'])->assertForbidden();
        $this->actingAs($admin)->get('/review-signed-copies/'.$r->id)->assertOk()->assertSee('Quality sample (optional)');
        $this->post('/signed-review-records/'.$record->id.'/sample',['version'=>$record->version,'finding'=>'Follow-up needed','notes'=>'Fictional paper sample','follow_up'=>'Check target wording','follow_up_owner_id'=>$tutor->id,'follow_up_due'=>today()->addDays(7)->toDateString()])->assertSessionHasNoErrors();
        $sample=DB::table('review_quality_samples')->where('signed_review_record_id',$record->id)->first();
        $this->assertNotNull($sample);$this->assertNull($sample->packet_id);$this->assertSame($admin->id,(int)$sample->checker_id);
        $this->assertSame($before,$record->fresh()->getAttributes());
        $this->assertSame($due,SignedReviews::cycle($a)['next_due']);
        $this->assertTrue(PrivateEvidence::matchesHash($record->fresh()->file));$this->assertSame($fileSha,$record->fresh()->file['sha256']);
        $this->get('/review-signed-copies/'.$r->id)->assertOk()->assertSee('Fictional paper sample')->assertSee('Follow-up needed');
    }
}
