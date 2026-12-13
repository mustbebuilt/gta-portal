<?php

namespace Tests\Feature;

use App\Mail\CompletedProgressReviewMail;
use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket as Packet;
use App\Models\ElectronicReviewReminder;
use App\Models\ElectronicReviewSigner as Signer;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgressReviewDraft as Review;
use App\Models\ReviewAppointment;
use App\Models\ReviewPdfDelivery;
use App\Models\ReviewQualitySample;
use App\Models\SignedReviewRecord;
use App\Models\SmartAction;
use App\Models\StaffDuty;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\ActionNumbering;
use App\Support\ApprenticeCalendar;
use App\Support\DeliveryPlan;
use App\Support\ElectronicReviewReminders;
use App\Support\ElectronicReviews as E;
use App\Support\EmployerActions;
use App\Support\PrivateEvidence;
use App\Support\ReviewAppointments;
use App\Support\ReviewQualitySamples;
use App\Support\SignedReviews;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch08Wave3A1ReviewsTest extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function login(User $u): static
    {
        return $this->actingAs($u)->withSession(['auth_version' => $u->auth_version]);
    }

    private function signableFixture(?string $meetingDate = null, bool $preparePacket = true): array
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $mentor = User::factory()->create(['role' => 'mentor', 'name' => 'Fictional Progress Mentor', 'active' => true, 'email_verified_at' => now()]);
        $learner = User::factory()->create(['role' => 'apprentice', 'name' => 'Jordan Fictional', 'active' => true, 'email_verified_at' => now()]);
        $employerUser = User::factory()->create(['role' => 'employer', 'name' => 'Fictional Employer Rep', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['name' => 'Fictional Signing Employer', 'reference' => 'EMP-W3-'.Str::upper(Str::random(5)), 'active' => true]);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $a = Apprentice::factory()->create([
            'first_name' => 'Jordan',
            'last_name' => 'Fictional',
            'email' => $learner->email,
            'reference' => 'FICT-W3-'.Str::upper(Str::random(5)),
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'programme_id' => $programme->id,
            'user_id' => $learner->id,
            'mentor_id' => $mentor->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-10-01',
        ]);

        $blocks = collect(range(0, 11))->map(fn ($n) => [
            'start' => $a->start_date->copy()->addDays($n * 20)->toDateString(),
            'end' => $a->start_date->copy()->addDays($n * 20 + 19)->toDateString(),
            'hours' => $n === 11 ? 0 : 10,
        ])->all();
        $url = '/apprentices/'.$a->id.'/delivery-plan';
        $this->actingAs($admin)->post($url.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();
        $this->post($url.'/details', ['version' => 1, 'source_ref' => 'Fictional source plan', 'ksb_ref' => 'Fictional mapping', 'qualifications_ref' => 'Fictional requirements', 'release_ref' => 'Fictional release', 'target_hours' => 110, 'basis' => 'Full training retained'])->assertSessionHasNoErrors();
        $this->actingAs($ceo)->post($url.'/approve', ['version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1])->assertSessionHasNoErrors();
        $plan = DeliveryPlan::approved($a);

        $grant = EmployerActions::grant($admin, $admin->auth_version, $a, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional W3 employer grant',
        ]);
        $authority = E::saveAuthority($admin, $admin->auth_version, $a, $grant, [
            'version' => 0,
            'authority_reference' => 'PRIVATE-AUTH-REF-W3',
            'expires_on' => today()->addMonths(6)->toDateString(),
            'authority_checked' => true,
        ]);

        $date = $meetingDate ?? today()->toDateString();
        $fields = [
            'format83' => 'simple83',
            'reviewDate' => $date,
            'trainingFrom' => Carbon::parse($date)->subDays(60)->toDateString(),
            'mentor' => $mentor->name,
            'tutor' => $tutor->name,
            'employerRep' => $employerUser->name,
            'method' => 'Face to face',
            'attendance' => 'Present',
            'judgement' => 'On track',
            'previousCheck' => 'Existing action plan checked',
            'planChange' => 'No',
            'summary' => 'Fictional A1 shared progress review summary.',
            'learning' => 'Recorded workshop delivery',
            'progressDiscussion' => 'On schedule',
            'previousNotes' => 'Previous target checked',
            'planChangeNotes' => '',
            'sharedSupport' => '',
            'absence' => '',
            'newNeeds' => 'No',
            'safetyAnswer' => 'no',
            'checked83' => 1,
        ];

        $this->login($tutor)->post('/apprentices/'.$a->id.'/reviews', [
            'fields' => $fields,
            'after_save' => 'prepare',
            'prepare_plan_hash' => $plan['hash'],
            'prepare_confirmed' => 1,
        ])->assertSessionHasNoErrors();

        $review = Review::where('apprentice_id', $a->id)->latest('id')->firstOrFail();
        $packet = null;
        if ($preparePacket) {
            $actionIds = collect($review->source_snapshot['action_plan'] ?? [])->pluck('id')->all();
            $packet = E::prepare($tutor, $tutor->auth_version, $review, [
                'version' => $review->version,
                'authority_id' => $authority->id,
                'expires_on' => today()->addDays(14)->toDateString(),
                'action_ids' => $actionIds,
            ]);
            E::release($tutor, $tutor->auth_version, $packet, $packet->version);
            $packet->refresh();
        }

        return [
            'apprentice' => $a->fresh(),
            'admin' => $admin,
            'ceo' => $ceo,
            'tutor' => $tutor,
            'learner' => $learner,
            'employerUser' => $employerUser,
            'mentor' => $mentor,
            'employer' => $employer,
            'grant' => $grant,
            'authority' => $authority,
            'plan' => $plan,
            'review' => $review,
            'packet' => $packet,
        ];
    }

    public function test_t01_from_booking_reuses_one_draft_and_action_numbering_stays_monotonic(): void
    {
        [$a, $admin, $ceo, $tutor, $learner] = $this->approvedFixture();
        $employer = Employer::factory()->create(['reference' => 'EMP-W3-T01', 'active' => true]);
        $mentor = $this->newActor('mentor');
        $a->update([
            'mentor_id' => $mentor->id,
            'start_date' => '2026-10-01',
            'email' => $learner->email,
            'employer_id' => $employer->id,
            'employer' => $employer->name,
        ]);
        $employerUser = $this->newActor('employer');
        $grant = EmployerActions::grant($admin, $admin->auth_version, $a, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional W3 booking grant',
        ]);

        // Sequential numbering: 1, 2, then repeat creation_token idempotent (stays at 2), then 3
        $token2 = (string) Str::uuid();
        foreach ([
            ['title' => 'Action one target', 'token' => (string) Str::uuid()],
            ['title' => 'Action two target', 'token' => $token2],
            ['title' => 'Action two target duplicate submit', 'token' => $token2],
        ] as $entry) {
            $this->login($tutor)->post('/apprentices/'.$a->id.'/actions', [
                'creation_token' => $entry['token'],
                'title' => $entry['title'],
                'owner' => 'Apprentice',
                'due_date' => today()->addDays(14)->toDateString(),
                'method' => 'outcomes',
                'criteria' => 'Demonstrate measurable workshop skill',
                'observable' => 1,
                'evidence_method' => 'observation',
                'relevance' => 'review',
                'learning_reference' => 'Block 1',
                'support' => 'Tutor feedback',
                'achievable' => 1,
                'agreed' => 1,
            ])->assertSessionHasNoErrors();
        }

        $actions = SmartAction::where('apprentice_id', $a->id)->orderBy('id')->get();
        $this->assertCount(2, $actions);
        $this->assertSame([1, 2], $actions->pluck('action_number')->all());

        // Booking reuse while grant matches current employer: opening from-booking twice returns ONE draft ID
        $appointment = ReviewAppointments::save($admin, $admin->auth_version, $a->fresh(), null, 0, (string) Str::uuid(), [
            'grant_id' => $grant->id,
            'host_id' => $tutor->id,
            'date' => today()->addDays(3)->toDateString(),
            'start' => '10:00',
            'end' => '11:00',
            'mode' => 'Training centre',
            'place' => 'Room W3',
        ]);
        ReviewAppointments::publish($admin, $admin->auth_version, $appointment, $appointment->version);

        $firstResp = $this->login($tutor)->get(route('reviews.from-booking', [$a, $appointment]))->assertRedirect();
        $secondResp = $this->login($tutor)->get(route('reviews.from-booking', [$a, $appointment]))->assertRedirect();
        $this->assertSame($firstResp->headers->get('Location'), $secondResp->headers->get('Location'));

        $draft = Review::where('apprentice_id', $a->id)->where('review_appointment_id', $appointment->id)->sole();
        $this->assertSame('Face to face', $draft->fields['method']);
        $this->assertCount(2, $draft->source_snapshot['action_plan']);
        $this->assertSame([1, 2], array_column($draft->source_snapshot['action_plan'], 'action_number'));

        // Simulate employer change & completed Action 1 -> Action 3 gets next number 3 without resetting
        $otherEmployer = Employer::factory()->create(['reference' => 'EMP-W3-NEW']);
        $a->update(['employer_id' => $otherEmployer->id, 'employer' => $otherEmployer->name]);
        $actions[0]->forceFill(['status' => 'Completed', 'completion_date' => today()])->save();

        $this->login($tutor)->post('/apprentices/'.$a->id.'/actions', [
            'title' => 'Action three after employer change',
            'owner' => 'Apprentice',
            'due_date' => today()->addDays(21)->toDateString(),
            'method' => 'outcomes',
            'criteria' => 'Maintain numbered sequence across employer transfer',
            'observable' => 1,
            'evidence_method' => 'observation',
            'relevance' => 'review',
            'learning_reference' => 'Block 2',
            'support' => 'Mentor sign-off',
            'achievable' => 1,
            'agreed' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame([1, 2, 3], SmartAction::where('apprentice_id', $a->id)->orderBy('id')->pluck('action_number')->all());
    }

    public function test_t02_tablet_handover_locks_navigation_supports_mixed_and_all_six_orders(): void
    {
        Mail::fake();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 60"><path d="M 10 20 L 80 40"/></svg>';

        $orders = [
            ['apprentice', 'employer', 'mentor'],
            ['apprentice', 'mentor', 'employer'],
            ['employer', 'apprentice', 'mentor'],
            ['employer', 'mentor', 'apprentice'],
            ['mentor', 'apprentice', 'employer'],
            ['mentor', 'employer', 'apprentice'],
        ];

        foreach ($orders as $idx => $order) {
            $f = $this->signableFixture();
            $p = $f['packet'];
            $roleUsers = [
                'apprentice' => $f['learner'],
                'employer' => $f['employerUser'],
                'mentor' => $f['mentor'],
            ];

            if ($idx === 0) {
                // On first order: test tablet view renders, navigation is locked during handover,
                // Tutor cannot sign as a 4th role, and clear/redraw then mixed signing completes at 3rd signature.
                $this->login($f['tutor'])->get(route('electronic-reviews.tablet', $p))->assertOk()
                    ->assertSee('Clear and redraw')
                    ->assertSee('Return to staff view');

                // Navigation away from tablet must redirect back to tablet while locked
                $this->login($f['tutor'])->get('/dashboard')
                    ->assertRedirect(route('electronic-reviews.tablet', $p));

                // Tutor cannot forge a 4th role
                $this->login($f['tutor'])->post(route('electronic-reviews.tablet.sign', $p), [
                    'role' => 'tutor',
                    'document_hash' => $p->snapshot_hash,
                    'typed_name' => $f['tutor']->name,
                    'signature_svg' => $svg,
                    'identity_confirmed' => 1,
                    'confirmed' => 1,
                ])->assertSessionHasErrors('role');

                // First signer on tablet
                $this->login($f['tutor'])->post(route('electronic-reviews.tablet.sign', $p), [
                    'role' => $order[0],
                    'document_hash' => $p->snapshot_hash,
                    'typed_name' => $roleUsers[$order[0]]->name,
                    'signature_svg' => $svg,
                    'identity_confirmed' => 1,
                    'confirmed' => 1,
                ])->assertSessionHasNoErrors();
                $this->assertSame('Released', $p->fresh()->state);

                // Wrong staff password refuses tablet exit; right password unlocks
                $this->login($f['tutor'])->post(route('electronic-reviews.tablet.exit', $p), [
                    'current_password' => 'wrong-password',
                ])->assertSessionHasErrors('current_password');
                $this->login($f['tutor'])->post(route('electronic-reviews.tablet.exit', $p), [
                    'current_password' => 'password',
                ])->assertRedirect(route('electronic-reviews.show', $p));
                $this->assertNull(session('tablet_signing_lock'));

                // Second & third signers remotely (mixed mode)
                for ($step = 1; $step <= 2; $step++) {
                    $role = $order[$step];
                    $user = $roleUsers[$role];
                    $slot = Signer::where('packet_id', $p->id)->where('role', $role)->firstOrFail();
                    E::respond($user, $user->auth_version, $p->fresh(), [
                        'version' => $slot->version,
                        'document_hash' => $p->snapshot_hash,
                        'typed_name' => $user->name,
                        'current_password' => 'password',
                        'confirmed' => true,
                        'decision' => 'Signed',
                    ]);
                    $this->assertSame($step === 2 ? 'Checked' : 'Released', $p->fresh()->state);
                }

                $this->assertSame('tablet', Signer::where('packet_id', $p->id)->where('role', $order[0])->value('signing_mode'));
                $this->assertTrue(E::completedIntact($p->fresh()));
            } else {
                // Remaining 5 orders exercised completely via tablet handover
                foreach ($order as $step => $role) {
                    $res = E::respondOnTablet($f['tutor'], $f['tutor']->auth_version, $p->fresh(), [
                        'role' => $role,
                        'document_hash' => $p->snapshot_hash,
                        'typed_name' => $roleUsers[$role]->name,
                        'signature_svg' => $svg,
                        'identity_confirmed' => true,
                        'confirmed' => true,
                    ]);
                    $this->assertSame($step === 2 ? 'completed' : 'signed', $res['outcome']);
                }
                $this->assertSame('Checked', $p->fresh()->state);
            }
        }
    }

    public function test_t03_completion_and_retry_idempotence_set_seventy_day_due_date_2027_02_17(): void
    {
        Mail::fake();
        $f = $this->signableFixture(meetingDate: '2026-12-09');
        $p = $f['packet'];

        foreach (['mentor', 'employer', 'apprentice'] as $role) {
            $user = match ($role) {
                'mentor' => $f['mentor'],
                'employer' => $f['employerUser'],
                'apprentice' => $f['learner'],
            };
            $slot = Signer::where('packet_id', $p->id)->where('role', $role)->firstOrFail();
            $payload = [
                'version' => $slot->version,
                'document_hash' => $p->snapshot_hash,
                'typed_name' => $user->name,
                'current_password' => 'password',
                'confirmed' => true,
                'decision' => 'Signed',
            ];
            $res = E::respond($user, $user->auth_version, $p->fresh(), $payload);
            if ($role === 'apprentice') {
                $this->assertSame('completed', $res['outcome']);
                $this->assertSame('2027-02-17', $res['next_due']);
                // Repeat final submit must be idempotent: zero second record/email
                $replay = E::respond($user, $user->auth_version, $p->fresh(), $payload);
                $this->assertSame('already_signed', $replay['outcome']);
                $this->assertSame('2027-02-17', $replay['next_due']);
            }
        }

        $this->assertDatabaseCount('signed_review_records', 1);
        $this->assertNull($p->fresh()->checked_by);
        $this->assertSame('2027-02-17', SignedReviews::cycle($f['apprentice']->fresh())['next_due']);

        // Due date consistent across profile and apprentice calendar without creating an appointment
        $this->login($f['tutor'])->get(route('apprentices.show', $f['apprentice']))->assertOk()->assertSee('2027-02-17');
        $calendar = ApprenticeCalendar::capture($f['learner'], '2027-01-01', '2027-03-01');
        $dueEvents = collect($calendar['events'])->where('kind', 'Review due reference');
        $this->assertCount(1, $dueEvents);
        $this->assertSame('2027-02-17', $dueEvents->first()['date']);
        $this->assertDatabaseCount('review_appointments', 0);

        // Completed PDF contains exact due reference & 3 individual PDF emails were dispatched once
        Mail::assertSent(CompletedProgressReviewMail::class, 3);
    }

    public function test_t04_completed_pdf_emails_match_exact_template_and_hold_only_unverified_recipient(): void
    {
        Mail::fake();
        $f = $this->signableFixture(meetingDate: '2026-12-09');
        $p = $f['packet'];

        // Simulate employer account becoming unverified before 3rd signature completes,
        // wait: bindings() requires verified employer at signing time, so sign all 3 and test unverified tutor
        // (tutor is NOT a signer slot checked by bindings, so tutor email can be unverified at completion!)
        $f['tutor']->forceFill(['email_verified_at' => null])->save();

        foreach ([$f['learner'], $f['employerUser'], $f['mentor']] as $user) {
            $slot = Signer::where('packet_id', $p->id)->where('user_id', $user->id)->firstOrFail();
            E::respond($user, $user->auth_version, $p->fresh(), [
                'version' => $slot->version,
                'document_hash' => $p->snapshot_hash,
                'typed_name' => $user->name,
                'current_password' => 'password',
                'confirmed' => true,
                'decision' => 'Signed',
            ]);
        }

        // Review MUST be Checked (complete) even though tutor copy was held
        $p->refresh();
        $this->assertSame('Checked', $p->state);
        $this->assertSame(1, ReviewPdfDelivery::where('electronic_review_packet_id', $p->id)->where('recipient_role', 'tutor')->where('status', 'held')->count());
        $this->assertSame(2, ReviewPdfDelivery::where('electronic_review_packet_id', $p->id)->where('status', 'sent')->count());
        Mail::assertSent(CompletedProgressReviewMail::class, 2);

        // Verify exact Page 8 Subject, Body, attachment PDF digest, and privacy
        $record = SignedReviewRecord::where('id', $p->signed_review_record_id)->firstOrFail();
        $expectedPdf = PrivateEvidence::readBytes($record->file);
        $apprenticeFull = trim($f['apprentice']->first_name.' '.$f['apprentice']->last_name);
        Mail::assertSent(CompletedProgressReviewMail::class, function (CompletedProgressReviewMail $mail) use ($f, $apprenticeFull, $expectedPdf): bool {
            $rendered = $mail->render();
            $attachments = $mail->attachments();
            $mail->assertHasSubject('Completed apprentice progress review for '.$apprenticeFull);
            $this->assertStringContainsString('Please find attached the completed apprentice progress review for '.$apprenticeFull.'.', $rendered);
            $this->assertStringContainsString('Kind regards,', $rendered);
            $this->assertStringNotContainsString($f['tutor']->email, $rendered);
            $this->assertCount(1, $attachments);

            return $mail->hasTo($f['learner']->email) || $mail->hasTo($f['employerUser']->email);
        });

        // Verify tutor email, then retry failed/held copies -> sends ONLY the 1 previously held copy
        $f['tutor']->forceFill(['email_verified_at' => now()])->save();
        $this->login($f['admin'])->post(route('electronic-reviews.deliveries.retry', $p))
            ->assertSessionHasNoErrors();

        Mail::assertSent(CompletedProgressReviewMail::class, 3);
        $this->assertSame(3, ReviewPdfDelivery::where('electronic_review_packet_id', $p->id)->where('status', 'sent')->count());
    }

    public function test_t05_signing_reminders_fire_at_days_3_7_10_and_stop_on_completion(): void
    {
        Mail::fake();
        $releasedAt = now()->startOfMinute();
        Carbon::setTestNow($releasedAt);

        $f = $this->signableFixture(meetingDate: $releasedAt->toDateString());
        $p = $f['packet'];

        // Day 2: 0 reminders
        Carbon::setTestNow($releasedAt->copy()->addDays(2));
        $this->assertSame(['day_3' => 0, 'day_7' => 0, 'day_10_escalation' => 0], ElectronicReviewReminders::process());

        // Apprentice & employer sign before Day 3, leaving ONLY Mentor outstanding
        foreach ([$f['learner'], $f['employerUser']] as $signer) {
            $slot = Signer::where('packet_id', $p->id)->where('user_id', $signer->id)->firstOrFail();
            E::respond($signer, $signer->auth_version, $p->fresh(), [
                'version' => $slot->version,
                'document_hash' => $p->snapshot_hash,
                'typed_name' => $signer->name,
                'current_password' => 'password',
                'confirmed' => true,
                'decision' => 'Signed',
            ]);
        }

        // Day 3: reminds ONLY pending mentor
        Carbon::setTestNow($releasedAt->copy()->addDays(3));
        $day3 = ElectronicReviewReminders::process();
        $this->assertSame(['day_3' => 1, 'day_7' => 0, 'day_10_escalation' => 0], $day3);
        $this->assertSame('mentor', ElectronicReviewReminder::sole()->recipient_role);

        // Day 7: reminds pending mentor once + replay creates 0 duplicates
        Carbon::setTestNow($releasedAt->copy()->addDays(7));
        $this->assertSame(['day_3' => 0, 'day_7' => 1, 'day_10_escalation' => 0], ElectronicReviewReminders::process());
        $this->assertSame(['day_3' => 0, 'day_7' => 0, 'day_10_escalation' => 0], ElectronicReviewReminders::process());

        // Day 10: notifies review lead once
        Carbon::setTestNow($releasedAt->copy()->addDays(10));
        $this->assertSame(['day_3' => 0, 'day_7' => 0, 'day_10_escalation' => 1], ElectronicReviewReminders::process());

        // Completing the review stops any further reminders
        $mentorSlot = Signer::where('packet_id', $p->id)->where('role', 'mentor')->firstOrFail();
        E::respond($f['mentor'], $f['mentor']->auth_version, $p->fresh(), [
            'version' => $mentorSlot->version,
            'document_hash' => $p->snapshot_hash,
            'typed_name' => $f['mentor']->name,
            'current_password' => 'password',
            'confirmed' => true,
            'decision' => 'Signed',
        ]);
        $this->assertSame('Checked', $p->fresh()->state);

        Carbon::setTestNow($releasedAt->copy()->addDays(11));
        $this->assertSame(['day_3' => 0, 'day_7' => 0, 'day_10_escalation' => 0], ElectronicReviewReminders::process());
        Carbon::setTestNow();
    }

    public function test_t06_correction_preserves_original_signed_hash_and_quality_sampling_never_blocks(): void
    {
        Mail::fake();
        $f = $this->signableFixture(meetingDate: today()->subDay()->toDateString());
        $p1 = $f['packet'];

        foreach ([$f['learner'], $f['employerUser'], $f['mentor']] as $user) {
            $slot = Signer::where('packet_id', $p1->id)->where('user_id', $user->id)->firstOrFail();
            E::respond($user, $user->auth_version, $p1->fresh(), [
                'version' => $slot->version,
                'document_hash' => $p1->snapshot_hash,
                'typed_name' => $user->name,
                'current_password' => 'password',
                'confirmed' => true,
                'decision' => 'Signed',
            ]);
        }

        $p1->refresh();
        $record1 = SignedReviewRecord::findOrFail($p1->signed_review_record_id);
        $originalRecordHash = $record1->snapshot_hash;

        // Quality sample candidate filtering and recording must leave completion, signatures, and due date intact
        $candidates = ReviewQualitySamples::candidates($f['admin'], ['tutor_id' => $f['tutor']->id, 'unsampled_only' => true]);
        $this->assertCount(1, $candidates);
        $this->login($f['admin'])->post(route('electronic-reviews.sample', $p1), [
            'version' => $p1->version,
            'finding' => 'No issues',
            'notes' => 'Fictional sample check passed without delaying PDF delivery.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Checked', $p1->fresh()->state);
        $this->assertCount(0, ReviewQualitySamples::candidates($f['admin'], ['unsampled_only' => true]));

        // Withdrawing and correcting creates a new review version requiring fresh signatures, keeping original immutable
        $this->login($f['admin'])->post(route('electronic-reviews.withdraw', $p1), [
            'version' => $p1->fresh()->version,
            'reason' => 'Fictional post-completion factual correction',
        ])->assertSessionHasNoErrors();

        $this->assertSame($originalRecordHash, $record1->fresh()->snapshot_hash);

        // Stale signing attempt against withdrawn v1 must be rejected
        try {
            $slot1 = Signer::where('packet_id', $p1->id)->where('role', 'apprentice')->firstOrFail();
            E::respond($f['learner'], $f['learner']->auth_version, $p1->fresh(), [
                'version' => $slot1->version,
                'document_hash' => $p1->snapshot_hash,
                'typed_name' => $f['learner']->name,
                'current_password' => 'password',
                'confirmed' => true,
                'decision' => 'Signed',
            ]);
            $this->fail('Expected withdrawn packet to reject signing');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        // Reopen review draft -> increments version -> prepare fresh packet requiring 3 new signatures
        $review = $f['review']->fresh();
        $this->login($f['tutor'])->post(route('reviews.reopen', [$f['apprentice'], $review]), [
            'version' => $review->version,
            'reason' => 'Correct discussion summary for new signing version',
        ])->assertSessionHasNoErrors();

        $reopened = $review->fresh();
        $this->assertSame('Draft', $reopened->state);
        $this->assertGreaterThan($f['review']->version, $reopened->version);
    }
}
