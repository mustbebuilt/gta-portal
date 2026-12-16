<?php

namespace App\Support;

use App\Models\CentreManagerGrant;
use App\Models\TutorGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Strictly read-only Patch 08.2 operational, migration, scheduler, mail, Terms, and centre-cover audit.
 * Exposes zero passwords, tokens, raw email addresses, or private message contents.
 */
final class CommunicationsPilotAudit
{
    /** @return list<string> */
    private static function migrationNames(): array
    {
        return [
            '2026_12_14_000017_create_patch082_comms_foundation_tables',
            '2026_12_14_000018_create_patch082_digest_and_schedule_tables',
            '2026_12_14_000019_create_patch082_session_changes_and_confidential_tables',
            '2026_12_14_000020_create_patch082_breaks_and_destinations_tables',
        ];
    }

    /** @return list<string> */
    private static function tableNames(): array
    {
        return [
            'communication_deliveries',
            'communication_events',
            'invitation_tracking',
            'uk_calendar_holidays',
            'weekly_apprentice_summaries',
            'weekly_refresh_heartbeats',
            'session_change_revisions',
            'session_change_receipts',
            'senior_broadcasts',
            'confidential_support_messages',
            'apprentice_breaks',
            'post_completion_access',
            'destination_survey_stages',
        ];
    }

    /** @return array<string, mixed> */
    public static function inspect(): array
    {
        return [
            'mode' => 'read_only_audit',
            'writes_performed' => false,
            'sends_performed' => false,
            'checked_at_uk' => UkWorkingCalendar::toUk(now())->format('Y-m-d H:i:s T'),
            'deployed_configuration' => self::deployedConfiguration(),
            'migrations' => self::migrationEvidence(),
            'scheduler_history' => self::schedulerHistory(),
            'jobs_and_mail_counts' => self::jobsAndMailCounts(),
            'outstanding_terms_dates' => self::outstandingTermsDates(),
            'named_centre_cover_gaps' => self::namedCentreCoverGaps(),
        ];
    }

