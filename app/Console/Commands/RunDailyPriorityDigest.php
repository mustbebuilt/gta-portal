<?php

namespace App\Console\Commands;

use App\Support\DailyPriorityDigestService;
use Illuminate\Console\Command;

class RunDailyPriorityDigest extends Command
{
    protected $signature = 'portal:daily-priority-digest {--date= : YYYY-MM-DD digest date}';

    protected $description = 'Create idempotent in-portal daily priority digests without replaying completed review PDFs';

    public function handle(): int
    {
        $result = DailyPriorityDigestService::runForDate($this->option('date') ?: null);
        $this->info("Daily digest ({$result['date']}): {$result['created']} created, {$result['already_recorded']} existing, {$result['skipped']} empty.");

        return self::SUCCESS;
    }
}
