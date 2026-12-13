<?php

namespace App\Console\Commands;

use App\Support\ElectronicReviewReminders;
use Illuminate\Console\Command;

class SendElectronicReviewReminders extends Command
{
    protected $signature = 'gta:electronic-reviews-remind';

    protected $description = 'Issue Day 3, Day 7 and Day 10 reminders for outstanding progress review signatures.';

    public function handle(): int
    {
        $counts = ElectronicReviewReminders::process();
        $this->info(sprintf(
            'Processed review signing reminders: day_3=%d, day_7=%d, day_10_escalation=%d',
            $counts['day_3'],
            $counts['day_7'],
            $counts['day_10_escalation'],
        ));

        return self::SUCCESS;
    }
}
