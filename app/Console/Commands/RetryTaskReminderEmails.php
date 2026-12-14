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
        if (config('demo_mode.enabled')) {
            $this->info('Demo Mode is enabled; reminder email retries are disabled.');

            return self::SUCCESS;
        }

        $emails->processDue();
        $review = TaskReminderEmailDelivery::whereIn('status', ['failed', 'uncertain'])->count();
        $this->info("Task reminder email pass completed; {$review} delivery record(s) require operator review.");

        return self::SUCCESS;
    }
}
