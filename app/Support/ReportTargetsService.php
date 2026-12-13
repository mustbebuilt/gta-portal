<?php

namespace App\Support;

use App\Models\ReportConfigurableTarget;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class ReportTargetsService
{
    public const DEFAULTS = [
        'attendance_rate' => [
            'label' => 'Attendance rate',
            'area' => 'attendance',
            'target' => 90.0,
            'amber_floor' => 80.0,
            'direction' => 'min',
            'unit' => '%',
        ],
        'reviews_on_time' => [
            'label' => 'Progress reviews completed on time',
            'area' => 'quality_delivery',
            'target' => 95.0,
            'amber_floor' => 85.0,
            'direction' => 'min',
            'unit' => '%',
        ],
        'marking_within_7_days' => [
            'label' => 'Submitted work marked within 7 days',
            'area' => 'quality_delivery',
            'target' => 95.0,
            'amber_floor' => 85.0,
            'direction' => 'min',
            'unit' => '%',
        ],
        'registers_on_time' => [
            'label' => 'Completed session registers marked on time',
            'area' => 'quality_delivery',
            'target' => 100.0,
            'amber_floor' => 95.0,
            'direction' => 'min',
            'unit' => '%',
        ],
        'apprentices_on_track' => [
            'label' => 'Active apprentices on track (Green/Blue)',
            'area' => 'progress',
            'target' => 90.0,
            'amber_floor' => 80.0,
            'direction' => 'min',
            'unit' => '%',
        ],
        'otj_behind_plan_flag' => [
            'label' => 'OTJ hours behind approved plan flag',
            'area' => 'progress',
            'target' => 10.0,
            'amber_floor' => 5.0,
            'direction' => 'max',
            'unit' => '%',
        ],
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $targets = [];
        foreach (self::DEFAULTS as $key => $meta) {
            $targets[$key] = [
                'metric_key' => $key,
                ...$meta,
                'version' => 1,
                'updated_by' => null,
                'updated_at' => null,
                'reason' => 'GTA standard default',
            ];
        }

        if (! Schema::hasTable('report_configurable_targets')) {
            return $targets;
        }

        $saved = ReportConfigurableTarget::with('updatedBy:id,name')->get()->keyBy('metric_key');
        foreach ($saved as $key => $row) {
            if (! isset($targets[$key])) {
                continue;
            }
            $targets[$key]['target'] = (float) $row->target_value;
            $targets[$key]['amber_floor'] = $row->amber_floor !== null ? (float) $row->amber_floor : $targets[$key]['amber_floor'];
            $targets[$key]['version'] = (int) $row->version;
            $targets[$key]['updated_by'] = $row->updatedBy?->name;
            $targets[$key]['updated_at'] = $row->updated_at?->toIso8601String();
            $targets[$key]['reason'] = $row->reason ?? 'Updated by authorised manager';
        }

        return $targets;
    }

    /**
     * Evaluate a figure against its configured target.
     *
     * @param  array<string, array<string, mixed>>|null  $targets
     * @return array{status:string, label:string, target:float, unit:string}
     */
    public static function evaluate(string $key, ?float $value, ?array $targets = null): array
    {
        $targets ??= self::all();
        $cfg = $targets[$key] ?? self::DEFAULTS[$key];
        $target = (float) $cfg['target'];
        $amber = (float) ($cfg['amber_floor'] ?? $target);

        if ($value === null) {
            return ['status' => 'grey', 'label' => 'Unknown', 'target' => $target, 'unit' => $cfg['unit']];
        }

        if ($cfg['direction'] === 'max') {
            if ($value <= $amber) {
                return ['status' => 'green', 'label' => 'Within threshold', 'target' => $target, 'unit' => $cfg['unit']];
            }
            if ($value < $target) {
                return ['status' => 'amber', 'label' => 'Watch', 'target' => $target, 'unit' => $cfg['unit']];
            }

            return ['status' => 'red', 'label' => 'Flagged', 'target' => $target, 'unit' => $cfg['unit']];
        }

        if ($value >= $target) {
            return ['status' => 'green', 'label' => 'On target', 'target' => $target, 'unit' => $cfg['unit']];
        }
        if ($value >= $amber) {
            return ['status' => 'amber', 'label' => 'Watch', 'target' => $target, 'unit' => $cfg['unit']];
        }

        return ['status' => 'red', 'label' => 'Action needed', 'target' => $target, 'unit' => $cfg['unit']];
    }

    public static function update(User $actor, string $metricKey, float $targetValue, ?float $amberFloor, string $reason): ReportConfigurableTarget
    {
        abort_unless(LearningAccess::manager($actor), 403);
        if (! isset(self::DEFAULTS[$metricKey])) {
            throw ValidationException::withMessages(['metric_key' => 'Choose a recognised reporting target.']);
        }
        if ($targetValue < 0 || $targetValue > 100 || ($amberFloor !== null && ($amberFloor < 0 || $amberFloor > 100))) {
            throw ValidationException::withMessages(['target_value' => 'Target percentages must be between 0 and 100.']);
        }

        $meta = self::DEFAULTS[$metricKey];
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw ValidationException::withMessages(['reason' => 'Record a reason for changing the target.']);
        }

        return DB::transaction(function () use ($actor, $metricKey, $meta, $targetValue, $amberFloor, $trimmedReason): ReportConfigurableTarget {
            $existing = ReportConfigurableTarget::where('metric_key', $metricKey)->lockForUpdate()->first();
            $before = $existing
                ? ['target_value' => $existing->target_value, 'amber_floor' => $existing->amber_floor]
                : ['target_value' => $meta['target'], 'amber_floor' => $meta['amber_floor']];

            $row = $existing ?? new ReportConfigurableTarget([
                'metric_key' => $metricKey,
                'label' => $meta['label'],
                'direction' => $meta['direction'],
                'unit' => $meta['unit'],
                'version' => 1,
                'history' => [],
            ]);
            $row->target_value = $targetValue;
            $row->amber_floor = $amberFloor ?? ($existing ? $existing->amber_floor : $meta['amber_floor']);
            $row->updated_by = $actor->id;
            $row->reason = $trimmedReason;
            $row->version++;
            $row->history = [
                ...($row->history ?? []),
                [
                    'event' => 'target_updated',
                    'before' => $before,
                    'after' => ['target_value' => $row->target_value, 'amber_floor' => $row->amber_floor],
                    'by' => $actor->id,
                    'reason' => $trimmedReason,
                    'at' => now()->utc()->toIso8601String(),
                ],
            ];
            $row->save();

            return $row;
        });
    }
}
