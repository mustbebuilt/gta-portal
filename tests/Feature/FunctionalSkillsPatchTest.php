<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\TrainingTopic;
use App\Models\User;
use App\Support\FunctionalSkillsSetup82;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FunctionalSkillsPatchTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)->withSession(['auth_version' => $user->auth_version]);
    }

    public function test_check1_and_check2_maths_required_and_english_exempt_both_assign_topics_and_retain_on_training_plan(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $apprentice = Apprentice::factory()->create();

        $catalogue = collect(FunctionalSkillsSetup82::catalogue());
        $mathsTopicId = $catalogue->search(fn ($entry) => $entry['subject'] === 'Maths: Level 2');
        $englishTopicId = $catalogue->search(fn ($entry) => $entry['subject'] === 'English: Level 2');
        $this->assertNotFalse($mathsTopicId);
        $this->assertNotFalse($englishTopicId);

        FunctionalSkillsSetup82::persist($apprentice, $admin, [
            'maths' => [
                'state' => 'recorded',
                'qualification_status' => 'required',
                'target_level' => 'Level 2',
                'exemption_reason' => null,
                'initial_assessment' => 'Interview IA Level 1 (Ref IA-M-01)',
                'diagnostic' => 'Interview Diag 68% (Ref DG-M-01)',
                'owner_id' => $admin->id,
                'next_action' => 'Arrange initial assessment and diagnostic with the subject tutor.',
                'topics' => [$mathsTopicId => 6],
            ],
            'english' => [
                'state' => 'recorded',
                'qualification_status' => 'exempt',
                'target_level' => 'Level 2', // should be cleared because exempt
                'exemption_reason' => 'GCSE English Grade 5 (verified at interview)',
                'initial_assessment' => 'Interview IA Level 2 (Ref IA-E-01)',
                'diagnostic' => 'Interview Diag 84% (Ref DG-E-01)',
                'owner_id' => $admin->id,
                'next_action' => 'Arrange initial assessment and diagnostic with the subject tutor.',
                'topics' => [$englishTopicId => 4],
            ],
        ], 0);

        $saved = FunctionalSkillsSetup82::current($apprentice->id);
        $this->assertSame('Assign topics and planned hours', $saved['maths']['next_action']);
        $this->assertSame('Assign topics and planned hours', $saved['english']['next_action']);
        $this->assertSame('required', $saved['maths']['qualification_status']);
        $this->assertSame('Level 2', $saved['maths']['target_level']);
        $this->assertSame('exempt', $saved['english']['qualification_status']);
        $this->assertNull($saved['english']['target_level']);

        // Both sets of topics and planned hours saved
        $this->assertSame(1, TrainingTopic::where('apprentice_id', $apprentice->id)->where('subject', 'maths')->where('planned_hours', 6)->count());
        $this->assertSame(1, TrainingTopic::where('apprentice_id', $apprentice->id)->where('subject', 'english')->where('planned_hours', 4)->count());

        // Reopen Training Plan: both topics appear; Maths shows qualification target only; English shows Exempt – maintaining skills
        $plan = $this->signIn($admin)->get('/apprentices/'.$apprentice->id.'/training-plan')->assertOk();
        $plan->assertSee('Functional Skills required')
            ->assertSee('Functional Skills qualification target: Level 2')
            ->assertSee('Exempt – maintaining skills')
            ->assertSee('GCSE English Grade 5 (verified at interview)')
            ->assertSee($catalogue[$mathsTopicId]['topic'])
            ->assertSee($catalogue[$englishTopicId]['topic']);

        // Also verify Guided Setup approved training-plan view (setup68.training-plan) shows the same Functional Skills section
        \App\Models\TrainingPlanWorkspace::create([
            'apprentice_id' => $apprentice->id,
            'source_hash' => \App\Support\TrainingPlanSource::hash(),
            'proposal' => [],
            'rpl' => [],
            'setup_rpl' => ['mode' => 'none', 'remaining_confirmed' => true],
        ]);
        $setupPlan = $this->signIn($admin)->get('/apprentices/'.$apprentice->id.'/training-plan')->assertOk();
        $setupPlan->assertSee('Functional Skills required')
            ->assertSee('Functional Skills qualification target: Level 2')
            ->assertSee('Exempt – maintaining skills')
            ->assertSee('GCSE English Grade 5 (verified at interview)')
            ->assertSee($catalogue[$mathsTopicId]['topic'])
            ->assertSee($catalogue[$englishTopicId]['topic']);
    }

    public function test_check3_missing_english_diagnostic_asks_for_missing_result_while_maths_proceeds_to_topic_planning(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $apprentice = Apprentice::factory()->create();

        $catalogue = collect(FunctionalSkillsSetup82::catalogue());
        $mathsTopicId = $catalogue->search(fn ($entry) => $entry['subject'] === 'Maths: Level 1');

        FunctionalSkillsSetup82::persist($apprentice, $admin, [
            'maths' => [
                'state' => 'recorded',
                'qualification_status' => 'required',
                'target_level' => 'Level 1',
                'exemption_reason' => null,
                'initial_assessment' => 'Interview IA Level 1',
                'diagnostic' => 'Interview Diag Level 1',
                'owner_id' => $admin->id,
                'next_action' => 'Enter the missing interview initial assessment and diagnostic results or references.',
                'topics' => [$mathsTopicId => 5],
            ],
            'english' => [
                'state' => 'pending',
                'qualification_status' => 'required',
                'target_level' => 'Level 2',
                'exemption_reason' => null,
                'initial_assessment' => 'Interview IA Level 2',
                'diagnostic' => null, // missing diagnostic
                'owner_id' => $admin->id,
                'next_action' => 'Enter the missing interview initial assessment and diagnostic results or references.',
                'topics' => [],
            ],
        ], 0);

        $saved = FunctionalSkillsSetup82::current($apprentice->id);
        $this->assertSame('Assign topics and planned hours', $saved['maths']['next_action']);
        $this->assertSame('Enter the missing interview diagnostic result or reference.', $saved['english']['next_action']);
        $this->assertSame(1, TrainingTopic::where('apprentice_id', $apprentice->id)->where('subject', 'maths')->where('planned_hours', 5)->count());
    }
}