    /** @return array<string, mixed> */
    private static function deployedConfiguration(): array
    {
        $switches = [];
        foreach ([
            'enabled',
            'access_reminders',
            'monday_summary',
            'staff_priorities',
            'session_changes',
            'confidential_support',
            'breaks_return',
            'completion_destination',
            'review_reminders',
            'lifecycle_events',
            'sms_enabled',
        ] as $flag) {
            $switches[$flag] = config('communications.'.$flag) === true;
        }

        return [
            'app_env' => config('app.env'),
            'app_timezone' => config('app.timezone'),
            'queue_default' => config('queue.default'),
            'mail_default' => config('mail.default'),
            'cache_default' => config('cache.default'),
            'communications_switches' => $switches,
            'sms_driver' => config('communications.sms_driver', 'simulated'),
            'pilot_only' => config('communications.pilot_only') === true,
            'pilot_isolation_active' => CommunicationDispatcher::pilotIsolationActive(),
            'pilot_allowed_recipient_count' => count(CommunicationDispatcher::pilotAllowedEmails()),
            'legacy_switches' => [
                'portal_reminders_scheduled' => (bool) config('portal_reminders.scheduled', false),
                'support_plan_scheduled' => (bool) config('portal_reminders.support_plan_scheduled', false),
                'apprentice_notifications_enabled' => (bool) config('apprentice_notifications.enabled', false),
                'apprentice_notifications_scheduled' => (bool) config('apprentice_notifications.scheduled', false),
                'reminder_delivery_enabled' => (bool) config('reminder_delivery.enabled', false),
                'reminder_delivery_production_enabled' => (bool) config('reminder_delivery.production_enabled', false),
                'weekly_retention_scheduled' => (bool) config('weekly_retention.scheduled', false),
            ],
            'sla_rules' => [
                'cn12_tutor_followup' => 'same_day',
                'cn17_initial_working_days' => MarkingSla::INITIAL_WORKING_DAYS,
                'cn17_resubmission_working_days' => MarkingSla::RESUBMISSION_WORKING_DAYS,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function migrationEvidence(): array
    {
        $recorded = [];
        if (Schema::hasTable('migrations')) {
            $rows = DB::table('migrations')
                ->whereIn('migration', self::migrationNames())
                ->get()
                ->keyBy('migration');
            foreach (self::migrationNames() as $name) {
                $row = $rows->get($name);
                $recorded[$name] = [
                    'ran' => $row !== null,
                    'batch' => $row?->batch,
                ];
            }
        }

        $tables = [];
        foreach (self::tableNames() as $table) {
            $tables[$table] = Schema::hasTable($table);
        }

        $trainingSessionColumns = [];
        foreach (['replaces_session_id', 'centre_name', 'room_name', 'delivery_mode'] as $column) {
            $trainingSessionColumns[$column] = Schema::hasTable('training_sessions')
                && Schema::hasColumn('training_sessions', $column);
        }

        return [
            'migrations_recorded' => $recorded,
            'tables_present' => $tables,
            'training_session_columns' => $trainingSessionColumns,
            'all_present' => ! in_array(false, $tables, true) && ! in_array(false, $trainingSessionColumns, true),
        ];
    }

    /** @return array<string, mixed> */
    private static function schedulerHistory(): array
    {
        $gates = [
            'gta:invitation-reminders' => ['schedule' => 'hourly (Europe/London)', 'enabled' => CommunicationDispatcher::workflowEnabled('access_reminders')],
            'gta:monday-summary' => ['schedule' => 'daily 09:30 (Europe/London)', 'enabled' => CommunicationDispatcher::workflowEnabled('monday_summary')],
            'gta:staff-priorities' => ['schedule' => 'weekdays 09:00 (Europe/London)', 'enabled' => CommunicationDispatcher::workflowEnabled('staff_priorities')],
            'gta:electronic-reviews-remind' => ['schedule' => 'daily 09:00 (Europe/London)', 'enabled' => CommunicationDispatcher::workflowEnabled('review_reminders')],
            'gta:session-changes-dispatch' => ['schedule' => 'everyMinute (Europe/London)', 'enabled' => CommunicationDispatcher::workflowEnabled('session_changes')],
            'gta:break-return-checks' => ['schedule' => 'daily 09:10 (Europe/London)', 'enabled' => CommunicationDispatcher::workflowEnabled('breaks_return')],
            'gta:destination-surveys' => ['schedule' => 'daily 09:20 (Europe/London)', 'enabled' => CommunicationDispatcher::workflowEnabled('completion_destination')],
        ];

        return [
            'patch082_scheduled_commands' => $gates,
            'weekly_refresh_heartbeats' => [
                'count' => Schema::hasTable('weekly_refresh_heartbeats') ? DB::table('weekly_refresh_heartbeats')->count() : 0,
                'latest_at' => Schema::hasTable('weekly_refresh_heartbeats') ? DB::table('weekly_refresh_heartbeats')->max('completed_at') : null,
            ],
            'portal_reminder_runs' => [
                'count' => Schema::hasTable('portal_reminder_runs') ? DB::table('portal_reminder_runs')->count() : 0,
                'latest_at' => Schema::hasTable('portal_reminder_runs') ? DB::table('portal_reminder_runs')->max('created_at') : null,
            ],
            'daily_priority_digests' => [
                'count' => Schema::hasTable('daily_priority_digests') ? DB::table('daily_priority_digests')->count() : 0,
                'latest_date' => Schema::hasTable('daily_priority_digests') ? DB::table('daily_priority_digests')->max('digest_date') : null,
            ],
            'weekly_apprentice_summaries' => [
                'count' => Schema::hasTable('weekly_apprentice_summaries') ? DB::table('weekly_apprentice_summaries')->count() : 0,
                'latest_send_date' => Schema::hasTable('weekly_apprentice_summaries') ? DB::table('weekly_apprentice_summaries')->max('send_date') : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function jobsAndMailCounts(): array
    {
        $pendingJobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedCount = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $recentFailed = [];
        if ($failedCount > 0 && Schema::hasTable('failed_jobs')) {
            $recentFailed = DB::table('failed_jobs')
                ->select(['id', 'connection', 'queue', 'failed_at'])
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(fn ($r) => (array) $r)
                ->all();
        }

        $byStatus = Schema::hasTable('communication_deliveries')
            ? DB::table('communication_deliveries')->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status')->all()
            : [];
        $byChannel = Schema::hasTable('communication_deliveries')
            ? DB::table('communication_deliveries')->select('channel', DB::raw('count(*) as total'))->groupBy('channel')->pluck('total', 'channel')->all()
            : [];
        $pdfByStatus = Schema::hasTable('review_pdf_deliveries')
            ? DB::table('review_pdf_deliveries')->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status')->all()
            : [];
        $eventsCount = Schema::hasTable('communication_events') ? DB::table('communication_events')->count() : 0;

        return [
            'pending_jobs_count' => $pendingJobs,
            'failed_jobs_count' => $failedCount,
            'recent_failed_jobs' => $recentFailed,
            'communication_deliveries_total' => array_sum($byStatus),
            'communication_deliveries_by_status' => $byStatus,
            'communication_deliveries_by_channel' => $byChannel,
            'communication_events_count' => $eventsCount,
            'review_pdf_deliveries_total' => array_sum($pdfByStatus),
            'review_pdf_deliveries_by_status' => $pdfByStatus,
        ];
    }

    /** @return array<string, mixed> */
    private static function outstandingTermsDates(): array
    {
        $terms = Schema::hasTable('portal_terms_versions')
            ? DB::table('portal_terms_versions')
                ->select(['version', 'effective_date', 'state', 'enabled', 'published_at'])
                ->orderByDesc('id')
                ->get()
                ->map(fn ($r) => (array) $r)
                ->all()
            : [];

        $privacyState = Schema::hasTable('portal_privacy_state')
            ? (array) (DB::table('portal_privacy_state')->select(['id', 'revision', 'current_notice_id', 'enabled'])->first() ?? [])
            : [];

        $privacyNotices = Schema::hasTable('portal_privacy_notices')
            ? DB::table('portal_privacy_notices')
                ->select(['id', 'label', 'state'])
                ->orderByDesc('created_at')
                ->get()
                ->map(fn ($r) => (array) $r)
                ->all()
            : [];

        $outstanding = [];
        $hasEnabledTerms = collect($terms)->contains(fn (array $t) => ($t['state'] ?? null) === 'Published' && (bool) ($t['enabled'] ?? false) === true);
        if (! $hasEnabledTerms) {
            $outstanding[] = 'GTA Portal Terms of Use: no published+enabled version with confirmed effective_date is currently active (awaiting Jon Mace / Compliance confirmation before gta:terms-publish --enable).';
        }
        if (! ((bool) ($privacyState['enabled'] ?? false))) {
            $outstanding[] = 'GTA Privacy Statement notice gate: portal_privacy_state.enabled is false (awaiting CEO publication & effective-date confirmation; PDF effective-date confirmation still open).';
        }

        return [
            'terms_versions' => $terms,
            'privacy_state' => $privacyState,
            'privacy_notices' => $privacyNotices,
            'outstanding_items' => $outstanding,
        ];
    }

    /** @return array<string, mixed> */
    private static function namedCentreCoverGaps(): array
    {
        $groups = TutorGroup::where('active', true)->orderBy('id')->get();
        $activeGrants = Schema::hasTable('centre_manager_grants')
            ? CentreManagerGrant::where('active', true)
                ->whereDate('expires_on', '>=', today())
                ->get()
            : collect();

        $grantedGroupIds = [];
        foreach ($activeGrants as $grant) {
            $policy = $grant->user_id ? CentreManagerAccess::policy(User::find($grant->user_id)) : null;
            if (! $policy) {
                continue;
            }
            if ($policy['administrator'] ?? false) {
                continue;
            }
            foreach ($policy['groups'] ?? [] as $gid) {
                $grantedGroupIds[(int) $gid] = true;
            }
        }

        $activeNamedManagers = User::where('active', true)->where('role', 'manager')->count();
        $activeEmployerUsers = User::where('active', true)->where('role', 'employer')->count();
        $activeEmployerGrants = Schema::hasTable('employer_apprentice_grants')
            ? DB::table('employer_apprentice_grants')->where('active', true)->count()
            : 0;
        $gapRows = [];
        foreach ($groups as $group) {
            $hasTutor = $group->tutor_id !== null && User::whereKey($group->tutor_id)->where('active', true)->exists();
            $hasGrant = isset($grantedGroupIds[$group->id]);
            $gaps = [];
            if (! $hasTutor) {
                $gaps[] = 'missing_assigned_tutor';
            }
            if (! $hasGrant) {
                $gaps[] = 'missing_active_centre_manager_grant';
            }
            if ($gaps !== []) {
                $gapRows[] = [
                    'group_id' => $group->id,
                    'reference' => $group->reference,
                    'name' => $group->name,
                    'has_assigned_tutor' => $hasTutor,
                    'has_centre_manager_grant' => $hasGrant,
                    'gaps' => $gaps,
                ];
            }
        }

        return [
            'active_tutor_groups_count' => $groups->count(),
            'active_restricted_centre_manager_grants_count' => $activeGrants->count(),
            'active_manager_role_users_count' => $activeNamedManagers,
            'active_employer_role_users_count' => $activeEmployerUsers,
            'active_employer_grants_count' => $activeEmployerGrants,
            'groups_with_gaps_count' => count($gapRows),
            'groups_with_gaps' => $gapRows,
        ];
    }
}
