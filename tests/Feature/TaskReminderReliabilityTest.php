<?php

use App\Models\Notification;
use App\Jobs\DeliverTaskReminderEmail;
use App\Models\TaskReminderEmailDelivery;
use App\Models\User;
use App\Models\XpTransaction;
use App\Services\TaskReminderEmailService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

class ReminderTestTransport implements TransportInterface
{
    public int $calls = 0;

    public function __construct(public TransportInterface $transport, public Closure $beforeSend) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        ($this->beforeSend)($message, $envelope, ++$this->calls);
        return $this->transport->send($message, $envelope);
    }

    public function __toString(): string { return 'sps-test-array-transport'; }
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-14 08:00:00', 'Asia/Kuala_Lumpur'));
    // Real transport confirmation, but entirely in memory: no SMTP/network.
    config(['mail.default' => 'array']);
    Mail::purge();
    $this->transport = Mail::mailer()->getSymfonyTransport();
    $this->student = User::factory()->create(['role' => 'student']);
    $this->task = $this->student->tasks()->create([
        'title' => 'Reminder owned task', 'due_date' => '2026-11-17',
        'status' => 'Pending', 'priority' => 'High', 'difficulty' => 2,
    ]);
});

afterEach(function () { $this->travelBack(); });

function prepareReminderWithoutMail($test): TaskReminderEmailDelivery
{
    $service = Mockery::mock(TaskReminderEmailService::class);
    $service->shouldReceive('processDue')->once();
    app()->instance(TaskReminderEmailService::class, $service);
    $test->artisan('sps:send-task-due-reminders')->assertSuccessful();
    app()->forgetInstance(TaskReminderEmailService::class);
    return TaskReminderEmailDelivery::sole();
}

test('task reminder creation and confirmed transport are independently idempotent', function () {
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $notification = Notification::sole();
    $delivery = TaskReminderEmailDelivery::sole();
    expect($delivery->status)->toBe('accepted')->and($delivery->transport_accepted_at)->not->toBeNull()
        ->and($delivery->attempts)->toBe(1)->and($notification->user_id)->toBe($this->student->id)
        ->and((bool) $notification->is_read)->toBeFalse()->and($notification->broadcast_id)->toBeNull();
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect(Notification::count())->toBe(1)->and(TaskReminderEmailDelivery::count())->toBe(1)
        ->and($this->transport->messages())->toHaveCount(1);
});

test('database queue worker delivers a reminder once without external mail', function () {
    config(['queue.default' => 'database']);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $this->assertDatabaseCount('jobs', 1);
    expect(TaskReminderEmailDelivery::sole()->status)->toBe('pending')
        ->and($this->transport->messages())->toHaveCount(0);

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--timeout' => 60])
        ->assertSuccessful();

    $this->assertDatabaseCount('jobs', 0);
    expect(TaskReminderEmailDelivery::sole()->status)->toBe('accepted')
        ->and($this->transport->messages())->toHaveCount(1);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    $this->assertDatabaseCount('jobs', 0);
    expect(Notification::count())->toBe(1)->and($this->transport->messages())->toHaveCount(1);
});

test('temporary transport failure is retried after backoff without another notification', function () {
    $wrapper = new ReminderTestTransport($this->transport, function ($message, $envelope, $attempt) {
        if ($attempt === 1) throw new TransportException('Simulated connection failure');
    });
    Mail::mailer()->setSymfonyTransport($wrapper);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $delivery = TaskReminderEmailDelivery::sole();
    expect($delivery->status)->toBe('retry')->and($delivery->transport_accepted_at)->toBeNull()
        ->and($delivery->failure_code)->toBe('transport_exception')
        ->and($delivery->next_attempt_at->format('H:i'))->toBe('08:05');
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($wrapper->calls)->toBe(1);
    $this->travel(5)->minutes();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($delivery->fresh()->status)->toBe('accepted')->and($delivery->fresh()->attempts)->toBe(2)
        ->and(Notification::count())->toBe(1)->and($this->transport->messages())->toHaveCount(1);
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($wrapper->calls)->toBe(2);
});

test('retry attempts are bounded with five and thirty minute delays', function () {
    $wrapper = new ReminderTestTransport($this->transport, fn () => throw new TransportException('Simulated failure'));
    Mail::mailer()->setSymfonyTransport($wrapper);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $delivery = TaskReminderEmailDelivery::sole();
    $this->travel(5)->minutes();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($delivery->fresh()->next_attempt_at->format('H:i'))->toBe('08:35');
    $this->travel(29)->minutes();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($wrapper->calls)->toBe(2);
    $this->travel(1)->minutes();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($delivery->fresh()->status)->toBe('failed')->and($delivery->fresh()->attempts)->toBe(3)
        ->and($delivery->fresh()->next_attempt_at)->toBeNull();
    $this->travel(1)->days();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($wrapper->calls)->toBe(3)->and(Notification::count())->toBe(1);
});

