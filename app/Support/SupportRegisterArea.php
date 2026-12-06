<?php

namespace App\Support;

use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for Support Register vs Retention Register marker routing.
 *
 * Routing rules (GTA Portal Patch 03):
 * - IM34, IM35, IM36, IM37, IM39 -> Retention Register
 * - IM38 (Barriers to learning) -> Support Register
 * - IM40 (Other) -> Explicit choice of 'support' or 'retention' + reason (saved against assignment).
 *   Historical IM40 with no recorded register returns null so it stays visible for authorised review
 *   and is never guessed from private notes or dropped.
 * - All remaining markers (IM1-IM33) -> Support Register.
 */
final class SupportRegisterArea
{
    public const SUPPORT = 'support';
    public const RETENTION = 'retention';

    public const AREAS = [
        self::SUPPORT => 'Support Register',
        self::RETENTION => 'Retention Register',
    ];

    public const SHORT_LABELS = [
        self::SUPPORT => 'Support',
        self::RETENTION => 'Retention',
    ];

    public const RETENTION_CODES = ['IM34', 'IM35', 'IM36', 'IM37', 'IM39'];
    public const OTHER_CODE = 'IM40';

    public static function normalize(?string $area): ?string
    {
        $area = is_string($area) ? strtolower(trim($area)) : null;

        return in_array($area, [self::SUPPORT, self::RETENTION], true) ? $area : null;
    }

    public static function forCode(?string $code, ?string $recordedArea = null): ?string
    {
        if (! is_string($code) || $code === '') {
            return null;
        }

        if (in_array($code, self::RETENTION_CODES, true)) {
            return self::RETENTION;
        }

        if ($code === self::OTHER_CODE) {
            return self::normalize($recordedArea);
        }

        return self::SUPPORT;
    }

    public static function forConcern(SupportConcern $concern, ?SupportMarkerSchedule71 $schedule = null): ?string
    {
        $recorded = $concern->register_area ?? $schedule?->register_area;

        return self::forCode($concern->code, $recorded);
    }

    public static function requiresExplicitArea(?string $code): bool
    {
        return $code === self::OTHER_CODE;
    }

    public static function isHistoricalUnassignedIm40(?string $code, ?string $recordedArea): bool
    {
        return $code === self::OTHER_CODE && self::normalize($recordedArea) === null;
    }

    public static function resolveForAssignment(string $code, ?string $requestedArea, ?string $expectedArea = null): string
    {
        if ($code === self::OTHER_CODE) {
            $chosen = self::normalize($requestedArea ?? $expectedArea);
            if ($chosen === null) {
                throw ValidationException::withMessages([
                    'register_area' => 'Choose whether IM40 (Other) belongs to the Support Register or Retention Register.',
                ]);
            }
            if ($expectedArea !== null && $chosen !== $expectedArea) {
                throw ValidationException::withMessages([
                    'register_area' => 'Choose a register area matching '.self::label($expectedArea).'.',
                ]);
            }

            return $chosen;
        }

        $area = self::forCode($code);
        if ($expectedArea !== null && $area !== $expectedArea) {
            throw ValidationException::withMessages([
                'code' => $code.' belongs to the '.self::label($area).', not the '.self::label($expectedArea).'.',
            ]);
        }

        return $area ?? self::SUPPORT;
    }

    public static function isCodeValidForArea(string $code, string $area): bool
    {
        if ($code === self::OTHER_CODE) {
            return true;
        }

        return self::forCode($code) === $area;
    }

    public static function codesForArea(?string $area, array $allCodes): array
    {
        $area = self::normalize($area);
        if ($area === null) {
            return $allCodes;
        }

        return array_filter(
            $allCodes,
            fn (string $label, string $code) => self::isCodeValidForArea($code, $area),
            ARRAY_FILTER_USE_BOTH
        );
    }

    public static function label(?string $area): string
    {
        return match (self::normalize($area)) {
            self::SUPPORT => 'Support Register',
            self::RETENTION => 'Retention Register',
            default => 'Support and Retention Registers',
        };
    }

    public static function planLabel(?string $area): string
    {
        return match (self::normalize($area)) {
            self::RETENTION => 'Retention Action Plan',
            default => 'Support Plan',
        };
    }
}
