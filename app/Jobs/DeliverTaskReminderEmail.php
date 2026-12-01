<?php

namespace App\Jobs;

use App\Services\TaskReminderEmailService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeliverTaskReminderEmail implements ShouldQueue
{
    use Queueable;

    // Delivery rows own retry timing. A queue timeout must never cause a blind resend.
    public int $tries = 1;
    public int $timeout = 60;
    public bool $failOnTimeout = true;

    public function __construct(public int $deliveryId) {}

    public function handle(TaskReminderEmailService $emails): void
    {
        $emails->deliver($this->deliveryId);
    }
}
