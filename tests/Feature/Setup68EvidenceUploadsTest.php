<?php

namespace Tests\Feature;

use App\Models\ApprenticeSetupDraft68;
use App\Models\Employer;
use App\Models\User;
use App\Support\FunctionalSkillsSetup82;
use App\Support\GuidedSetup68;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class Setup68EvidenceUploadsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)->withSession(['auth_version' => $user->auth_version]);
    }

    public function test_section5_label_and_upload_reference_plus_two_documents_and_download(): void
    {
        Storage::fake(config('evidence.disk'));
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true]);
        $draft = GuidedSetup68::start($admin, $admin->auth_version);

        // Check 1: Section 5 shows Employer RPLE Assessment Reference and Upload documents
        $this->signIn($admin)->get(route('setup68.show', [$draft, 5]))
            ->assertOk()
            ->assertSee('Employer RPLE Assessment Reference')
            ->assertSee('Upload documents');

        // Check 2: Enter reference and attach two files; save, reopen and open both files
        $file1 = UploadedFile::fake()->create('rple-assessment-part1.pdf', 20, 'application/pdf');
        $file2 = UploadedFile::fake()->create('rple-signed-notes.txt', 5, 'text/plain');

        $this->signIn($admin)->post(route('setup68.save', [$draft, 5]), [
            'version' => $draft->version,
            'next' => 5,
            'data' => [
                'id' => $employer->id,
                'agreement_ref' => 'RPLE-EMP-2026-01',
                'agreement_verified' => 1,
            ],
            'evidence_files' => [
                'employer_rple' => [$file1, $file2],
            ],
        ])->assertRedirect();

        $draft->refresh();
        $files = $draft->payload['evidence_files']['employer_rple'] ?? [];
        $this->assertCount(2, $files);
        $this->assertSame('RPLE-EMP-2026-01', $draft->payload['employer']['agreement_ref']);

        $reopened = $this->signIn($admin)->get(route('setup68.show', [$draft, 5]))->assertOk();
        $reopened->assertSee('RPLE-EMP-2026-01')
            ->assertSee('rple-assessment-part1.pdf')
            ->assertSee('rple-signed-notes.txt');

        foreach ($files as $entry) {
            $this->signIn($admin)
                ->get(route('setup68.evidence.download', [$draft, 'employer_rple', $entry['id']]))
                ->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff');
        }

        // SensitiveAccess85 logged the evidence downloads
        $this->assertGreaterThanOrEqual(2, DB::table('portal_security_events')->where('event', 'sensitive_access')->count());
    }

    public function test_reference_only_documents_only_and_existing_reference_preserved(): void
    {
        Storage::fake(config('evidence.disk'));
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true]);

        // Reference only
        $draftRef = GuidedSetup68::start($admin, $admin->auth_version);
        $this->signIn($admin)->post(route('setup68.save', [$draftRef, 5]), [
            'version' => $draftRef->version,
            'next' => 5,
            'data' => [
                'id' => $employer->id,
                'agreement_ref' => 'EXISTING-REF-999',
            ],
        ])->assertRedirect();
        $this->signIn($admin)->get(route('setup68.show', [$draftRef, 5]))
            ->assertOk()
            ->assertSee('Employer RPLE Assessment Reference')
            ->assertSee('EXISTING-REF-999');

        // Documents only (no text reference)
        $draftDocs = GuidedSetup68::start($admin, $admin->auth_version);
        $doc = UploadedFile::fake()->create('employer-rple-only.pdf', 12, 'application/pdf');
        $this->signIn($admin)->post(route('setup68.save', [$draftDocs, 5]), [
            'version' => $draftDocs->version,
            'next' => 5,
            'data' => [
                'id' => $employer->id,
                'agreement_ref' => '',
            ],
            'evidence_files' => [
                'employer_rple' => [$doc],
            ],
        ])->assertRedirect();

        $draftDocs->refresh();
        $this->assertCount(1, $draftDocs->payload['evidence_files']['employer_rple'] ?? []);
        $this->signIn($admin)->get(route('setup68.show', [$draftDocs, 5]))
            ->assertOk()
            ->assertSee('employer-rple-only.pdf');
    }

    public function test_other_evidence_fields_in_section6_functional_skills_persist_and_download(): void
    {
        Storage::fake(config('evidence.disk'));
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $draft = GuidedSetup68::start($admin, $admin->auth_version);
        $defaults = FunctionalSkillsSetup82::defaults($admin);

        $mathsFile = UploadedFile::fake()->create('maths-interview-diag.pdf', 15, 'application/pdf');
        $engFile = UploadedFile::fake()->create('english-interview-ia.pdf', 15, 'application/pdf');

        $this->signIn($admin)->post(route('setup68.save', [$draft, 6]), [
            'version' => $draft->version,
            'next' => 6,
            'data' => [
                'maths' => [
                    ...$defaults['maths'],
                    'state' => 'recorded',
                    'initial_assessment' => 'IA-M-100',
                    'diagnostic' => 'DG-M-100',
                ],
                'english' => [
                    ...$defaults['english'],
                    'state' => 'pending',
                    'initial_assessment' => 'IA-E-100',
                ],
            ],
            'evidence_files' => [
                'maths_diagnostic' => [$mathsFile],
                'english_initial' => [$engFile],
            ],
        ])->assertRedirect();

        $draft->refresh();
        $this->assertCount(1, $draft->payload['evidence_files']['maths_diagnostic'] ?? []);
        $this->assertCount(1, $draft->payload['evidence_files']['english_initial'] ?? []);
        $this->signIn($admin)->get(route('setup68.show', [$draft, 6]))
            ->assertOk()
            ->assertSee('maths-interview-diag.pdf')
            ->assertSee('english-interview-ia.pdf');
    }

    #[TestWith(['tutor'])]
    #[TestWith(['apprentice'])]
    #[TestWith(['employer'])]
    #[TestWith(['mentor'])]
    public function test_unauthorised_roles_cannot_download_uploaded_setup_evidence(string $role): void
    {
        Storage::fake(config('evidence.disk'));
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true]);
        $draft = GuidedSetup68::start($admin, $admin->auth_version);
        $doc = UploadedFile::fake()->create('private-rple.pdf', 10, 'application/pdf');

        $this->signIn($admin)->post(route('setup68.save', [$draft, 5]), [
            'version' => $draft->version,
            'next' => 5,
            'data' => ['id' => $employer->id, 'agreement_ref' => 'PRIVATE-REF'],
            'evidence_files' => ['employer_rple' => [$doc]],
        ])->assertRedirect();

        $entry = $draft->refresh()->payload['evidence_files']['employer_rple'][0];
        $unauth = User::factory()->create(['role' => $role, 'active' => true]);

        $this->signIn($unauth)
            ->get(route('setup68.evidence.download', [$draft, 'employer_rple', $entry['id']]))
            ->assertForbidden();
    }
}
