<?php

namespace App\Support;

use App\Models\ApprenticeSetupDraft68 as Draft;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Private evidence uploads linked to Add Apprentice (setup68) evidence reference fields. */
final class SetupEvidence68
{
    /** @var array<string, array{step: int, label: string}> */
    public const FIELDS = [
        'rpl_assessment' => ['step' => 4, 'label' => 'Completed assessment reference'],
        'agreed_plan_source' => ['step' => 4, 'label' => 'Agreed Training Plan / Timetable reference'],
        'employer_rple' => ['step' => 5, 'label' => 'Employer RPLE Assessment Reference'],
        'maths_initial' => ['step' => 6, 'label' => 'Maths interview initial assessment result / reference'],
        'maths_diagnostic' => ['step' => 6, 'label' => 'Maths interview diagnostic result / reference'],
        'english_initial' => ['step' => 6, 'label' => 'English interview initial assessment result / reference'],
        'english_diagnostic' => ['step' => 6, 'label' => 'English interview diagnostic result / reference'],
    ];

    /** @return list<string> */
    public static function fieldsForStep(int $step): array
    {
        return array_keys(array_filter(self::FIELDS, fn (array $meta) => $meta['step'] === $step));
    }

    /**
     * Validate and store any uploaded evidence files for $step onto $draft->payload['evidence_files'].
     * Existing files are always preserved; new files are appended.
     */
    public static function storeFromRequest(Request $request, Draft $draft, int $step, User $actor): int
    {
        $allowed = self::fieldsForStep($step);
        $raw = $request->allFiles()['evidence_files'] ?? null;
        if (! $allowed || ! is_array($raw) || ! $raw) {
            return 0;
        }

        $rules = [];
        $filesToValidate = [];
        foreach ($raw as $field => $files) {
            if (! in_array($field, $allowed, true)) {
                continue;
            }
            $list = is_array($files) ? array_values(array_filter($files, fn ($f) => $f instanceof UploadedFile)) : ($files instanceof UploadedFile ? [$files] : []);
            if (! $list) {
                continue;
            }
            $filesToValidate[$field] = $list;
            $rules[$field] = ['array', 'max:10'];
            $rules[$field.'.*'] = PrivateEvidence::rules();
        }

        if (! $filesToValidate) {
            return 0;
        }

        Validator::make($filesToValidate, $rules)->validate();

        $storedEntries = [];
        $storedCount = 0;
        foreach ($filesToValidate as $field => $list) {
            foreach ($list as $file) {
                $entry = PrivateEvidence::store($file, 'setup68-evidence/'.$draft->id.'/'.$field, $actor->id);
                $entry['field'] = $field;
                $entry['apprentice_id'] = $draft->apprentice_id;
                $storedEntries[$field][] = $entry;
                $storedCount++;
            }
        }

        try {
            DB::transaction(function () use ($draft, $storedEntries, $actor): void {
                $locked = Draft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
                $payload = $locked->payload ?? [];
                $existing = is_array($payload['evidence_files'] ?? null) ? $payload['evidence_files'] : [];
                foreach ($storedEntries as $field => $entries) {
                    $existing[$field] = [...($existing[$field] ?? []), ...$entries];
                }
                $payload['evidence_files'] = $existing;
                $locked->payload = $payload;
                $locked->version++;
                $locked->save();

                if ($locked->apprentice_id) {
                    DB::table('audit_events')->insert([
                        'user_id' => $actor->id,
                        'apprentice_id' => $locked->apprentice_id,
                        'event' => 'setup68_evidence_uploaded',
                        'created_at' => now(),
                    ]);
                }
            }, 3);
        } catch (\Throwable $e) {
            foreach ($storedEntries as $entries) {
                foreach ($entries as $entry) {
                    try {
                        PrivateEvidence::delete($entry);
                    } catch (\Throwable) {
                    }
                }
            }
            throw $e;
        }

        return $storedCount;
    }

    public static function findEntry(Draft $draft, string $field, string $fileId): ?array
    {
        if (! isset(self::FIELDS[$field])) {
            return null;
        }

        $list = $draft->payload['evidence_files'][$field] ?? [];
        foreach ($list as $entry) {
            if (($entry['id'] ?? null) === $fileId) {
                return $entry;
            }
        }

        return null;
    }
}