test('a second worker cannot claim a delivery while transport is active and no lock transaction spans send', function () {
    $delivery = prepareReminderWithoutMail($this);
    $baseline = DB::transactionLevel(); // RefreshDatabase owns an outer test transaction.
    $wrapper = new ReminderTestTransport($this->transport, function () use ($delivery, $baseline) {
        expect(DB::transactionLevel())->toBe($baseline)->and($delivery->fresh()->status)->toBe('sending');
        app(TaskReminderEmailService::class)->deliver($delivery->id);
    });
    Mail::mailer()->setSymfonyTransport($wrapper);
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($wrapper->calls)->toBe(1)->and($delivery->fresh()->attempts)->toBe(1)
        ->and($delivery->fresh()->status)->toBe('accepted');
});

test('stale in-flight claims require review instead of automatic resend', function () {
    $delivery = prepareReminderWithoutMail($this);
    $delivery->update(['status' => 'sending', 'attempts' => 1, 'claim_token' => 'old-worker', 'claimed_at' => now()->subMinutes(16)]);
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($delivery->fresh()->status)->toBe('uncertain')
        ->and($delivery->fresh()->failure_code)->toBe('stale_claim_requires_review')
        ->and($this->transport->messages())->toHaveCount(0);
});

test('acceptance followed by DB finalization failure never triggers an automatic duplicate', function () {
    $delivery = prepareReminderWithoutMail($this);
    $fired = false;
    DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$fired) {
        if (! $fired && str_starts_with(strtolower($sql), 'update') && in_array('accepted', $bindings, true)) {
            $fired = true;
            throw new RuntimeException('Simulated finalization interruption');
        }
    });
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    $this->travel(20)->minutes();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($this->transport->messages())->toHaveCount(1)->and($delivery->fresh()->attempts)->toBe(1);
    expect($delivery->fresh()->status)->toBe('uncertain');
});

test('long notification titles fit the column and full task titles remain identifiable', function () {
    $title = str_repeat('😀', 255);
    $this->task->update(['title' => $title]);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $notification = Notification::sole();
    expect(mb_strlen($notification->title))->toBeLessThanOrEqual(255)
        ->and($notification->message)->toContain($title)
        ->and($this->task->fresh()->title)->toBe($title)
        ->and(TaskReminderEmailDelivery::sole()->status)->toBe('accepted');
});

test('unusable recipient addresses never reach the transport', function ($email) {
    $this->student->update(['email' => $email]);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    expect(Notification::count())->toBe(1)
        ->and(TaskReminderEmailDelivery::sole()->status)->toBe('cancelled')
        ->and(TaskReminderEmailDelivery::sole()->failure_code)->toBe('invalid_recipient')
        ->and($this->transport->messages())->toHaveCount(0);
})->with(['', 'not-an-email', 'bad@example.test'."\n".'Bcc:other@example.test']);

test('one transport failure does not stop other students reminders', function () {
    $other = User::factory()->create(['role' => 'student']);
    $other->tasks()->create(['title' => 'Other task', 'due_date' => '2026-11-17', 'priority' => 'Low', 'difficulty' => 1]);
    Mail::mailer()->setSymfonyTransport(new ReminderTestTransport($this->transport, function ($message, $envelope, $attempt) {
        if ($attempt === 1) throw new TransportException('Simulated first-recipient failure');
    }));
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    expect(Notification::count())->toBe(2)->and(TaskReminderEmailDelivery::where('status', 'retry')->count())->toBe(1)
        ->and(TaskReminderEmailDelivery::where('status', 'accepted')->count())->toBe(1)
        ->and($this->transport->messages())->toHaveCount(1);
});

test('historical notification rows are neither enrolled nor rewritten', function () {
    $old = Notification::create([
        'user_id' => $this->student->id, 'task_id' => $this->task->id, 'admin_id' => null,
        'notification_type' => 'task_due_reminder', 'deduplication_key' => 'task_due_3_days:'.$this->task->id,
        'title' => 'Historical title', 'message' => 'Historical message', 'is_read' => true,
    ]);
    $original = $old->fresh()->getAttributes();
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    expect($old->fresh()->getAttributes())->toBe($original)
        ->and(TaskReminderEmailDelivery::count())->toBe(0)->and($this->transport->messages())->toHaveCount(0);
});

test('notification and delivery preparation roll back together', function () {
    Event::listen('eloquent.creating: '.TaskReminderEmailDelivery::class, fn () => throw new RuntimeException('Simulated preparation failure'));
    $this->artisan('sps:send-task-due-reminders')->assertFailed();
    expect(Notification::count())->toBe(0)->and(TaskReminderEmailDelivery::count())->toBe(0)
        ->and($this->transport->messages())->toHaveCount(0);
});

