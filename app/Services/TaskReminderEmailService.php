<?php

namespace App\Services;

use App\Jobs\DeliverTaskReminderEmail;
use App\Mail\TaskDueReminderMail;
use App\Models\TaskReminderEmailDelivery;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class TaskReminderEmailService
{
    public const MAX_ATTEMPTS = 3;
    public const CLAIM_REVIEW_MINUTES = 15;
    private const BACKOFF_MINUTES = [1 => 5, 2 => 30];

    public function processDue(): void
    {
        if (config('demo_mode.enabled')) {
            return;
        }

        // A timeout is not proof of failed delivery. Never automatically reclaim it.
        TaskReminderEmailDelivery::where('status', 'sending')
            ->where('claimed_at', '<=', now()->subMinutes(self::CLAIM_REVIEW_MINUTES))
            ->update(['status' => 'uncertain', 'failure_code' => 'stale_claim_requires_review', 'next_attempt_at' => null]);

        TaskReminderEmailDelivery::whereIn('status', ['pending', 'retry'])
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('next_attempt_at', '<=', now())->select('id')
            ->chunkById(100, function ($deliveries) {
                foreach ($deliveries as $delivery) {
                    try {
                        // With a database queue, network delivery happens in a worker.
                        // Duplicate queued jobs are harmless: deliver() must claim first.
                        DeliverTaskReminderEmail::dispatch($delivery->id);
                    } catch (\Throwable $exception) {
                        // Includes DB finalization failures after transport acceptance.
                        // Leave the claim in place for review instead of risking a resend.
                        Log::error('SPS task reminder email requires review.', [
                            'delivery_id' => $delivery->id, 'exception_type' => get_class($exception),
                        ]);
                    }
                }
            });
    }

    public function deliver(int $id): void
    {
        if (config('demo_mode.enabled')) {
            return;
        }

        $token = (string) Str::uuid();
        // Atomic compare-and-set: no transaction/row lock survives this statement.
        $claimed = TaskReminderEmailDelivery::whereKey($id)
            ->whereIn('status', ['pending', 'retry'])
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('next_attempt_at', '<=', now())
            ->update([
                'status' => 'sending', 'claim_token' => $token, 'claimed_at' => now(),
                'attempts' => DB::raw('attempts + 1'), 'next_attempt_at' => null,
            ]);
        if (! $claimed) {
            return;
        }

        $delivery = TaskReminderEmailDelivery::with(['notification.user', 'notification.task'])
            ->whereKey($id)->first();
        if (! $delivery) {
            return;
        }
        $notification = $delivery->notification;
        $user = $notification?->user;
        $task = $notification?->task;
        $failure = null;
        if (! $notification || $notification->notification_type !== 'task_due_reminder' || $notification->broadcast_id !== null) {
            $failure = 'invalid_notification';
        } elseif (! $user || $user->role !== 'student' || ! $task || $task->user_id !== $user->id) {
            $failure = 'ineligible_owner';
        } elseif ($task->status !== 'Pending') {
            $failure = 'task_not_pending';
        } elseif (Carbon::parse($task->due_date)->toDateString() !== $delivery->due_date->toDateString()) {
            $failure = 'due_date_changed';
        } elseif (Carbon::today('Asia/Kuala_Lumpur')->gte($delivery->due_date)) {
            $failure = 'deadline_reached';
        } elseif (! is_string($user->email) || ! filter_var(trim($user->email), FILTER_VALIDATE_EMAIL)) {
            $failure = 'invalid_recipient';
        }
        if ($failure) {
            $this->claim($id, $token)->update([
                'status' => 'cancelled', 'failure_code' => $failure, 'claim_token' => null,
            ]);
            return;
        }

        // The task owner is fixed by the privacy checks above; the template uses this
        // same user without another lookup that could switch recipients mid-send.
        $task->setRelation('user', $user);
        try {
            $sent = Mail::to(trim($user->email))->send(new TaskDueReminderMail(
                $task, $notification->created_at->toDateString()
            ));
        } catch (\Throwable $exception) {
            $exhausted = $delivery->attempts >= self::MAX_ATTEMPTS;
            $retryable = $exception instanceof TransportExceptionInterface;
            // Only an actively held claim may become retryable. A timed-out claim
            // stays uncertain even if its original worker eventually throws.
            $this->claim($id, $token)->where('status', 'sending')->update([
                'status' => ! $retryable ? 'uncertain' : ($exhausted ? 'failed' : 'retry'),
                'failure_code' => $retryable ? 'transport_exception' : 'unexpected_send_exception', 'claim_token' => null,
                'next_attempt_at' => ! $retryable || $exhausted ? null : now()->addMinutes(self::BACKOFF_MINUTES[$delivery->attempts]),
            ]);
            Log::warning('SPS task reminder email transport failed.', [
                'delivery_id' => $id, 'attempt' => $delivery->attempts,
                'exception_type' => get_class($exception),
            ]);
            return;
        }

        // Null can mean a cancelled MessageSending event, not transport success.
        // Mail fakes also return null; transport-state tests use the array mailer.
        $this->claim($id, $token)->update([
            'status' => $sent === null ? 'uncertain' : 'accepted',
            'transport_accepted_at' => $sent === null ? null : now(),
            'failure_code' => $sent === null ? 'transport_not_confirmed' : null,
            'claim_token' => null, 'next_attempt_at' => null,
        ]);
    }

    private function claim(int $id, string $token)
    {
        return TaskReminderEmailDelivery::whereKey($id)->where('claim_token', $token)
            ->whereIn('status', ['sending', 'uncertain']);
    }
}
