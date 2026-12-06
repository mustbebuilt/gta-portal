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
     * Validate any uploaded evidence files for $step before mutating the draft.
     * Displays the filename and a clear message under the matching field key.
     *
     * @return array<string, list<UploadedFile>>
     */
    public static function validateFromRequest(Request $request, int $step): array
    {
        $allowed = self::fieldsForStep($step);
        $raw = $request->allFiles()['evidence_files'] ?? null;
        if (! $allowed || ! is_array($raw) || ! $raw) {
            return [];
        }

        $filesToValidate = [];
        $errors = [];

        foreach ($raw as $field => $files) {
            if (! in_array($field, $allowed, true)) {
                continue;
            }
            $list = is_array($files) ? array_values(array_filter($files, fn ($f) => $f instanceof UploadedFile)) : ($files instanceof UploadedFile ? [$files] : []);
            if (! $list) {
                continue;
            }
            $label = self::FIELDS[$field]['label'] ?? 'Evidence documents';
            if (count($list) > 10) {
                $errors['evidence_files.'.$field][] = 'You can upload up to 10 documents at a time under '.$label.'.';
                continue;
            }
            foreach ($list as $file) {
                $safeName = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName()))), 0, 200);
                $safeName = $safeName !== '' ? $safeName : 'Selected file';
                $v = Validator::make(['file' => $file], ['file' => PrivateEvidence::rules()]);
                if ($v->fails()) {
                    $reason = $file->getSize() > 20480 * 1024
                        ? 'exceeds the 20 MB limit'
                        : 'is not a supported file (upload a valid PDF, Word .docx, PNG, JPG, or TXT file)';
                    $errors['evidence_files.'.$field][] = $safeName.' could not be uploaded under '.$label.': '.$reason.'.';
                } elseif ($file->getSize() <= 0) {
                    $errors['evidence_files.'.$field][] = $safeName.' could not be uploaded under '.$label.': file is empty.';
                }
            }
            $filesToValidate[$field] = $list;
        }

        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }

        return $filesToValidate;
    }

    /**
     * Validate and store any uploaded evidence files for $step onto $draft->payload['evidence_files'].
     * Existing files are always preserved; new files are appended without duplicating identical uploads.
     */
    public static function storeFromRequest(Request $request, Draft $draft, int $step, User $actor): int
    {
        $filesToValidate = self::validateFromRequest($request, $step);
        if (! $filesToValidate) {
            return 0;
        }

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

        $duplicatesToDelete = [];
        try {
            DB::transaction(function () use ($draft, $storedEntries, $actor, &$duplicatesToDelete): void {
                $locked = Draft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
                $payload = $locked->payload ?? [];
                $existing = is_array($payload['evidence_files'] ?? null) ? $payload['evidence_files'] : [];
                $added = 0;
                foreach ($storedEntries as $field => $entries) {
                    $currentList = $existing[$field] ?? [];
                    foreach ($entries as $entry) {
                        $alreadyPresent = collect($currentList)->contains(
                            fn (array $item) => ($item['name'] ?? null) === $entry['name'] && ($item['sha256'] ?? null) === $entry['sha256']
                        );
                        if ($alreadyPresent) {
                            $duplicatesToDelete[] = $entry;
                            continue;
                        }
                        $currentList[] = $entry;
                        $added++;
                    }
                    $existing[$field] = $currentList;
                }
                if ($added === 0) {
                    return;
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

        foreach ($duplicatesToDelete as $dup) {
            try {
                PrivateEvidence::delete($dup);
            } catch (\Throwable) {
            }
        }

        return $storedCount - count($duplicatesToDelete);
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
