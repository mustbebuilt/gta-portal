<?php

return [
    'enabled' => (bool) env('GTA_COMMS_ENABLED', false),

    // Individual workflow release switches (all disabled by default until GTA operational approval).
    'access_reminders' => (bool) env('GTA_COMMS_ACCESS_REMINDERS', false),
    'monday_summary' => (bool) env('GTA_COMMS_MONDAY_SUMMARY', false),
    'staff_priorities' => (bool) env('GTA_COMMS_STAFF_PRIORITIES', false),
    'session_changes' => (bool) env('GTA_COMMS_SESSION_CHANGES', false),
    'confidential_support' => (bool) env('GTA_COMMS_CONFIDENTIAL_SUPPORT', false),
    'breaks_return' => (bool) env('GTA_COMMS_BREAKS_RETURN', false),
    'completion_destination' => (bool) env('GTA_COMMS_COMPLETION_DESTINATION', false),
    'review_reminders' => (bool) env('GTA_COMMS_REVIEW_REMINDERS', false),
    'lifecycle_events' => (bool) env('GTA_COMMS_LIFECYCLE_EVENTS', false),
    'sms_enabled' => (bool) env('GTA_COMMS_SMS_ENABLED', false),

    'sms_driver' => env('GTA_COMMS_SMS_DRIVER', 'simulated'),
    'pilot_only' => (bool) env('GTA_COMMS_PILOT_ONLY', false),
    'pilot_allowed_recipients' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('GTA_COMMS_PILOT_RECIPIENTS', ''))
    ))),
    'undo_window_seconds' => (int) env('GTA_COMMS_UNDO_SECONDS', 30),
    'help_phone' => '01302 832831',
    'from_name' => 'GTA Apprentice Portal',
    'invitation_expiry_minutes' => (int) env('GTA_INVITATION_EXPIRY_MINUTES', 60),

    // England & Wales bank holidays used for Europe/London working-day calculations.
    'uk_bank_holidays' => [
        '2025-01-01',
        '2025-04-18',
        '2025-04-21',
        '2025-05-05',
        '2025-05-26',
        '2025-08-25',
        '2025-12-25',
        '2025-12-26',
        '2026-01-01',
        '2026-04-03',
        '2026-04-06',
        '2026-05-04',
        '2026-05-25',
        '2026-08-31',
        '2026-12-25',
        '2026-12-28',
        '2027-01-01',
        '2027-03-26',
        '2027-03-29',
        '2027-05-03',
        '2027-05-31',
        '2027-08-30',
        '2027-12-27',
        '2027-12-28',
        '2028-01-03',
        '2028-04-14',
        '2028-04-17',
        '2028-05-01',
        '2028-05-29',
        '2028-08-28',
        '2028-12-25',
        '2028-12-26',
    ],
];
