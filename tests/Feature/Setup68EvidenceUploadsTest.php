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

    private function makeDocxUpload(string $filename, bool $validOoxml = true): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docx_test_');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        if ($validOoxml) {
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
            $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Fictional RPLE Word document</w:t></w:r></w:p></w:body></w:document>');
        } else {
            $zip->addFromString('not-word.txt', 'Plain zip masquerading as docx');
        }
        $zip->close();

        return new UploadedFile($tmp, $filename, 'application/zip', null, true);
    }

    public function test_patch02_1_valid_docx_and_docx_plus_pdf_uploads_save_reopen_and_download(): void
    {
        Storage::fake(config('evidence.disk'));
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true]);
        $draft = GuidedSetup68::start($admin, $admin->auth_version);

        // 1. Single valid .docx upload (even when client/finfo reports application/zip)
        $docx = $this->makeDocxUpload('employer-rple-assessment.docx', true);
        $this->signIn($admin)->post(route('setup68.save', [$draft, 5]), [
            'version' => $draft->version,
            'next' => 5,
            'data' => [
                'id' => $employer->id,
                'agreement_ref' => 'RPLE-WORD-01',
            ],
            'evidence_files' => [
                'employer_rple' => [$docx],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $files = $draft->payload['evidence_files']['employer_rple'] ?? [];
        $this->assertCount(1, $files);
        $this->assertSame('employer-rple-assessment.docx', $files[0]['name']);

        $this->signIn($admin)->get(route('setup68.show', [$draft, 5]))
            ->assertOk()
            ->assertSee('employer-rple-assessment.docx');

        $this->signIn($admin)->get(route('setup68.evidence.download', [$draft, 'employer_rple', $files[0]['id']]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // 2. Upload a second .docx and a .pdf together (multiple uploads)
        $docx2 = $this->makeDocxUpload('employer-rple-addendum.docx', true);
        $pdf = UploadedFile::fake()->create('employer-rple-signed.pdf', 18, 'application/pdf');
        $this->signIn($admin)->post(route('setup68.save', [$draft, 5]), [
            'version' => $draft->version,
            'next' => 5,
            'data' => [
                'id' => $employer->id,
                'agreement_ref' => 'RPLE-WORD-01',
            ],
            'evidence_files' => [
                'employer_rple' => [$docx2, $pdf],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $files = $draft->payload['evidence_files']['employer_rple'] ?? [];
        $this->assertCount(3, $files);
        $names = array_column($files, 'name');
        $this->assertSame(['employer-rple-assessment.docx', 'employer-rple-addendum.docx', 'employer-rple-signed.pdf'], $names);
    }

    public function test_patch02_1_rejected_file_shows_filename_under_field_preserves_version_and_retry_succeeds(): void
    {
        Storage::fake(config('evidence.disk'));
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true]);
        $draft = GuidedSetup68::start($admin, $admin->auth_version);
        $versionBefore = $draft->version;

        // Fake renamed .zip pretending to be .docx must be rejected cleanly
        $fakeDocx = $this->makeDocxUpload('not-really-word.docx', false);
        $this->signIn($admin)
            ->from(route('setup68.show', [$draft, 5]))
            ->followingRedirects()
            ->post(route('setup68.save', [$draft, 5]), [
                'version' => $draft->version,
                'next' => 5,
                'data' => ['id' => $employer->id, 'agreement_ref' => 'SHOULD-NOT-HALF-SAVE'],
                'evidence_files' => ['employer_rple' => [$fakeDocx]],
            ])
            ->assertOk()
            ->assertSee('data-evidence-error="employer_rple"', false)
            ->assertSee('not-really-word.docx')
            ->assertSee('Employer RPLE Assessment Reference');

        // Draft version must NOT have incremented and no partial attachment saved
        $draft->refresh();
        $this->assertSame($versionBefore, $draft->version);
        $this->assertEmpty($draft->payload['evidence_files']['employer_rple'] ?? []);

        // Retrying immediately with the same version and a valid .docx succeeds cleanly with 1 attachment
        $validDocx = $this->makeDocxUpload('real-rple.docx', true);
        $this->signIn($admin)->post(route('setup68.save', [$draft, 5]), [
            'version' => $versionBefore,
            'next' => 5,
            'data' => ['id' => $employer->id, 'agreement_ref' => 'RETRY-SUCCESS-01'],
            'evidence_files' => ['employer_rple' => [$validDocx]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertCount(1, $draft->payload['evidence_files']['employer_rple'] ?? []);
        $this->assertSame('real-rple.docx', $draft->payload['evidence_files']['employer_rple'][0]['name']);
    }
}
