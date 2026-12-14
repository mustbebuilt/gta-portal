<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\CaseStudy;
use App\Models\EvidenceRestoreRun;
use App\Models\IndividualDeliveryPlan;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\Qualification;
use App\Models\StaffDevelopmentProfile;
use App\Models\StaffHandoverBatch;
use App\Models\TaskEvidence;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

class InspectionEvidenceAudit
{
    /**
     * C3-T19: Trace populated handover, staff development (schema/aggregate only — zero private HR text),
     * and case study records before any field removal. Retains all unproven overlaps pending evidence.
     *
     * @return array{summary: array<string, int>, rows: list<array<string, mixed>>}
     */
    public static function fieldTrace(): array
    {
        $handoverTotal = StaffHandoverBatch::count();
        $handoverApplied = StaffHandoverBatch::where('state', 'Applied')->count();

        // Aggregate count only — never reads or exposes private HR payload text to ordinary Admin
        $devProfilesTotal = StaffDevelopmentProfile::count();
        $devPopulatedCount = StaffDevelopmentProfile::whereNotNull('payload')->count();

        $casesTotal = CaseStudy::count();
        $casesApproved = CaseStudy::where('status', 'Approved')->get()->filter(fn (CaseStudy $c) => $c->currentApprovedCopy() !== null)->count();

        $rows = [
            [
                'domain' => 'Staff Handover',
                'field_group' => 'staff_handover_batches (from_user_id, target_user_id, source, receipt, state)',
                'populated_count' => $handoverTotal,
                'verified_count' => $handoverApplied,
                'source' => 'staff_handover_batches + staff_handover_events (StaffHandover::prepare / review / apply)',
                'calculation' => 'Frozen encrypted point-in-time caseload & open-workload snapshot at preparation vs live StaffHandover::workload() counts',
                'purpose' => 'Caseload continuity and audit trail when reassigning Tutor, Mentor or Careers duties',
                'authority' => 'Prepared by Admin/CEO; independently checked and applied by a different Admin/CEO; incoming recipient views assigned scope only',
                'record_need' => 'Required operational & audit record of transferred responsibilities',
                'duplicate_status' => 'Retained pending evidence — point-in-time workload snapshot overlaps live caseload counts by design and must not be removed',
            ],
            [
                'domain' => 'Staff Development',
                'field_group' => 'staff_development_profiles (user_id, payload.months, payload.cpd, payload.objectives)',
                'populated_count' => $devPopulatedCount,
                'verified_count' => $devProfilesTotal,
                'source' => 'staff_development_profiles (StaffDevelopmentController — HR-restricted payload)',
                'calculation' => 'Monthly point-in-time development/impact capture vs live MonthlyScorecard operational figures (private HR notes excluded from Admin trace)',
                'purpose' => 'Line-management CPD, observation reflection and teaching quality development',
                'authority' => 'Employee, assigned line manager (manager_id) or CEO only; ordinary Admin sees schema/count trace without HR text',
                'record_need' => 'Protected HR and professional development record',
                'duplicate_status' => 'Retained pending evidence — unproven overlap between monthly profile metrics and live scorecards kept pending CEO/HR evidence review',
            ],
            [
                'domain' => 'Anonymised Case Studies',
                'field_group' => 'case_studies (fields.starting_point, fields.response, fields.measure, fields.outcome, fields.limitations, approved_copies, privacy)',
                'populated_count' => $casesTotal,
                'verified_count' => $casesApproved,
                'source' => 'case_studies + resources/data/case-study-fields.json (CaseStudyController)',
                'calculation' => 'Authored qualitative narrative paired with cited measure/limitations; frozen into approved_copies[version] upon independent approval',
                'purpose' => 'Anonymised inspection impact examples with explicit privacy confirmation',
                'authority' => 'Authored by authorised staff; privacy & publication copy independently approved by Admin/CEO',
                'record_need' => 'Inspection evidence supplement (drafts excluded from inspection overview)',
                'duplicate_status' => 'Retained pending evidence — measure/outcome narrative overlaps live Support/Cohort summaries conceptually; 0 fields or columns removed',
            ],
        ];

        return [
            'summary' => [
                'handover_batches' => $handoverTotal,
                'handover_applied' => $handoverApplied,
                'development_profiles' => $devProfilesTotal,
                'case_studies_total' => $casesTotal,
                'case_studies_approved' => $casesApproved,
                'columns_removed' => 0,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * C3-T20: Compute missing and unconnected inspection sources visibly so gaps are never hidden.
     *
     * @return array{total_gaps: int, items: list<array{code: string, label: string, missing_count: int, detail: string, url: ?string}>}
     */
    public static function missingSources(): array
    {
        $missingProgramme = Apprentice::whereNull('programme_id')
            ->orWhereDoesntHave('programmeRecord', fn ($q) => $q->where('active', true))
            ->count();

        $missingDeliveryPlan = Apprentice::whereNotIn('id', function ($q): void {
            $q->select('apprentice_id')
                ->from('individual_delivery_plans')
                ->where('active', true)
                ->whereNotNull('approved');
        })->count();

        // Use indexed covering column template_kind instead of hydrating 13,000+ template JSON blobs.
        $sourcePendingTasks = DB::table('learning_tasks')
            ->where(function ($q): void {
                $q->whereNull('template_kind')
                    ->orWhere('template_kind', 'source-pending');
            })
            ->count();

        $sourcedApprenticeIds = [];
        foreach (DB::table('programme_outcomes')->select(['apprentice_id', 'context'])->cursor() as $row) {
            $ctx = is_string($row->context) ? json_decode($row->context, true) : null;
            if (is_array($ctx) && filled($ctx['sourceRef'] ?? null)) {
                $sourcedApprenticeIds[(int) $row->apprentice_id] = true;
            }
        }
        $missingOutcomeSource = 0;
        foreach (DB::table('apprentices')->pluck('id') as $appId) {
            if (! isset($sourcedApprenticeIds[(int) $appId])) {
                $missingOutcomeSource++;
            }
        }

        // Verify local private evidence files directly and validate remote S3/R2 object bindings via metadata
        // without issuing per-row synchronous network HeadObject calls or throwing on legacy disk references.
        $missingPrivateFiles = 0;
        $remoteObjectCount = 0;
        foreach (DB::table('task_evidence')->select(['id', 'disk', 'path', 'sha256', 'bytes'])->cursor() as $ev) {
            $entry = [
                'disk' => $ev->disk,
                'path' => $ev->path,
                'sha256' => $ev->sha256,
                'bytes' => is_numeric($ev->bytes) ? (int) $ev->bytes : 0,
            ];
            if (! filled($entry['path']) || ! is_string($entry['sha256']) || ! preg_match('/^[a-f0-9]{64}$/', $entry['sha256']) || $entry['bytes'] <= 0) {
                $missingPrivateFiles++;
                continue;
            }
            try {
                $loc = PrivateEvidence::location($entry);
                $driver = (string) config('filesystems.disks.'.$loc['disk'].'.driver', '');
                if ($driver === 'local') {
                    if (! PrivateEvidence::exists($entry)) {
                        $missingPrivateFiles++;
                    }
                } else {
                    $remoteObjectCount++;
                }
            } catch (\Throwable) {
                $missingPrivateFiles++;
            }
        }

        $qualWithoutFiles = 0;
        foreach (DB::table('qualifications')->whereIn('status', ['Achieved', 'Already held'])->select(['id', 'files'])->cursor() as $qual) {
            $files = is_string($qual->files) ? json_decode($qual->files, true) : null;
            if (! is_array($files) || count($files) === 0) {
                $qualWithoutFiles++;
            }
        }

        $privateEvidenceDetail = $missingPrivateFiles > 0
            ? $missingPrivateFiles.' referenced private evidence object(s) could not be found on local storage or have unverified disk/metadata bindings.'
            : ($remoteObjectCount > 0
                ? 'All referenced task evidence bindings verified ('.$remoteObjectCount.' remote private storage object(s); byte-level object checks run via recovery rehearsals).'
                : 'All referenced task evidence objects present on storage disk.');

        $items = [
            [
                'code' => 'programme_link',
                'label' => 'Apprentices missing active programme/standard link',
                'missing_count' => $missingProgramme,
                'detail' => $missingProgramme > 0 ? $missingProgramme.' apprentice record(s) lack an active standard/version link.' : 'All apprentices linked to an active programme.',
                'url' => route('apprentices.index'),
            ],
            [
                'code' => 'approved_delivery_plan',
                'label' => 'Apprentices missing approved Individual Delivery Plan',
                'missing_count' => $missingDeliveryPlan,
                'detail' => $missingDeliveryPlan > 0 ? $missingDeliveryPlan.' apprentice(s) have no active approved Individual Delivery Plan.' : 'All apprentices have an approved delivery plan.',
                'url' => route('dashboard.index'),
            ],
            [
                'code' => 'task_curriculum_source',
                'label' => 'Training tasks awaiting programme curriculum source',
                'missing_count' => $sourcePendingTasks,
                'detail' => $sourcePendingTasks > 0 ? $sourcePendingTasks.' task(s) remain in source-pending state.' : 'No tasks in source-pending state.',
                'url' => route('curriculum-sources.index'),
            ],
            [
                'code' => 'outcome_source_reference',
                'label' => 'Apprentices missing verified programme-outcome source reference',
                'missing_count' => $missingOutcomeSource,
                'detail' => $missingOutcomeSource > 0 ? $missingOutcomeSource.' apprentice(s) have no recorded outcome sourceRef.' : 'All apprentices have a recorded outcome source reference.',
                'url' => route('retention.report'),
            ],
            [
                'code' => 'private_evidence_objects',
                'label' => 'Referenced private task evidence files missing on storage disk',
                'missing_count' => $missingPrivateFiles,
                'detail' => $privateEvidenceDetail,
                'url' => route('evidence-restore.index'),
            ],
            [
                'code' => 'qualification_certificates',
                'label' => 'Achieved qualifications without uploaded certificate file',
                'missing_count' => $qualWithoutFiles,
                'detail' => $qualWithoutFiles > 0 ? $qualWithoutFiles.' achieved qualification(s) have no attached certificate file.' : 'All achieved qualifications have certificate files attached.',
                'url' => route('dashboard.index'),
            ],
            [
                'code' => 'safeguarding_assurance',
                'label' => 'Safeguarding & governance external assurance references',
                'missing_count' => 1,
                'detail' => 'Controlled safeguarding assurance references and governance board packs remain unconnected external sources (awaiting GTA source approval).',
                'url' => null,
            ],
        ];

        $totalGaps = collect($items)->sum(fn (array $item) => $item['missing_count'] > 0 ? 1 : 0);

        return [
            'total_gaps' => $totalGaps,
            'items' => $items,
        ];
    }

    /**
     * C3-T20: Verify BOTH an isolated restored database AND restored private evidence bytes.
     * A recorded recovery log or run state alone NEVER counts as a successful restore.
     *
     * @return array{
     *   successful_restore: bool,
     *   log_recorded: bool,
     *   isolated_database_verified: bool,
     *   private_evidence_bytes_verified: bool,
     *   verified_objects: int,
     *   expected_objects: int,
     *   verdict: string,
     *   reasons: list<string>
     * }
     */
    public static function verifyIsolatedRestore(EvidenceRestoreRun $run, ?Connection $isolatedDb = null): array
    {
        $logRecorded = $run->state === 'Verified restore rehearsal'
            || DB::table('evidence_restore_events')->where('run_id', $run->id)->where('event', 'finished')->exists();

        $reasons = [];
        $isolatedDbVerified = false;
        $primaryDb = DB::connection();

        if ($isolatedDb === null) {
            $reasons[] = 'No isolated restored database connection was supplied or verified.';
        } elseif ($isolatedDb === $primaryDb || (
            $isolatedDb->getDriverName() === $primaryDb->getDriverName()
            && (string) $isolatedDb->getDatabaseName() === (string) $primaryDb->getDatabaseName()
        )) {
            $reasons[] = 'Supplied database connection is not isolated from the live primary database.';
        } else {
            try {
                $schemaCheck = ApplicationSchema::inspectSchema($isolatedDb->getSchemaBuilder());
                $hasEvidenceTable = $isolatedDb->getSchemaBuilder()->hasTable('task_evidence');
                $isolatedEvidenceCount = $hasEvidenceTable ? $isolatedDb->table('task_evidence')->count() : 0;
                if (($schemaCheck['status'] ?? '') === 'pass' && $hasEvidenceTable && $isolatedEvidenceCount > 0) {
                    $isolatedDbVerified = true;
                } else {
                    $reasons[] = 'Isolated database failed schema contract check or contains zero restored evidence metadata rows.';
                }
            } catch (\Throwable) {
                $reasons[] = 'Isolated database probe failed.';
            }
        }

        $items = is_array($run->manifest['items'] ?? null) ? $run->manifest['items'] : [];
        $expectedObjects = count($items);
        $verifiedObjects = 0;
        $privateBytesVerified = false;

        if ($expectedObjects === 0) {
            $reasons[] = 'Restore manifest contains no verifiable private evidence objects.';
        } else {
            $maxBytes = (int) ($run->manifest['max_object_bytes'] ?? 20 * 1024 * 1024);
            foreach ($items as $item) {
                try {
                    $dest = $item['destination'] ?? null;
                    $src = $item['source'] ?? null;
                    if (! is_array($dest) || ! is_array($src)) {
                        continue;
                    }
                    $actual = PrivateEvidence::fingerprint($dest, $maxBytes);
                    if ($actual['exists']
                        && $actual['bytes'] === ($src['bytes'] ?? -1)
                        && hash_equals((string) ($src['sha256'] ?? ''), (string) ($actual['sha256'] ?? ''))) {
                        $verifiedObjects++;
                    }
                } catch (\Throwable) {
                    // Counted via mismatch below
                }
            }
            if ($verifiedObjects === $expectedObjects) {
                $privateBytesVerified = true;
            } else {
                $reasons[] = sprintf('Only %d of %d restored private evidence object(s) matched expected SHA-256 bytes on the isolated disk.', $verifiedObjects, $expectedObjects);
            }
        }

        $successful = $isolatedDbVerified && $privateBytesVerified;
        if (! $successful && $logRecorded) {
            array_unshift($reasons, 'Recovery log alone cannot count as a successful restore.');
        }

        return [
            'successful_restore' => $successful,
            'log_recorded' => $logRecorded,
            'isolated_database_verified' => $isolatedDbVerified,
            'private_evidence_bytes_verified' => $privateBytesVerified,
            'verified_objects' => $verifiedObjects,
            'expected_objects' => $expectedObjects,
            'verdict' => $successful
                ? 'Verified isolated database and private evidence restore'
                : ($logRecorded
                    ? 'Unverified — recovery log alone cannot count as a successful restore'
                    : 'Incomplete — isolated database and private evidence bytes not yet verified'),
            'reasons' => $reasons,
        ];
    }
}
