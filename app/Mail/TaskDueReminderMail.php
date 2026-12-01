<?php

namespace App\Mail;

use App\Models\Task;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class TaskDueReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Task $task, public ?string $preparedOn = null)
    {
    }

    public function build(): self
    {
        return $this->subject('SPS task deadline reminder: '.$this->task->title)
            ->view('mail.task-due-reminder');
    }
}
