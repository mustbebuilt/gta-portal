<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ProgressReviewDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Patch 08 Wave 1: reproduce and verify F13 (stale draft overwrite) and F14 (review history and duplicates). */
class Patch08Wave1ReviewIntegrityTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function tutorFixture(): array
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutor->id]);

        return [$tutor, $apprentice];
    }

    public function test_f13_repeated_stale_draft_saves_never_overwrite_newer_version_and_offer_compare_and_reopen(): void
    {
        [$tutor, $apprentice] = $this->tutorFixture();
        $draft = ProgressReviewDraft::factory()->create([
            'apprentice_id' => $apprentice->id,
            'author_id' => $tutor->id,
            'fields' => [
                'format83' => 'simple83',
                'reviewDate' => '2026-12-01',
                'summary' => 'Initial saved text',
            ],
            'version' => 1,
        ]);
        $editUrl = route('reviews.edit', [$apprentice, $draft]);
        $updateUrl = route('reviews.update', [$apprentice, $draft]);

        // Tab B saves a newer edit, advancing the draft from version 1 to version 2.
        $this->actingAs($tutor)
            ->from($editUrl)
            ->post($updateUrl, [
                'version' => 1,
                'fields' => [
                    'format83' => 'simple83',
                    'reviewDate' => '2026-12-01',
                    'summary' => 'Newer verified edit',
                ],
            ])
            ->assertRedirect($editUrl)
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $draft->fresh()->version);

        // Tab A submits stale version 1: blocked, returns comparison, and keeps hidden version at 1.
        $firstConflict = $this->actingAs($tutor)
            ->from($editUrl)
            ->post($updateUrl, [
                'version' => 1,
                'fields' => [
                    'format83' => 'simple83',
                    'reviewDate' => '2026-12-01',
                    'summary' => 'Stale older edit',
                ],
            ]);
        $firstConflict->assertRedirect($editUrl)->assertSessionHasErrors('version');

        $page = $this->actingAs($tutor)->get($editUrl)->assertOk();
        $page->assertSee('Compare edits')
            ->assertSee('Reopen latest draft')
            ->assertSee('Newer verified edit')
            ->assertSee('Stale older edit');

        $html = $page->getContent();
        $this->assertMatchesRegularExpression('/<input[^>]+name="version"[^>]+value="1"/', $html);
        preg_match_all('/<form[^>]+action="'.preg_quote($updateUrl, '/').'"[^>]*>(?:(?!<\/form>).)*?<\/form>/s', $html, $forms);
        $mainForm = collect($forms[0] ?? [])->first(fn (string $form) => ! str_contains($form, 'reconcile_conflict'));
        $this->assertNotNull($mainForm);
        preg_match('/<input[^>]+name="version"[^>]+value="(\d+)"/', $mainForm, $matches);
        $this->assertSame('1', $matches[1] ?? null);

        // Tab A clicks Save a second time using the hidden version rendered in the main form: still blocked!
        $this->actingAs($tutor)
            ->from($editUrl)
            ->post($updateUrl, [
                'version' => (int) ($matches[1] ?? 0),
                'fields' => [
                    'format83' => 'simple83',
                    'reviewDate' => '2026-12-01',
                    'summary' => 'Stale older edit',
                ],
            ])
            ->assertRedirect($editUrl)
            ->assertSessionHasErrors('version');

        $fresh = $draft->fresh();
        $this->assertSame(2, $fresh->version);
        $this->assertSame('Newer verified edit', $fresh->fields['summary']);

        // JSON/autosave conflict returns 409 with structured diff without overwriting DB.
        $jsonConflict = $this->actingAs($tutor)->postJson($updateUrl, [
            'version' => 1,
            'fields' => [
                'format83' => 'simple83',
                'reviewDate' => '2026-12-01',
                'summary' => 'Stale autosave edit',
            ],
        ]);
        $jsonConflict->assertStatus(409)
            ->assertJsonPath('conflict.latest_version', 2)
            ->assertJsonPath('conflict.submitted_version', 1);
        $this->assertNotEmpty($jsonConflict->json('conflict.diffs'));
        $this->assertSame('Newer verified edit', $draft->fresh()->fields['summary']);

        // Explicit reconciliation against version 2 requires confirmation, advances to v3, and keeps v2 in history.
        $this->actingAs($tutor)
            ->from($editUrl)
            ->post($updateUrl, [
                'version' => 2,
                'reconcile_conflict' => 1,
                'confirm_overwrite_conflict' => 1,
                'fields' => [
                    'format83' => 'simple83',
                    'reviewDate' => '2026-12-01',
                    'summary' => 'Reconciled combined edit',
                ],
            ])
            ->assertRedirect($editUrl)
            ->assertSessionHasNoErrors();

        $reconciled = $draft->fresh();
        $this->assertSame(3, $reconciled->version);
        $this->assertSame('Reconciled combined edit', $reconciled->fields['summary']);
        $this->assertSame('Newer verified edit', collect($reconciled->history)->last()['fields']['summary'] ?? null);

        // Reopen latest draft shows current saved text and version 3.
        $reopened = $this->actingAs($tutor)->get($editUrl)->assertOk();
        $reopened->assertSee('Reconciled combined edit')
            ->assertDontSee('Compare edits')
            ->assertSee('<input type="hidden" name="version" value="3">', false);
    }

    public function test_f14_review_history_shows_dated_list_continue_before_new_and_prevents_duplicate_meeting_or_double_submit(): void
    {
        [$tutor, $apprentice] = $this->tutorFixture();
        $existing = ProgressReviewDraft::factory()->create([
            'apprentice_id' => $apprentice->id,
            'author_id' => $tutor->id,
            'fields' => [
                'format83' => 'simple83',
                'reviewDate' => '2026-11-15',
                'summary' => 'November review',
            ],
            'version' => 1,
        ]);

        // Reviews index "Review history" link must point to dated history, not directly to create a blank draft.
        $historyUrl = route('reviews.history', $apprentice);
        $index = $this->actingAs($tutor)->get(route('reviews.index'))->assertOk();
        $index->assertSee('Review history')
            ->assertSee('href="'.$historyUrl.'"', false);

        // History page shows Continue draft BEFORE Start a new review.
        $history = $this->actingAs($tutor)->get($historyUrl)->assertOk();
        $history->assertSee('Continue draft')
            ->assertSee('Start a new review')
            ->assertSee('2026-11-15')
            ->assertSeeInOrder(['Continue draft', 'Start a new review']);

        // Unauthorised roles cannot open review history.
        foreach (['apprentice', 'employer', 'mentor'] as $role) {
            $other = User::factory()->create(['role' => $role]);
            if ($role === 'apprentice') {
                $apprentice->user_id = $other->id;
                $apprentice->save();
            }
            $this->actingAs($other)->get($historyUrl)->assertForbidden();
        }

        // Double-submit of a new review with the same draft_token creates only 1 draft row.
        $token = 'fictional-draft-token-123';
        $payload = [
            'draft_token' => $token,
            'fields' => [
                'format83' => 'simple83',
                'reviewDate' => '2026-12-09',
                'summary' => 'December meeting notes',
            ],
        ];
        $firstCreate = $this->actingAs($tutor)->post(route('reviews.store', $apprentice), $payload)
            ->assertSessionHasNoErrors();
        $secondReview = ProgressReviewDraft::where('apprentice_id', $apprentice->id)->where('id', '!=', $existing->id)->sole();
        $firstCreate->assertRedirect(route('reviews.edit', [$apprentice, $secondReview]));

        $repeatCreate = $this->actingAs($tutor)->post(route('reviews.store', $apprentice), $payload)
            ->assertSessionHasNoErrors();
        $repeatCreate->assertRedirect(route('reviews.edit', [$apprentice, $secondReview]));
        $this->assertDatabaseCount('progress_review_drafts', 2);

        // Creating a second review for the same meeting date with a new draft_token is blocked and names the existing ID.
        $duplicateDate = $this->actingAs($tutor)->post(route('reviews.store', $apprentice), [
            'draft_token' => 'different-draft-token-456',
            'fields' => [
                'format83' => 'simple83',
                'reviewDate' => '2026-12-09',
                'summary' => 'Duplicate meeting date',
            ],
        ]);
        $duplicateDate->assertSessionHasErrors('fields.reviewDate');
        $this->assertStringContainsString((string) $secondReview->id, session('errors')->first('fields.reviewDate'));
        $this->assertDatabaseCount('progress_review_drafts', 2);

        // Creating a review for a different date succeeds.
        $this->actingAs($tutor)->post(route('reviews.store', $apprentice), [
            'draft_token' => 'different-draft-token-789',
            'fields' => [
                'format83' => 'simple83',
                'reviewDate' => '2026-12-10',
                'summary' => 'Distinct meeting date',
            ],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('progress_review_drafts', 3);

        // Updating an existing draft's reviewDate to collide with another active review's date is also blocked.
        $thirdReview = ProgressReviewDraft::where('apprentice_id', $apprentice->id)->latest('id')->firstOrFail();
        $this->actingAs($tutor)->post(route('reviews.update', [$apprentice, $thirdReview]), [
            'version' => $thirdReview->version,
            'fields' => [
                'format83' => 'simple83',
                'reviewDate' => '2026-12-09',
                'summary' => 'Trying to collide date',
            ],
        ])->assertSessionHasErrors('fields.reviewDate');
        $this->assertSame('2026-12-10', $thirdReview->fresh()->fields['reviewDate']);
    }
}
