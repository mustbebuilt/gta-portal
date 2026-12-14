<?php

namespace Tests\Feature;

use App\Mail\CompletedProgressReviewMail;
use App\Models\Apprentice;
use App\Models\ElectronicReviewSigner as Signer;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\LearningTask;
use App\Models\MonthlyScorecard;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft as Review;
use App\Models\Qualification;
use App\Models\SignedReviewRecord;
use App\Models\SmartAction;
use App\Models\TrainingTopic;
use App\Models\TrainingSession;
use App\Models\User;
use App\Support\ApprenticeReminderSources;
use App\Support\ElectronicReviews as E;
use App\Support\EmployerActions;
use App\Support\PrivateEvidence;
use App\Support\ReviewAutomation;
use App\Support\ReviewBriefs;
use App\Support\ReviewReminders;
use App\Support\SignedReviews;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\AuditFault;
use Tests\TestCase;

class ElectronicReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function fixture(bool $prepare = true, bool $withTargets = false): array
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $checker = User::factory()->create(['role' => 'ceo']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $mentor = User::factory()->create(['role' => 'mentor', 'name' => 'Fictional Progress Mentor']);
        $learner = User::factory()->create(['role' => 'apprentice', 'name' => 'Fictional Apprentice']);
        $employer = User::factory()->create(['role' => 'employer', 'name' => 'Fictional Employer Representative']);
        $e = Employer::factory()->create(['name' => 'Fictional Signing Employer']);
        $programme = Programme::where('standard_code','ST0499')->where('version','1.3')->first() ?? Programme::factory()->create(['standard_code'=>'ST0499','version'=>'1.3']);
        $a = Apprentice::factory()->create(['first_name' => 'Fictional', 'last_name' => 'Apprentice', 'reference' => 'E-SIGN-'.bin2hex(random_bytes(4)), 'employer_id' => $e->id, 'programme_id' => $programme->id, 'user_id' => $learner->id, 'mentor_id' => $mentor->id, 'tutor_id' => $tutor->id, 'start_date' => today()->subDays(200)]);
        $blocks = collect(range(0, 11))->map(fn ($n) => ['start' => $a->start_date->copy()->addDays($n * 20)->toDateString(), 'end' => $a->start_date->copy()->addDays($n * 20 + 19)->toDateString(), 'hours' => $n === 11 ? 0 : 10])->all();
        $url = '/apprentices/'.$a->id.'/delivery-plan';
        $this->actingAs($admin)->post($url.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();
        $this->post($url.'/details', ['version' => 1, 'source_ref' => 'Fictional source plan', 'ksb_ref' => 'Fictional mapping', 'qualifications_ref' => 'Fictional requirements', 'release_ref' => 'Fictional release', 'target_hours' => 110, 'basis' => 'Full training retained'])->assertSessionHasNoErrors();
        $this->actingAs($checker)->post($url.'/approve', ['version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1])->assertSessionHasNoErrors();
        $plan = IndividualDeliveryPlan::where('apprentice_id', $a->id)->firstOrFail();
        $grant = EmployerActions::grant($admin, $admin->auth_version, $a, ['user_id' => $employer->id, 'version' => 0, 'identity_reference' => 'Fictional named account checks']);
        $authority = E::saveAuthority($admin, $admin->auth_version, $a, $grant, ['version' => 0, 'authority_reference' => 'PRIVATE-AUTHORITY-REFERENCE', 'expires_on' => today()->addDays(90)->toDateString()]);
        $target = null;
        if ($withTargets) {
            MonthlyScorecard::factory()->create([
                'apprentice_id' => $a->id, 'month' => today()->subDays(12)->format('Y-m'),
                'comment' => 'More confident checking brake components',
            ]);
            TrainingSession::factory()->create([
                'members' => [$a->id], 'session_date' => today()->subDays(14),
                'name' => 'Autocare workshop', 'delivered_learning' => 'Identify braking components',
            ]);
            $submitted = now()->subDays(15);
            LearningTask::factory()->create([
                'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'b1-t5',
                'theme' => 'Workshop checks', 'status' => 'Approved', 'submitted_at' => $submitted,
                'template' => ['kind' => 'impact', 'fields' => [
                    ['role' => 'apprentice', 'type' => 'score', 'key' => 'start_score_1', 'name' => 'start_score_1'],
                    ['role' => 'apprentice', 'type' => 'text', 'key' => 'end_new_capability', 'name' => 'end_new_capability'],
                ]],
                'submissions' => [[
                    'submitted_at' => $submitted->toIso8601String(),
                    'answers' => ['end_new_capability' => 'I can check and record brake disc wear.', 'evidence_references' => 'PRIVATE-REFLECTION-EVIDENCE'],
                    'decision' => ['status' => 'Approved', 'date' => $submitted->toDateString()],
                ]],
            ]);
            $target = SmartAction::factory()->create([
                'apprentice_id' => $a->id, 'created_by' => $tutor->id, 'title' => 'Complete the brake inspection worksheet',
            ]);
            SmartAction::factory()->create([
                'apprentice_id' => $a->id, 'created_by' => $tutor->id, 'title' => 'Unshared fictional action',
            ]);
        }
        $fields = ['reviewDate' => today()->subDays(10)->toDateString(), 'trainingFrom' => today()->subDays(80)->toDateString(), 'mentor' => $mentor->name, 'tutor' => $tutor->name, 'employerRep' => $employer->name, 'method' => 'Face to face', 'attendance' => 'Present', 'judgement' => 'On track', 'learning' => 'Fictional recorded training', 'progressDiscussion' => 'Progress checked against sources', 'previousCheck' => 'Existing action plan checked', 'previousNotes' => 'Recorded previous targets checked', 'planChange' => 'No', 'planChangeNotes' => 'No change agreed', 'newNeeds' => 'No', 'sharedSupport' => 'PRIVATE-SUPPORT-NEVER-SHARE', 'summary' => 'Fictional three-way discussion', 'absence' => 'Not applicable', 'trainingChecked' => 1, 'targetsAgreed' => 1, 'providerPrepared' => 1, 'safetyAnswer'=>'no'];
        if ($withTargets) {
            $fields['format83'] = 'simple83';
            $fields['checked83'] = 1;
            $fields['safetyAnswer'] = 'yes';
            $fields['safetyFollowup'] = 'PRIVATE-INCIDENT-REFERENCE';
        }
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews', ['fields' => $fields])->assertSessionHasNoErrors();
        $review = Review::where('apprentice_id', $a->id)->firstOrFail();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$review->id.'/ready', ['version' => 1, 'confirmed' => 1])->assertSessionHasNoErrors();
        $review->refresh();
        $p = $prepare ? E::prepare($tutor, $tutor->auth_version, $review, ['version' => $review->version, 'authority_id' => $authority->id, 'expires_on' => today()->addDays(20)->toDateString()]) : null;

        return compact('a', 'admin', 'checker', 'tutor', 'mentor', 'learner', 'employer', 'grant', 'authority', 'plan', 'review', 'p', 'e', 'target');
    }

    public function test_short_review_uses_existing_three_party_signing_without_private_support_or_legacy_packet_changes(): void
    {
        $f=$this->fixture(false);$r=$f['review'];$a=$f['a'];
        $this->actingAs($f['tutor'])->post(route('reviews.reopen',[$a,$r]),['version'=>$r->version,'reason'=>'Use shorter review layout'])->assertSessionHasNoErrors();$r->refresh();
        $fields=collect($r->fields)->only(['reviewDate','trainingFrom','mentor','tutor','employerRep','method','attendance','judgement','summary','planChange','newNeeds','safetyAnswer'])->all();
        $fields['format83']='simple83';$fields['checked83']=1;
        $signoff = route('electronic-reviews.prepare-form', $r);
        $this->post(route('reviews.update', [$a, $r]), [
            'version' => $r->version, 'fields' => $fields, 'after_save' => 'signoff',
            'prepare_plan_hash' => $f['plan']->approved['hash'],
        ])->assertRedirect($signoff)->assertSessionHasNoErrors();
        $r->refresh();
        $this->get($signoff)->assertOk()->assertSee('Prepare private preview')->assertSee($f['employer']->name)
            ->assertSee('value="'.$f['authority']->id.'" selected', false);
        $this->assertDatabaseCount('electronic_review_packets', 0);
        $f['review']=$r;$f['p']=E::prepare($f['tutor'],$f['tutor']->auth_version,$r,['version'=>$r->version,'authority_id'=>$f['authority']->id,'expires_on'=>today()->addDays(20)->toDateString()]);
        $this->assertSame('simple83',$f['p']->snapshot['document']['layout83']);
        $this->assertStringNotContainsString('PRIVATE-SUPPORT-NEVER-SHARE',json_encode($f['p']->snapshot['document']));
        $this->assertSame(E::FIELDS,E::displayFields(['fields'=>[]]));
        $packetUrl = route('electronic-reviews.show', $f['p']);
        $this->get(route('reviews.edit', [$a, $r]))->assertOk()
            ->assertSee('Check and release for signatures')->assertSee($packetUrl, false);
        $this->actingAs($f['learner'])->get(route('experience.home'))->assertOk()->assertDontSee($packetUrl, false);
        $this->release($f);
        foreach(['learner','employer','mentor'] as $role)E::respond($f[$role],$f[$role]->auth_version,$f['p']->fresh(),$this->data($f,$f[$role]));
        $this->assertSame(3,Signer::where('packet_id',$f['p']->id)->where('state','Signed')->count());
        $packet=$f['p']->fresh();
        $this->assertSame('Checked',$packet->state);
        $record=SignedReviewRecord::findOrFail($packet->signed_review_record_id);
        $this->assertNull($record->checked_by);
        $this->assertTrue(E::recordIntact($packet,$record));
        $this->assertDatabaseCount('signed_review_records',1);
    }

    public function test_review_sign_off_shows_next_action_for_each_account(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-30 10:00:00'));
        $f = $this->fixture(false, withTargets: true);
        $review = $f['review'];
        $tutor = $f['tutor'];
        $staffReview = $this->actingAs($tutor)->get(route('reviews.edit', [$f['a'], $review]))->assertOk();
        $prepare = route('electronic-reviews.prepare-form', $review);

        $this->actingAs($tutor)->get($prepare)->assertOk()->assertSee('Prepare private preview');
        $this->post($prepare, [
            'version' => $review->version, 'authority_id' => $f['authority']->id,
            'expires_on' => today()->addDays(14)->toDateString(), 'action_ids' => [$f['target']->id],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $f['p'] = \App\Models\ElectronicReviewPacket::where('active_review_id', $review->id)->firstOrFail();
        $url = route('electronic-reviews.show', $f['p']);
        $this->get($url)->assertOk()->assertSee('Check and release for signatures');
        $this->actingAs($f['learner'])->get($url)->assertForbidden();
        $this->actingAs($tutor)->post(route('electronic-reviews.release', $f['p']), [
            'version' => $f['p']->version, 'sharing_checked' => 1,
        ])->assertSessionHasNoErrors();

        $this->actingAs($f['learner'])->get(route('experience.home'))->assertSee($url, false);
        $learnerReview = $this->get($url)->assertOk()->assertSee('Your signature is needed')->assertSee('0 of 3 signed')
            ->assertSee('Sign as Apprentice')->assertDontSee('PRIVATE-SUPPORT-NEVER-SHARE')
            ->assertSee('reviews121.css', false)
            ->assertSeeInOrder(['1. Progress', '2. Discussion', '3. Targets', '4. Finish'])
            ->assertSee('Fictional recorded training')
            ->assertSee('Fictional three-way discussion')
            ->assertSee($f['target']->title)
            ->assertSee('Progress at a glance')
            ->assertSee('Apprenticeship journey')
            ->assertSee('I can check and record brake disc wear.')
            ->assertDontSee('PRIVATE-REFLECTION-EVIDENCE')
            ->assertSee('Upcoming teaching (next 10 Scheme of Work weeks)')
            ->assertSee('Date TBC')
            ->assertSee('Identify braking components')
            ->assertSee('More confident checking brake components')
            ->assertSee('<summary>Supporting figures</summary>', false)
            ->assertDontSee('Review period and supporting figures')
            ->assertSee('Accidents, injuries and near misses')
            ->assertSee('I checked the progress figures and current plan')
            ->assertSee('class="r121-review-fields" disabled', false)
            ->assertDontSee('name="after_save"', false)
            ->assertDontSee('PRIVATE-INCIDENT-REFERENCE')
            ->assertDontSee('Fictional source plan')
            ->assertDontSee('Unshared fictional action');
        $reviewHeadings = [
            'Progress at a glance', 'Apprenticeship journey', 'Training since the last review and what’s next',
            'What can they do now?', 'Monthly tutor snapshots',
            'Review meeting', 'SMART targets', '4. Finish',
        ];
        $staffReview->assertSeeInOrder($reviewHeadings);
        $learnerReview->assertSeeInOrder($reviewHeadings);
        $this->post(route('electronic-reviews.respond', $f['p']), $this->data($f, $f['learner']))->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('Your signature is recorded')->assertDontSee('Sign the review');

        $this->actingAs($tutor)->get(route('electronic-reviews.index'))->assertOk()
            ->assertSee('Waiting for Employer representative and Learning & Progress Mentor')->assertSee($url, false);
        MonthlyScorecard::where('apprentice_id', $f['a']->id)->update(['comment' => 'Later monthly update']);
        $this->actingAs($f['employer'])->get(route('employer-actions.index'))->assertSee($url, false);
        $this->get($url)->assertOk()->assertSee('Sign as Employer representative')->assertSee('1 of 3 signed')
            ->assertSee('More confident checking brake components')->assertDontSee('Later monthly update');
        $this->post(route('electronic-reviews.respond', $f['p']), $this->data($f, $f['employer']))->assertSessionHasNoErrors();

        $this->actingAs($f['mentor'])->get(route('electronic-reviews.index', ['filter' => 'mine']))
            ->assertSee('Your signature is needed')->assertSee($url, false);
        $this->get($url)->assertOk()
            ->assertSee('Sign as Learning & Progress Mentor')->assertSee('2 of 3 signed');
        $this->assertNull(SignedReviews::cycle($f['a'])['next_due']);
        $this->post(route('electronic-reviews.respond', $f['p']), $this->data($f, $f['mentor']))->assertSessionHasNoErrors();
        $this->assertSame('Checked', $f['p']->fresh()->state);
        $this->actingAs($tutor)->get($url)->assertOk()->assertSee('Completed automatically')
            ->assertDontSee('Confirm review and retain PDF');
        $this->actingAs($f['learner'])->get($url)->assertOk()->assertSee('Review complete');
        $this->get(route('electronic-reviews.pdf', $f['p']))->assertOk()->assertDownload();
        $this->assertSame('2027-01-29', SignedReviews::cycle($f['a'])['next_due']);
        $stored = $f['p']->fresh()->snapshot['document']['review_sections'];
        $this->assertCount(10, $stored['snapshot']['sow_upcoming']['weeks']);
        $this->assertSame('Yes', $stored['safety_answer']);
        $this->assertStringNotContainsString('PRIVATE-INCIDENT-REFERENCE', json_encode($stored));
        $this->travelBack();
    }

    private function invalid(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected validation failure');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
    }

    private function release(array $f): void
    {
        E::release($f['tutor'], $f['tutor']->auth_version, $f['p'], 1);
    }

    private function data(array $f, User $u, string $decision = 'Signed'): array
    {
        $s = Signer::where('packet_id', $f['p']->id)->where('user_id', $u->id)->firstOrFail();

        return ['version' => $s->version, 'document_hash' => $f['p']->snapshot_hash, 'current_password' => 'password', 'typed_name' => $u->name, 'confirmed' => true, 'decision' => $decision, 'reason' => $decision === 'Declined' ? 'PRIVATE-DECLINE-REASON' : null];
    }

    private function sign(array $f, User $u): void
    {
        E::respond($u, $u->auth_version, $f['p']->fresh(), $this->data($f, $u));
    }

    private function allSigned(array $f): void
    {
        $this->release($f);
        foreach (['learner', 'employer', 'mentor'] as $role) {
            $this->sign($f, $f[$role]);
        }
    }

    /** Reviews now complete automatically at the third signature; return the record created. */
    private function confirm(array $f): SignedReviewRecord
    {
        return SignedReviewRecord::where('progress_review_draft_id', $f['p']->progress_review_draft_id)->whereNull('withdrawn_at')->latest('id')->firstOrFail();
    }

    public function test_authority_is_separate_from_reply_access_and_manager_only_with_private_reference(): void
    {
        $f = $this->fixture(false);
        extract($f);
        $this->actingAs($admin)->get('/apprentices/'.$a->id.'/review-signing-authority')->assertOk()->assertSee('PRIVATE-AUTHORITY-REFERENCE');
        $this->actingAs($tutor)->get('/apprentices/'.$a->id.'/review-signing-authority')->assertForbidden();
        $this->actingAs($employer)->get('/apprentices/'.$a->id.'/review-signing-authority')->assertForbidden();
        $this->assertStringNotContainsString('PRIVATE-AUTHORITY-REFERENCE', DB::table('review_signing_authorities')->value('authority_reference'));
        $this->assertArrayNotHasKey('authority_reference', $authority->toArray());
        E::revokeAuthority($admin, $admin->auth_version, $authority, 1, 'Fictional authority revoked');
        $this->invalid(fn () => E::prepare($tutor, $tutor->auth_version, $review, ['version' => 2, 'authority_id' => $authority->id, 'expires_on' => today()->addDay()->toDateString()]));
    }

    public function test_prepared_preview_has_three_distinct_slots_and_never_shares_restricted_source(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->assertDatabaseCount('electronic_review_signers', 3);
        $this->assertTrue(E::intact($p));
        $this->assertTrue(E::current($p));
        $this->assertSame('Draft', $p->state);
        $this->assertNull(SignedReviews::cycle($a)['next_due']);
        $this->assertArrayNotHasKey('snapshot', $p->toArray());
        $this->actingAs($tutor)->get('/review-signing/'.$p->id)->assertOk()->assertSee('Fictional recorded training')->assertDontSee('PRIVATE-SUPPORT-NEVER-SHARE')->assertDontSee('PRIVATE-AUTHORITY-REFERENCE')->assertHeader('Referrer-Policy', 'no-referrer');
        foreach ([$learner, $employer] as $u) {
            $this->actingAs($u)->get('/review-signing/'.$p->id)->assertForbidden();
        }
    }

    public function test_preparation_requires_frozen_current_plan_participant_names_and_current_authority(): void
    {
        $f = $this->fixture(false);
        extract($f);
        $r = $review->fields;
        $r['employerRep'] = 'Different Person';
        $review->fields = $r;
        $review->save();
        $this->invalid(fn () => E::prepare($tutor, $tutor->auth_version, $review, ['version' => 2, 'authority_id' => $authority->id, 'expires_on' => today()->addDay()->toDateString()]));
        $this->assertDatabaseCount('electronic_review_packets', 0);
        $r['employerRep'] = $employer->name;
        $review->fields = $r;
        $review->state = 'Draft';
        $review->save();
        $this->invalid(fn () => E::prepare($tutor, $tutor->auth_version, $review, ['version' => 2, 'authority_id' => $authority->id, 'expires_on' => today()->addDay()->toDateString()]));
    }

    public function test_duplicate_active_packet_external_copy_and_reopening_are_blocked(): void
    {
        $f = $this->fixture();
        extract($f);
        $signoff = route('electronic-reviews.prepare-form', $review);
        $this->actingAs($tutor)->get($signoff)->assertRedirect(route('electronic-reviews.show', $p));
        $this->actingAs($learner)->get($signoff)->assertForbidden();
        $this->invalid(fn () => E::prepare($tutor, $tutor->auth_version, $review, ['version' => 2, 'authority_id' => $authority->id, 'expires_on' => today()->addDay()->toDateString()]));
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews/'.$review->id.'/reopen', ['version' => 2, 'reason' => 'Must withdraw packet first'])->assertSessionHasErrors();
        $this->invalid(fn () => SignedReviews::prepare($review, $tutor, UploadedFile::fake()->createWithContent('fake.pdf', '%PDF-FICTIONAL'), ['version' => 2]));
        $this->assertDatabaseCount('signed_review_records', 0);
    }

    public function test_release_requires_explicit_sharing_check_and_keeps_same_content_for_all_participants(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->actingAs($tutor)->post('/review-signing/'.$p->id.'/release', ['version' => 1])->assertSessionHasErrors('sharing_checked');
        $this->release($f);
        foreach ([$learner, $employer, $mentor] as $u) {
            $this->actingAs($u)->get('/review-signing/'.$p->id)->assertOk()->assertSee('Fictional recorded training')->assertDontSee('PRIVATE-SUPPORT-NEVER-SHARE')->assertDontSee('PRIVATE-AUTHORITY-REFERENCE');
        }$this->assertSame($p->snapshot_hash, $p->fresh()->snapshot_hash);
    }

    public function test_signing_requires_own_account_matching_name_correct_password_exact_content_and_intent(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->release($f);
        $base = $this->data($f, $learner);
        foreach ([['current_password' => 'wrong'], ['typed_name' => $employer->name], ['document_hash' => str_repeat('a', 64)], ['confirmed' => false]] as $override) {
            $this->invalid(fn () => E::respond($learner, $learner->auth_version, $p->fresh(), [...$base, ...$override]));
        }$this->assertSame('Pending', Signer::where('role', 'apprentice')->firstOrFail()->state);
    }

    public function test_other_accounts_cannot_sign_or_read_and_signing_has_no_proxy_endpoint(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->release($f);
        foreach (['tutor', 'apprentice', 'employer', 'mentor', 'careers_adviser'] as $role) {
            $u = User::factory()->create(['role' => $role]);
            $this->actingAs($u)->get('/review-signing/'.$p->id)->assertForbidden();
            $this->post('/review-signing/'.$p->id.'/respond', $this->data($f, $learner))->assertForbidden();
        }
        $this->actingAs($admin)->post('/review-signing/'.$p->id.'/respond', $this->data($f, $learner))->assertForbidden();
        $this->assertSame(0, Signer::where('state', 'Signed')->count());
    }

    public function test_signature_is_encrypted_identity_bound_and_duplicate_or_stale_posts_do_not_replace_it(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->release($f);
        $data = $this->data($f, $learner);
        $this->sign($f, $learner);
        $s = Signer::where('role', 'apprentice')->firstOrFail();
        $this->assertTrue(E::signerIntact($s, $p));
        $this->assertArrayNotHasKey('attestation', $s->toArray());
        $this->assertStringNotContainsString(E::INTENT, DB::table('electronic_review_signers')->where('id', $s->id)->value('attestation'));
        $before = $s->getAttributes();
        $this->assertSame('already_signed', E::respond($learner, $learner->auth_version, $p->fresh(), $data)['outcome']);
        $this->assertSame($before, $s->fresh()->getAttributes());
        $this->assertSame(1, DB::table('electronic_review_events')->where('packet_id', $p->id)->where('event', 'participant_signed')->count());
        $stale = $data;
        $stale['decision'] = 'Declined';
        $stale['reason'] = 'Late change of mind';
        $this->invalid(fn () => E::respond($learner, $learner->auth_version, $p->fresh(), $stale));
        $this->assertSame($before, $s->fresh()->getAttributes());
        $this->assertNull(SignedReviews::cycle($a)['next_due']);
    }

    public function test_third_signature_completes_review_and_updates_cycle_without_independent_check(): void
    {
        $f = $this->fixture();
        extract($f);
        $before = $review->getAttributes();
        $this->release($f);
        $url = route('electronic-reviews.show', $p);
        $this->actingAs($learner)->get(route('experience.home'))->assertOk()
            ->assertSee('Read and sign your review')->assertSee($url, false);
        $this->actingAs($employer)->get(route('employer-actions.index'))->assertOk()
            ->assertSee('Read and sign the review')->assertSee($url, false)->assertSee('No other requests');
        $this->actingAs($mentor)->get(route('home.index'))->assertOk()
            ->assertSee('Read and sign the review')->assertSee($url, false);
        foreach ([$learner, $employer] as $participant) {
            E::respond($participant, $participant->auth_version, $p->fresh(), $this->data($f, $participant));
        }
        $this->assertSame('Released', $p->fresh()->state);
        $this->assertNull(SignedReviews::cycle($a)['next_due']);
        $result = E::respond($mentor, $mentor->auth_version, $p->fresh(), $this->data($f, $mentor));
        $this->assertSame('completed', $result['outcome']);
        $this->actingAs($learner)->get(route('experience.home'))->assertOk()->assertDontSee($url, false);
        $this->assertSame('Checked', $p->fresh()->state);
        $record = $this->confirm($f);
        $this->assertTrue(E::completedIntact($p->fresh()));
        $this->assertTrue(SignedReviews::intact($record));
        $this->assertSame(today()->subDays(10)->addDays(70)->toDateString(), SignedReviews::cycle($a)['next_due']);
        $this->assertSame(SignedReviews::cycle($a)['next_due'], $result['next_due']);
        $this->assertSame($before, $review->fresh()->getAttributes());
        $this->assertTrue(PrivateEvidence::matchesHash($record->file));
        $this->assertSame('electronic', $record->snapshot['origin']);
        $this->assertSame('third_signature', $record->snapshot['completion_basis']);
        $this->actingAs($learner)->get('/review-signing/'.$p->id.'/record.pdf')->assertOk()->assertDownload();
        $this->actingAs($employer)->get('/review-signing/'.$p->id.'/record.pdf')->assertOk();
        if ($dir = getenv('GTA_QA_EXPORT_DIR')) {
            file_put_contents($dir.'/electronic-review.pdf', Storage::disk('local')->get($record->file['path']));
        }
    }

    public function test_independent_confirm_route_is_removed_and_repeat_submission_is_harmless(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->allSigned($f);
        $this->actingAs($checker)->post('/review-signing/'.$p->id.'/confirm', ['version' => $p->fresh()->version, 'check_reference' => 'Source'])->assertNotFound();
        $repeat = E::respond($mentor, $mentor->auth_version, $p->fresh(), $this->data($f, $mentor));
        $this->assertSame('already_signed', $repeat['outcome']);
        $this->assertDatabaseCount('signed_review_records', 1);
    }

    public function test_decline_stops_further_signatures_retains_private_reason_and_requires_withdraw_reissue(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->release($f);
        $this->sign($f, $learner);
        E::respond($employer, $employer->auth_version, $p->fresh(), $this->data($f, $employer, 'Declined'));
        $this->assertSame('Declined', $p->fresh()->state);
        $this->invalid(fn () => $this->sign($f, $mentor));
        $this->assertDatabaseCount('signed_review_records', 0);
        $this->actingAs($learner)->get('/review-signing/'.$p->id)->assertOk()->assertDontSee('PRIVATE-DECLINE-REASON');
        $this->actingAs($tutor)->get('/review-signing/'.$p->id)->assertOk()->assertSee('PRIVATE-DECLINE-REASON');
        E::withdraw($tutor, $tutor->auth_version, $p->fresh(), $p->fresh()->version, 'Reconcile wording');
        $this->assertSame('Withdrawn', $p->fresh()->state);
        $this->assertSame('Signed', Signer::where('role', 'apprentice')->firstOrFail()->state);
        $this->assertNull($p->fresh()->active_review_id);
    }

    public function test_identity_role_contact_auth_or_assigned_mentor_changes_block_pending_signing(): void
    {
        foreach (['name', 'email', 'auth', 'active', 'mentor'] as $case) {
            $f = $this->fixture();
            extract($f);
            $this->release($f);
            if ($case === 'name') {
                $learner->name = 'New Name';
            }if ($case === 'email') {
                $learner->email = 'changed-'.bin2hex(random_bytes(3)).'@example.test';
            }if ($case === 'auth') {
                $learner->auth_version++;
            }if ($case === 'active') {
                $learner->active = false;
            }$learner->save();
            if ($case === 'mentor') {
                $a->mentor_id = null;
                $a->save();
            }$this->assertFalse(E::current($p->fresh()));
        }
    }

    public function test_expiry_and_authority_revocation_or_grant_reverification_block_pending_records(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->release($f);
        E::revokeAuthority($admin, $admin->auth_version, $authority, 1, 'Revoked authority');
        $this->assertFalse(E::current($p->fresh()));
        $this->invalid(fn () => $this->sign($f, $learner));
        E::saveAuthority($admin, $admin->auth_version, $a, $grant, ['version' => 2, 'authority_reference' => 'Renewed authority', 'expires_on' => today()->addDays(90)->toDateString()]);
        $this->assertFalse(E::current($p->fresh()));
        $f = $this->fixture();
        $this->release($f);
        $this->travel(21)->days();
        $this->assertFalse(E::current($f['p']->fresh()));
        $this->invalid(fn () => $this->sign($f, $f['learner']));
    }

    public function test_current_plan_or_source_change_blocks_release_signing_and_confirmation(): void
    {
        $f = $this->fixture();
        extract($f);
        $fields = $review->fields;
        $fields['summary'] = 'Unexpected source change';
        $review->fields = $fields;
        $review->save();
        $this->assertFalse(E::current($p));
        $this->invalid(fn () => $this->release($f));
        $f = $this->fixture();
        extract($f);
        $this->release($f);
        $this->sign($f, $learner);
        $this->sign($f, $employer);
        $plan->active = false;
        $plan->save();
        $this->invalid(fn () => $this->sign($f, $mentor));
        $this->assertDatabaseCount('signed_review_records', 0);
    }

    public function test_successor_apprentice_and_revoked_employer_cannot_read_predecessor_record(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->release($f);
        $replacement = User::factory()->create(['role' => 'apprentice', 'name' => $learner->name]);
        $a->user_id = $replacement->id;
        $a->save();
        $this->actingAs($learner)->get('/review-signing/'.$p->id)->assertForbidden();
        $this->actingAs($replacement)->get('/review-signing/'.$p->id)->assertForbidden();
        EmployerActions::revoke($admin, $admin->auth_version, $grant, $grant->version, 'Employer changed');
        $this->actingAs($employer)->get('/review-signing/'.$p->id)->assertForbidden();
    }

    public function test_checked_withdrawal_recalculates_cycle_retains_pdf_and_allows_source_reopen(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->allSigned($f);
        $record = $this->confirm($f);
        E::withdraw($checker, $checker->auth_version, $p->fresh(), $p->fresh()->version, 'PRIVATE-WITHDRAWAL-REFERENCE');
        $this->assertNull(SignedReviews::cycle($a)['next_due']);
        $this->assertNotNull($record->fresh()->withdrawn_at);
        $this->assertTrue(SignedReviews::intact($record->fresh()));
        $this->actingAs($learner)->get('/review-signing/'.$p->id)->assertOk()->assertSee('Withdrawn. Previous decisions')->assertDontSee('PRIVATE-WITHDRAWAL-REFERENCE');
        $this->get('/review-signing/'.$p->id.'/record.pdf')->assertOk()->assertDownload('Withdrawn-original-electronic-review-'.$p->id.'.pdf');
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews/'.$review->id.'/reopen', ['version' => 2, 'reason' => 'Correct source'])->assertSessionHasNoErrors();
        $this->assertSame('Draft', $review->fresh()->state);
    }

    public function test_existing_signed_copy_withdraw_route_also_withdraws_electronic_packet_atomically(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->allSigned($f);
        $record = $this->confirm($f);
        $this->actingAs($checker)->post('/signed-review-records/'.$record->id.'/withdraw', ['version' => 1, 'reason' => 'Legacy route correction'])->assertSessionHasNoErrors();
        $this->assertSame('Withdrawn', $p->fresh()->state);
        $this->assertNull($p->fresh()->active_review_id);
        $this->assertNull(SignedReviews::cycle($a)['next_due']);
    }

    public function test_signature_packet_or_completion_corruption_does_not_count_as_completed_review(): void
    {
        $f = $this->fixture();
        extract($f);
        $this->allSigned($f);
        $record = $this->confirm($f);
        $s = Signer::where('packet_id', $p->id)->where('role', 'apprentice')->firstOrFail();
        $payload = $s->attestation;
        $payload['name'] = 'Other person';
        $s->attestation = $payload;
        $s->save();
        $this->assertFalse(E::completedIntact($p->fresh()));
        $this->assertFalse(SignedReviews::intact($record));
        $this->assertNull(SignedReviews::cycle($a)['next_due']);
        $this->actingAs($checker)->get('/review-signing/'.$p->id.'/record.pdf')->assertStatus(409);
    }

    public function test_file_corruption_is_refused_on_participant_download(): void
    {
        $f = $this->fixture();
        $this->allSigned($f);
        $record = $this->confirm($f);
        Storage::disk('local')->put($record->file['path'], 'BAD-BYTES');
        $this->actingAs($f['learner'])->get('/review-signing/'.$f['p']->id.'/record.pdf')->assertStatus(409);
    }

    public function test_audit_failure_rolls_back_participant_decision_without_partial_signature(): void
    {
        $f = $this->fixture();
        $this->release($f);
        AuditFault::install('reject_e_sign', 'electronic_review_events', 'Fictional event failure');
        $this->actingAs($f['learner'])->post('/review-signing/'.$f['p']->id.'/respond', $this->data($f, $f['learner']))->assertStatus(500);
        $this->assertSame('Released', $f['p']->fresh()->state);
        $this->assertSame(0, Signer::where('state', 'Signed')->count());
    }

    public function test_final_audit_failure_keeps_signatures_leaves_no_orphan_pdf_and_staff_can_retry(): void
    {
        $f = $this->fixture();
        AuditFault::install('reject_e_final', 'electronic_review_events', 'Fictional final event failure', 'completed_at_third_signature');
        $this->allSigned($f);
        $this->assertDatabaseCount('signed_review_records', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles('electronic-review-records'));
        $this->assertSame('All signed', $f['p']->fresh()->state);
        $this->assertSame(3, Signer::where('packet_id', $f['p']->id)->where('state', 'Signed')->count());
        $this->assertTrue(E::completionRetryAllowed($f['p']->fresh()));
        DB::statement('DROP TRIGGER reject_e_final');
        $this->actingAs($f['tutor'])->post(route('electronic-reviews.complete', $f['p']), ['version' => $f['p']->fresh()->version])->assertSessionHasNoErrors();
        $this->assertSame('Checked', $f['p']->fresh()->state);
        $this->assertDatabaseCount('signed_review_records', 1);
    }

    public function test_signing_rate_limit_is_applied_to_real_route_and_password_is_not_flashed(): void
    {
        $f = $this->fixture();
        $this->release($f);
        $this->actingAs($f['learner']);
        $d = $this->data($f, $f['learner']);
        $d['current_password'] = 'SECRET-WRONG-PASSWORD';
        for ($i = 0; $i < 6; $i++) {
            $this->post('/review-signing/'.$f['p']->id.'/respond', $d)->assertSessionHasErrors('current_password');
        }$this->assertNull(session()->getOldInput('current_password'));
        $this->post('/review-signing/'.$f['p']->id.'/respond', $d)->assertStatus(429);
    }

    public function test_signing_due_item_and_checked_cycle_feed_existing_reminders_without_private_text(): void
    {
        $f = $this->fixture();
        extract($f);
        ProgrammeOutcome::create(['apprentice_id' => $a->id, 'context' => ['status' => 'Active', 'sourceRef' => 'Fictional programme source']]);
        $this->release($f);
        $source = ApprenticeReminderSources::build($a)['source'];
        $this->assertSame('review_signing', $source['items'][0]['kind']);
        $this->assertStringNotContainsString('PRIVATE-', json_encode($source));
        $this->assertSame(route('electronic-reviews.show', $p), ApprenticeReminderSources::link($a, $source['items'][0]));
        $this->sign($f, $learner);
        $this->assertNull(ApprenticeReminderSources::build($a)['source']);
        $this->sign($f, $employer);
        $this->sign($f, $mentor);
        $record = $this->confirm($f);
        $this->travel(61)->days();
        $position = ReviewReminders::position($a);
        $this->assertTrue($position['due']);
        $this->assertSame($record->id, $position['cycle']['latest_record_id']);
        $this->assertCount(2, $position['items']);
    }

    public function test_unauthenticated_inactive_and_other_learner_cannot_reach_signing_records(): void
    {
        $this->get('/review-signing')->assertRedirect('/login');
        $f = $this->fixture();
        $this->release($f);
        $u = User::factory()->create(['role' => 'apprentice', 'active' => false]);
        $this->actingAs($u)->get('/review-signing')->assertForbidden();
        $this->actingAs($f['learner'])->get('/review-signing?filter=mine')->assertOk()->assertSee($f['a']->reference);
    }

    public function test_reads_and_signatures_send_no_external_message_or_change_training_or_gateway(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        $f = $this->fixture();
        $this->release($f);
        $this->sign($f, $f['learner']);
        $this->sign($f, $f['employer']);
        Mail::assertNothingSent();

        // Third valid signature completes the review and dispatches only the 3 individual completed-review PDFs
        $this->sign($f, $f['mentor']);
        $this->confirm($f);
        foreach (['learning_tasks', 'qualifications', 'gateway_readiness_checks', 'survey_receipts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Mail::assertSent(CompletedProgressReviewMail::class, 3);
        Http::assertNothingSent();
    }

    public function test_automation_captures_current_topic_qualification_otj_and_plan_facts_without_private_notes(): void
    {
        $f = $this->fixture(false);
        extract($f);
        $r = Review::factory()->create(['apprentice_id' => $a->id, 'author_id' => $tutor->id]);
        $topic = TrainingTopic::create(['apprentice_id' => $a->id, 'subject' => 'english', 'level' => 2, 'topic' => 'Purpose', 'area' => 'Reading', 'planned_hours' => 2]);
        $topic->status = 'Completed';
        $topic->completion_date = today()->subDay();
        $topic->save();
        Qualification::create(['apprentice_id' => $a->id, 'subject' => 'maths', 'type' => 'Functional Skills', 'title' => 'Maths Level 2', 'level' => 2, 'status' => 'Working towards', 'start_date' => today()->subYear(), 'notes' => 'PRIVATE-QUAL-NOTE']);
        $source = ReviewBriefs::source($a, $r, today()->subDays(70)->toDateString(), today()->toDateString());
        $notes = ReviewBriefs::suggest($source);
        $this->assertStringContainsString('English assigned topics: 1/1 completed', $notes['progressDiscussion']);
        $this->assertStringContainsString('Maths Level 2', $notes['progressDiscussion']);
        $this->assertStringContainsString('Current recorded OTJ subtotal:', $notes['progressDiscussion']);
        $this->assertStringContainsString('Historical completeness is not verified', $notes['progressDiscussion']);
        $this->assertStringNotContainsString('PRIVATE-QUAL-NOTE', json_encode($source));
        $this->assertStringNotContainsString('PRIVATE-SUPPORT-NEVER-SHARE', json_encode($source));
        $this->assertArrayNotHasKey('captured_at', $source['automation']['otj']);
    }

    public function test_automation_source_change_stops_stale_application_and_resets_manual_agreement_checks(): void
    {
        $f = $this->fixture(false);
        extract($f);
        $r = Review::factory()->create(['apprentice_id' => $a->id, 'author_id' => $tutor->id]);
        $d = ['version' => 1, 'period_from' => today()->subDays(70)->toDateString(), 'period_to' => today()->toDateString()];
        $b = ReviewBriefs::prepare($tutor, $tutor->auth_version, $r, $d);
        Qualification::create(['apprentice_id' => $a->id, 'subject' => 'maths', 'type' => 'Functional Skills', 'title' => 'Maths', 'level' => 2, 'status' => 'Achieved', 'achievement_date' => today()]);
        $this->invalid(fn () => ReviewBriefs::apply($tutor, $tutor->auth_version, $b, ['version' => 1, 'selected' => ['summary'], 'text' => ['summary' => 'Checked factual summary']]));
        $b = ReviewBriefs::prepare($tutor, $tutor->auth_version, $r, $d);
        ReviewBriefs::apply($tutor, $tutor->auth_version, $b, ['version' => 1, 'selected' => ['summary'], 'text' => ['summary' => 'Checked factual summary']]);
        $this->assertFalse($r->fresh()->fields['targetsAgreed']);
        $this->assertFalse($r->fresh()->fields['providerPrepared']);
        $this->assertFalse($r->fresh()->fields['trainingChecked']);
    }

    public function test_current_names_are_suggested_but_no_meeting_participation_or_judgement_is_invented(): void
    {
        $f = $this->fixture(false);
        extract($f);
        $d = ReviewAutomation::defaults($a);
        $this->assertSame($mentor->name,$d['mentor']);
        $this->assertSame($tutor->name,$d['tutor']);
        $this->assertSame($employer->name,$d['employerRep']);
        foreach (['reviewDate', 'attendance', 'judgement', 'targetsAgreed'] as $key) {
            $this->assertArrayNotHasKey($key,$d);
        }$this->actingAs($tutor)->get('/apprentices/'.$a->id.'/reviews/new')->assertOk()->assertSee('name="fields[employerRep]" value="'.e($employer->name).'"',false)->assertSee($mentor->name);
    }

    public function test_any_signing_order_stays_open_at_two_and_completes_at_three_with_seventy_day_reference(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-19 10:00:00'));
        $f = $this->fixture();
        $this->assertSame('2026-12-09', $f['review']->fields['reviewDate']);
        $this->release($f);
        $url = route('electronic-reviews.show', $f['p']);
        $this->actingAs($f['mentor'])->post(route('electronic-reviews.respond', $f['p']), $this->data($f, $f['mentor']))
            ->assertRedirect($url)->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, 'Still waiting for: Apprentice') && str_contains($s, 'Employer representative'));
        $this->actingAs($f['employer'])->post(route('electronic-reviews.respond', $f['p']), $this->data($f, $f['employer']))->assertSessionHasNoErrors();
        $this->assertSame('Released', $f['p']->fresh()->state);
        $this->assertDatabaseCount('signed_review_records', 0);
        $this->assertNull(SignedReviews::cycle($f['a'])['next_due']);

        $last = $this->data($f, $f['learner']);
        $this->actingAs($f['learner'])->post(route('electronic-reviews.respond', $f['p']), $last)
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, 'the review is complete') && str_contains($s, '17 February 2027'));
        $this->assertSame('Checked', $f['p']->fresh()->state);
        $this->assertSame('2027-02-17', SignedReviews::cycle($f['a'])['next_due']);
        $page = $this->get($url)->assertOk()->assertSee('Review complete')->assertSee('Download signed review PDF')->assertDontSee('This record changed');

        // Refresh and resubmit the last signature: one completion, one date, no duplicate signature or error.
        $this->post(route('electronic-reviews.respond', $f['p']), $last)->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertDontSee('This record changed');
        $this->assertDatabaseCount('signed_review_records', 1);
        $this->assertSame(3, Signer::where('packet_id', $f['p']->id)->where('state', 'Signed')->count());
        $this->assertSame(1, DB::table('electronic_review_events')->where('packet_id', $f['p']->id)->where('event', 'completed_at_third_signature')->count());
        $this->assertSame(3, DB::table('electronic_review_events')->where('packet_id', $f['p']->id)->where('event', 'participant_signed')->count());
        $this->assertSame('2027-02-17', SignedReviews::cycle($f['a'])['next_due']);
        $this->assertNull(E::nextSignature($f['learner']));
        $this->assertNull(E::nextSignature($f['mentor']));
        $this->travelBack();
    }

    public function test_completed_pdf_shows_completion_basis_signers_and_excludes_private_notes(): void
    {
        $f = $this->fixture(false, withTargets: true);
        $f['p'] = E::prepare($f['tutor'], $f['tutor']->auth_version, $f['review'], ['version' => $f['review']->version, 'authority_id' => $f['authority']->id, 'expires_on' => today()->addDays(20)->toDateString(), 'action_ids' => [$f['target']->id]]);
        $this->allSigned($f);
        $p = $f['p']->fresh();
        $this->assertSame('Checked', $p->state);
        $html = view('pdf.electronic-review', ['packet' => $p, 'document' => $p->snapshot['document'], 'signers' => Signer::where('packet_id', $p->id)->orderBy('role')->get(), 'checkedName' => 'Completed automatically when the third signature was recorded', 'checkedAt' => $p->checked_at->toIso8601String(), 'completionBasis' => 'third_signature', 'nextDue' => '1 January 2027', 'logo' => ''])->render();
        $this->assertStringContainsString('<h2>Completion</h2>', $html);
        $this->assertStringNotContainsString('Independent check', $html);
        foreach (['mentor', 'employer', 'learner'] as $role) {
            $this->assertStringContainsString(e($f[$role]->name), $html);
        }
        foreach (['PRIVATE-SUPPORT-NEVER-SHARE', 'PRIVATE-INCIDENT-REFERENCE', 'PRIVATE-REFLECTION-EVIDENCE', 'PRIVATE-AUTHORITY-REFERENCE', 'Unshared fictional action'] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
        $record = $this->confirm($f);
        $this->assertTrue(PrivateEvidence::matchesHash($record->file));
    }

    public function test_stale_copy_and_revoked_authority_block_completion_separately(): void
    {
        $f = $this->fixture();
        $this->release($f);
        $this->sign($f, $f['learner']);
        $this->sign($f, $f['employer']);
        $stale = $this->data($f, $f['mentor']);
        $stale['document_hash'] = str_repeat('a', 64);
        $this->actingAs($f['mentor'])->post(route('electronic-reviews.respond', $f['p']), $stale)->assertSessionHasErrors();
        $this->assertSame('Released', $f['p']->fresh()->state);
        $this->assertDatabaseCount('signed_review_records', 0);

        $g = $this->fixture();
        $this->release($g);
        $this->sign($g, $g['learner']);
        $this->sign($g, $g['employer']);
        E::revokeAuthority($g['admin'], $g['admin']->auth_version, $g['authority'], $g['authority']->fresh()->version, 'Fictional authority revoked');
        $this->actingAs($g['mentor'])->post(route('electronic-reviews.respond', $g['p']), $this->data($g, $g['mentor']))->assertSessionHasErrors();
        $this->assertSame('Released', $g['p']->fresh()->state);
        $this->assertDatabaseCount('signed_review_records', 0);
        $this->actingAs($g['tutor'])->get(route('electronic-reviews.show', $g['p']))->assertOk()->assertSee('GTA needs to check this record');
    }

    public function test_quality_sample_is_recorded_separately_and_leaves_completion_and_dates_intact(): void
    {
        $sampled = $this->fixture();
        $this->allSigned($sampled);
        $plain = $this->fixture();
        $this->allSigned($plain);
        $dueBefore = [SignedReviews::cycle($sampled['a'])['next_due'], SignedReviews::cycle($plain['a'])['next_due']];
        $packetBefore = $sampled['p']->fresh()->getAttributes();
        $url = route('electronic-reviews.show', $sampled['p']);
        $this->actingAs($sampled['tutor'])->post(route('electronic-reviews.sample', $sampled['p']), ['version' => $sampled['p']->fresh()->version, 'finding' => 'No issues', 'notes' => 'Tutor cannot sample'])->assertForbidden();
        $this->actingAs($sampled['checker'])->get($url)->assertOk()->assertSee('Quality sample');
        $this->post(route('electronic-reviews.sample', $sampled['p']), [
            'version' => $sampled['p']->fresh()->version, 'finding' => 'Follow-up needed', 'notes' => 'Fictional sample notes',
            'follow_up' => 'Check action wording', 'follow_up_owner_id' => $sampled['tutor']->id, 'follow_up_due' => today()->addDays(7)->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('review_quality_samples', 1);
        $this->assertSame($packetBefore, $sampled['p']->fresh()->getAttributes());
        foreach ([$sampled, $plain] as $f) {
            $this->assertSame('Checked', $f['p']->fresh()->state);
            $this->assertTrue(E::completedIntact($f['p']->fresh()));
            $this->assertTrue(SignedReviews::intact($this->confirm($f)));
        }
        $this->assertSame($dueBefore, [SignedReviews::cycle($sampled['a'])['next_due'], SignedReviews::cycle($plain['a'])['next_due']]);
        $this->get($url)->assertOk()->assertSee('Fictional sample notes')->assertSee('Follow-up needed');
        $this->get(route('electronic-reviews.index', ['filter' => 'sampled']))->assertOk()->assertSee($url, false)
            ->assertDontSee(route('electronic-reviews.show', $plain['p']), false);
    }

    public function test_reconcile_command_previews_legacy_fully_signed_reviews_and_applies_only_named_packets(): void
    {
        $f = $this->fixture();
        AuditFault::install('reject_e_legacy', 'electronic_review_events', 'Fictional legacy hold', 'completed_at_third_signature');
        $this->allSigned($f);
        DB::statement('DROP TRIGGER reject_e_legacy');
        $this->assertSame('All signed', $f['p']->fresh()->state);
        $this->artisan('gta:reviews-reconcile-signed')->expectsOutputToContain('"affected": 1')->expectsOutputToContain('"ready": 1')->assertSuccessful();
        $this->assertSame('All signed', $f['p']->fresh()->state);
        $this->artisan('gta:reviews-reconcile-signed', ['--apply' => true, '--actor' => $f['checker']->email])->assertFailed();
        $this->artisan('gta:reviews-reconcile-signed', ['--apply' => true, '--actor' => $f['tutor']->email, '--packet' => [$f['p']->id]])->assertFailed();
        $this->assertSame('All signed', $f['p']->fresh()->state);
        $this->artisan('gta:reviews-reconcile-signed', ['--apply' => true, '--actor' => $f['checker']->email, '--packet' => [$f['p']->id]])->expectsOutputToContain('"outcome": "completed"')->assertSuccessful();
        $this->assertSame('Checked', $f['p']->fresh()->state);
        $this->assertSame('legacy_reconciliation', $this->confirm($f)->snapshot['completion_trigger']);
    }

    /** Final GTA instructions (Review 5): the preview shows every check; apply is explicit, once-only and silent. */
    public function test_reconcile_preview_reports_each_check_and_apply_is_admin_explicit_silent_and_once_only(): void
    {
        Mail::fake();
        $f = $this->fixture();
        AuditFault::install('reject_e_legacy2', 'electronic_review_events', 'Fictional legacy hold', 'completed_at_third_signature');
        $this->allSigned($f);
        // Control: a second fully signed packet whose approved delivery plan changes after signing.
        $control = $this->fixture();
        $this->allSigned($control);
        DB::statement('DROP TRIGGER reject_e_legacy2');
        $control['plan']->refresh();
        $control['plan']->forceFill(['approved' => array_replace($control['plan']->approved, ['hash' => str_repeat('d', 64)])])->save();
        $this->assertSame(['All signed', 'All signed'], [$f['p']->fresh()->state, $control['p']->fresh()->state]);

        $run = function (array $options): array {
            \Illuminate\Support\Facades\Artisan::call('gta:reviews-reconcile-signed', $options);

            return json_decode(\Illuminate\Support\Facades\Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        };

        $preview = $run(['--packet' => [$f['p']->id, $control['p']->id, '00000000-0000-0000-0000-000000000000']]);
        $this->assertSame(['preview', 2, 1, 1], [$preview['mode'], $preview['affected'], $preview['ready'], $preview['blocked']]);
        $rows = collect($preview['packets'])->keyBy('packet_id');
        $ready = $rows[$f['p']->id];
        $meeting = $f['review']->fields['reviewDate'];
        $this->assertSame($meeting, $ready['meeting_date']);
        $this->assertSame(\Illuminate\Support\Carbon::parse($meeting)->addDays(70)->toDateString(), $ready['expected_next_due']);
        $this->assertSame($ready['review_version_signed'], $ready['review_version_current']);
        $this->assertTrue($ready['snapshot_intact']);
        $this->assertTrue($ready['plan_hash_matches']);
        $this->assertTrue($ready['authority']['ok']);
        $this->assertTrue($ready['bindings_current']);
        $this->assertNull($ready['blocker']);
        $this->assertSame([0, 0], [$ready['existing_records_for_review'], $ready['existing_completed_records_same_meeting']]);
        $this->assertCount(3, $ready['signers']);
        $this->assertSame(['apprentice', 'employer', 'mentor'], array_column($ready['signers'], 'role'));
        foreach ($ready['signers'] as $signer) {
            $this->assertSame('Signed', $signer['state']);
            $this->assertTrue($signer['attestation_valid']);
        }
        $this->assertTrue($ready['binding_comparison']['rebuilt']);
        $this->assertTrue($ready['binding_comparison']['plan_hash_matches']);
        // Shareable output: initials only, never full participant names.
        $this->assertStringNotContainsString($f['employer']->name, json_encode($preview));
        $this->assertSame('F. E. R.', collect($ready['signers'])->firstWhere('role', 'employer')['initials']);

        $blocked = $rows[$control['p']->id];
        $this->assertFalse($blocked['plan_hash_matches']);
        $this->assertStringContainsString('delivery plan changed', $blocked['blocker']);
        $this->assertSame('not_found', collect($preview['requested_not_selected'])->firstWhere('packet_id', '00000000-0000-0000-0000-000000000000')['status']);
        $this->assertSame(['All signed', 'All signed'], [$f['p']->fresh()->state, $control['p']->fresh()->state]);

        // Apply with an Administrator and only the approved packet.
        $applied = $run(['--apply' => true, '--actor' => $f['admin']->email, '--packet' => [$f['p']->id]]);
        $this->assertSame('admin', $applied['actor_role']);
        $this->assertSame('completed', $applied['results'][0]['outcome']);
        $this->assertSame(\Illuminate\Support\Carbon::parse($meeting)->addDays(70)->toDateString(), $applied['results'][0]['next_due']);
        $this->assertSame('Checked', $f['p']->fresh()->state);
        $this->assertSame('All signed', $control['p']->fresh()->state);
        $this->assertSame(3, Signer::where('packet_id', $f['p']->id)->where('state', 'Signed')->count());
        $this->assertSame(1, SignedReviewRecord::where('progress_review_draft_id', $f['review']->id)->count());
        $this->assertSame('Ready for signatures', $f['review']->fresh()->state);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('review_pdf_deliveries', 0);
        $this->assertDatabaseCount('review_appointments', 0);

        // A repeat run does nothing and reports the existing completion instead.
        $repeat = $run(['--apply' => true, '--actor' => $f['admin']->email, '--packet' => [$f['p']->id]]);
        $this->assertSame([], $repeat['results']);
        $existing = $repeat['requested_not_selected'][0];
        $this->assertSame(['already_completed', 'Checked', true], [$existing['status'], $existing['state'], $existing['completed_record_intact']]);
        $this->assertSame(1, SignedReviewRecord::where('progress_review_draft_id', $f['review']->id)->count());
        Mail::assertNothingSent();
    }

    /** MySQL JSON columns reorder object keys (shorter keys first). A completed record must still verify. */
    public function test_completed_record_stays_intact_after_mysql_style_json_key_reordering(): void
    {
        $f = $this->fixture();
        $this->allSigned($f);
        $record = $this->confirm($f);
        $this->assertTrue(SignedReviews::intact($record));

        $mysqlOrder = function (array $value) use (&$mysqlOrder): array {
            if (! array_is_list($value)) {
                uksort($value, fn ($x, $y) => [strlen((string) $x), (string) $x] <=> [strlen((string) $y), (string) $y]);
            }

            return array_map(fn ($v) => is_array($v) ? $mysqlOrder($v) : $v, $value);
        };
        DB::table('signed_review_records')->where('id', $record->id)->update([
            'snapshot' => json_encode($mysqlOrder($record->snapshot), JSON_THROW_ON_ERROR),
            'file' => json_encode($mysqlOrder($record->file), JSON_THROW_ON_ERROR),
        ]);
        $reordered = SignedReviewRecord::findOrFail($record->id);
        $this->assertSame('mentor_date', array_key_first($reordered->snapshot['signatories']));

        $this->assertTrue(E::recordIntact($f['p']->fresh(), $reordered));
        $this->assertTrue(SignedReviews::intact($reordered));
        $meeting = $f['review']->fields['reviewDate'];
        $this->assertSame(\Illuminate\Support\Carbon::parse($meeting)->addDays(70)->toDateString(), SignedReviews::cycle($f['a']->fresh())['next_due']);
        $this->actingAs($f['tutor'])->get(route('electronic-reviews.pdf', $f['p']))->assertOk()->assertDownload();

        \Illuminate\Support\Facades\Artisan::call('gta:reviews-record-check', ['record' => $record->id]);
        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($report['signed_review_intact']);
        $this->assertTrue($report['packet']['record_intact_against_packet']);
        $this->assertTrue($report['file']['exists']);
        $this->assertTrue($report['file']['hash_matches']);
        $this->assertNotContains(false, $report['checks']);
        $this->assertSame(\Illuminate\Support\Carbon::parse($meeting)->addDays(70)->toDateString(), $report['cycle']['next_due']);
    }

    /** After completion the signing draft keeps its state, but staff are no longer told to continue it. */
    public function test_completed_review_is_not_offered_as_open_work_to_continue(): void
    {
        $f = $this->fixture();
        $editUrl = route('reviews.edit', [$f['a'], $f['review']]);
        $this->actingAs($f['tutor'])->get(route('home.index'))->assertOk()->assertSee($editUrl, false);
        $this->assertSame(1, Review::whereKey($f['review']->id)->openWork()->count());

        $this->allSigned($f);
        $this->assertSame('Checked', $f['p']->fresh()->state);
        $this->assertSame('Ready for signatures', $f['review']->fresh()->state);
        $this->assertSame(0, Review::whereKey($f['review']->id)->openWork()->count());

        $this->actingAs($f['tutor'])->get(route('home.index'))->assertOk()->assertDontSee($editUrl, false);
        $this->get(route('attention.index'))->assertOk()->assertDontSee($editUrl, false);
        $this->assertNotSame('draft', \App\Support\ReviewStateRouter::nextAction($f['a'], $f['tutor'])['state']);
        $this->get(route('reviews.index', ['search' => $f['a']->reference]))->assertOk()
            ->assertSee('Latest review completed · signed copy held')
            ->assertDontSee('Saved review ready for signatures');

        // Withdrawing the completed record for correction makes the review open work again.
        SignedReviewRecord::where('progress_review_draft_id', $f['review']->id)->update(['withdrawn_at' => now()]);
        $this->assertSame(1, Review::whereKey($f['review']->id)->openWork()->count());
    }
}

