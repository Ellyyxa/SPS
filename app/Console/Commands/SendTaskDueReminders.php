<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\Task;
use App\Models\TaskReminderEmailDelivery;
use App\Services\TaskReminderEmailService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SendTaskDueReminders extends Command
{
    protected $signature = 'sps:send-task-due-reminders';
    protected $description = 'Send private SPS reminders for pending student tasks due in three days.';

    public function handle(TaskReminderEmailService $emails): int
    {
        if (config('demo_mode.enabled')) {
            $this->info('Demo Mode is enabled; task reminders were not generated or delivered.');

            return self::SUCCESS;
        }

        $dueDate = Carbon::today('Asia/Kuala_Lumpur')->addDays(3)->toDateString();
        $created = 0;
        $failed = 0;

        Task::where('status', 'Pending')->whereDate('due_date', $dueDate)
            ->whereHas('user', fn ($query) => $query->where('role', 'student'))
            ->select('id')->chunkById(100, function ($tasks) use ($dueDate, &$created, &$failed) {
                foreach ($tasks as $task) {
                    try {
                        $created += DB::transaction(function () use ($task, $dueDate) {
                            $current = Task::with('user:id,role')->whereKey($task->id)->lockForUpdate()->first();
                            if (! $current || $current->status !== 'Pending' || $current->user?->role !== 'student' ||
                                Carbon::parse($current->due_date)->toDateString() !== $dueDate) {
                                return 0;
                            }
                            $notification = Notification::firstOrCreate(
                                ['deduplication_key' => 'task_due_3_days:'.$current->id],
                                [
                                    'admin_id' => null, 'user_id' => $current->user_id, 'task_id' => $current->id,
                                    'notification_type' => 'task_due_reminder',
                                    'title' => Str::limit('Task due in 3 days: '.$current->title, 255, '…'),
                                    'message' => sprintf('Your %s priority task "%s" is due on %s. Please plan time to complete it.', $current->priority, $current->title, Carbon::parse($current->due_date)->format('d M Y')),
                                    'is_read' => false,
                                ]
                            );
                            if (! $notification->wasRecentlyCreated) {
                                // Historical delivery outcome is unknown: never silently resend.
                                return 0;
                            }
                            TaskReminderEmailDelivery::create([
                                'notification_id' => $notification->id, 'due_date' => $dueDate,
                                'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(),
                            ]);
                            return 1;
                        }, 3);
                    } catch (\Throwable $exception) {
                        $failed++;
                        Log::error('SPS task reminder preparation failed.', [
                            'task_id' => $task->id, 'exception_type' => get_class($exception),
                        ]);
                    }
                }
            });

        // All preparation transactions have committed before any network delivery.
        $emails->processDue();
        $this->info("Created {$created} task due-date reminder(s) for {$dueDate}.");
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