test('retry rechecks task state ownership date and student role', function ($change, $reason) {
    $delivery = prepareReminderWithoutMail($this);
    match ($change) {
        'completed' => $this->task->update(['status' => 'Completed']),
        'rescheduled' => $this->task->update(['due_date' => '2026-11-18']),
        'role' => $this->student->update(['role' => 'admin']),
        'owner' => $this->task->update(['user_id' => User::factory()->create(['role' => 'student'])->id]),
        'expired' => $this->travel(3)->days(),
    };
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect($delivery->fresh()->status)->toBe('cancelled')->and($delivery->fresh()->failure_code)->toBe($reason)
        ->and($this->transport->messages())->toHaveCount(0);
})->with([
    ['completed', 'task_not_pending'], ['rescheduled', 'due_date_changed'],
    ['role', 'ineligible_owner'], ['owner', 'ineligible_owner'], ['expired', 'deadline_reached'],
]);

test('null transport result requires review and is not recorded as accepted', function () {
    Event::listen(\Illuminate\Mail\Events\MessageSending::class, fn () => false);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect(TaskReminderEmailDelivery::sole()->status)->toBe('uncertain')
        ->and(TaskReminderEmailDelivery::sole()->transport_accepted_at)->toBeNull()
        ->and($this->transport->messages())->toHaveCount(0);
});

test('only the owner sees a task reminder and other students cannot mark it read', function () {
    $other = User::factory()->create(['role' => 'student']);
    $today = today('Asia/Kuala_Lumpur')->toDateString();
    $this->student->moods()->create(['date' => $today, 'mood' => 'Neutral']);
    $other->moods()->create(['date' => $today, 'mood' => 'Neutral']);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $notification = Notification::sole();
    $this->actingAs($other)->get(route('notifications.index'))->assertDontSee('Reminder owned task');
    expect((bool) $notification->fresh()->is_read)->toBeFalse();
    $this->actingAs($this->student)->get(route('notifications.index'))->assertSee('Reminder owned task');
    expect((bool) $notification->fresh()->is_read)->toBeTrue();
    $this->actingAs($other)->get(route('admin.notifications.index'))->assertForbidden();
    $this->post('/sps:retry-task-reminder-emails')->assertNotFound();
});

test('schedules are preserved with a separate bounded retry pass', function () {
    app(Kernel::class)->all();
    $events = collect(app(Schedule::class)->events());
    foreach (['sps:send-task-due-reminders' => '0 8 * * *', 'sps:send-evening-emotion-reminders' => '30 20 * * *', 'sps:retry-task-reminder-emails' => '*/5 * * * *'] as $command => $expression) {
        $event = $events->first(fn ($event) => str_contains($event->command ?? '', $command));
        expect($event)->not->toBeNull()->and($event->expression)->toBe($expression)
            ->and($event->timezone)->toBe('Asia/Kuala_Lumpur');
    }
    expect(XpTransaction::count())->toBe(0);
});

test('email work is queued independently and a worker must still obtain the claim', function () {
    Queue::fake([DeliverTaskReminderEmail::class]);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $delivery = TaskReminderEmailDelivery::sole();
    Queue::assertPushed(DeliverTaskReminderEmail::class, fn ($job) => $job->deliveryId === $delivery->id && $job->tries === 1);
    expect($delivery->status)->toBe('pending')->and($this->transport->messages())->toHaveCount(0);
    $job = new DeliverTaskReminderEmail($delivery->id);
    $job->handle(app(TaskReminderEmailService::class));
    $job->handle(app(TaskReminderEmailService::class));
    expect($delivery->fresh()->status)->toBe('accepted')->and($this->transport->messages())->toHaveCount(1);
});

test('unexpected send exceptions are held for review rather than blind retries', function () {
    Mail::mailer()->setSymfonyTransport(new ReminderTestTransport($this->transport, fn () => throw new RuntimeException('Unexpected failure')));
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    $this->travel(1)->hours();
    $this->artisan('sps:retry-task-reminder-emails')->assertSuccessful();
    expect(TaskReminderEmailDelivery::sole()->status)->toBe('uncertain')
        ->and(TaskReminderEmailDelivery::sole()->attempts)->toBe(1)
        ->and(TaskReminderEmailDelivery::sole()->next_attempt_at)->toBeNull();
});

test('initial reminder eligibility excludes completed tasks admins and other due dates', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $admin->tasks()->create(['title' => 'Admin task', 'due_date' => '2026-11-17', 'priority' => 'Low', 'difficulty' => 1]);
    $this->student->tasks()->create(['title' => 'Completed task', 'due_date' => '2026-11-17', 'priority' => 'Low', 'difficulty' => 1, 'status' => 'Completed']);
    $this->student->tasks()->create(['title' => 'Different date', 'due_date' => '2026-11-16', 'priority' => 'Low', 'difficulty' => 1]);
    $this->artisan('sps:send-task-due-reminders')->assertSuccessful();
    expect(Notification::sole()->task_id)->toBe($this->task->id)
        ->and(TaskReminderEmailDelivery::count())->toBe(1)->and($this->transport->messages())->toHaveCount(1);
});
