<?php

namespace App\Support;

use Illuminate\Support\Str;

class SimulatedSmsTransport
{
    /**
     * Send through the simulated SMS provider only; never purchase or call external SMS APIs.
     *
     * @return array{ok: bool, status: string, provider_ref: ?string, reason: ?string}
     */
    public static function send(string $recipientRef, string $message): array
    {
        if (config('communications.sms_enabled') !== true) {
            return [
                'ok' => false,
                'status' => 'sms_disabled',
                'provider_ref' => null,
                'reason' => 'sms_disabled',
            ];
        }

        if (config('communications.sms_driver', 'simulated') !== 'simulated') {
            return [
                'ok' => false,
                'status' => 'sms_provider_not_approved',
                'provider_ref' => null,
                'reason' => 'sms_provider_not_approved',
            ];
        }

        if (trim($recipientRef) === '' || trim($message) === '') {
            return [
                'ok' => false,
                'status' => 'invalid_sms_payload',
                'provider_ref' => null,
                'reason' => 'invalid_sms_payload',
            ];
        }

        return [
            'ok' => true,
            'status' => 'simulated_accepted',
            'provider_ref' => 'sim-sms-'.Str::uuid(),
            'reason' => null,
        ];
    }
}
