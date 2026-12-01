<?php

namespace App\Console\Commands;

use App\Models\TaskReminderEmailDelivery;
use App\Services\TaskReminderEmailService;
use Illuminate\Console\Command;

class RetryTaskReminderEmails extends Command
{
    protected $signature = 'sps:retry-task-reminder-emails';
    protected $description = 'Process due task reminder email deliveries without recreating notifications.';

    public function handle(TaskReminderEmailService $emails): int
    {
        $emails->processDue();
        $review = TaskReminderEmailDelivery::whereIn('status', ['failed', 'uncertain'])->count();
        $this->info("Task reminder email pass completed; {$review} delivery record(s) require operator review.");

        return self::SUCCESS;
    }
}
