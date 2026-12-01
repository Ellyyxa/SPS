<?php

use App\Http\Controllers\TaskController;
use App\Models\Task;
use App\Models\User;
use App\Models\XpTransaction;
use App\Services\GamificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-14 12:00:00', 'Asia/Kuala_Lumpur'));
    $this->student = User::factory()->create(['role' => 'student']);
    $this->other = User::factory()->create(['role' => 'student']);
    $today = today('Asia/Kuala_Lumpur')->toDateString();
    $this->student->moods()->create(['date' => $today, 'mood' => 'Neutral']);
    $this->other->moods()->create(['date' => $today, 'mood' => 'Neutral']);
    $this->task = $this->student->tasks()->create([
        'title' => 'Original owned task', 'description' => 'Keep original description',
        'due_date' => '2026-11-21', 'priority' => 'Low', 'difficulty' => 1,
        'status' => 'Pending', 'priority_score' => 30,
    ]);
});

afterEach(function () { $this->travelBack(); });

function validTaskInput(array $changes = []): array
{
    return array_replace([
        'title' => 'Validated task', 'description' => 'Task details',
        'due_date' => '2026-11-17', 'priority' => 'High', 'difficulty' => '3',
    ], $changes);
}

test('valid creation saves the unchanged score formula and authenticated ownership', function () {
    $this->actingAs($this->student)->post(route('tasks.store'), validTaskInput([
        'user_id' => $this->other->id, 'status' => 'Completed', 'priority_score' => 9999,
    ]))->assertSessionHasNoErrors()->assertRedirect(route('tasks.index'));
    $task = Task::latest('id')->firstOrFail();
    expect($task->user_id)->toBe($this->student->id)
        ->and($task->title)->toBe('Validated task')->and($task->priority_score)->toBe(90)
        ->and($task->status)->toBe('Pending')->and(XpTransaction::count())->toBe(0);
});

test('valid updates atomically recalculate score without changing ownership status or XP', function () {
    $this->actingAs($this->student)->put(route('tasks.update', $this->task), validTaskInput([
        'due_date' => '2026-11-14', 'user_id' => $this->other->id, 'status' => 'Completed', 'priority_score' => -99,
    ]))->assertSessionHasNoErrors()->assertRedirect(route('tasks.index'));
    $task = $this->task->fresh();
    expect($task->title)->toBe('Validated task')->and($task->priority_score)->toBe(110)
        ->and($task->user_id)->toBe($this->student->id)->and($task->status)->toBe('Pending')
        ->and(XpTransaction::count())->toBe(0);
});

test('invalid task input cannot create or partially update tasks', function ($changes, $field) {
    $original = $this->task->fresh()->getAttributes();
    $this->actingAs($this->student)->post(route('tasks.store'), validTaskInput($changes))->assertSessionHasErrors($field);
    $this->put(route('tasks.update', $this->task), validTaskInput($changes))->assertSessionHasErrors($field);
    expect(Task::count())->toBe(1)->and($this->task->fresh()->getAttributes())->toBe($original)
        ->and(XpTransaction::count())->toBe(0);
})->with([
    [['title' => null], 'title'],
    [['title' => ['bad']], 'title'],
    [['title' => str_repeat('a', 256)], 'title'],
    [['title' => str_repeat('😀', 256)], 'title'],
    [['due_date' => null], 'due_date'],
    [['due_date' => 'not-a-date'], 'due_date'],
    [['due_date' => '2026-02-30'], 'due_date'],
    [['due_date' => '17/11/2026'], 'due_date'],
    [['due_date' => '2026-11-17 10:00:00'], 'due_date'],
    [['due_date' => '0999-12-31'], 'due_date'],
    [['priority' => 'Urgent'], 'priority'],
    [['priority' => null], 'priority'],
    [['priority' => ['High']], 'priority'],
    [['difficulty' => null], 'difficulty'],
    [['difficulty' => 0], 'difficulty'],
    [['difficulty' => 4], 'difficulty'],
    [['difficulty' => -1], 'difficulty'],
    [['difficulty' => '2.5'], 'difficulty'],
    [['difficulty' => 'Hard'], 'difficulty'],
    [['difficulty' => ['3']], 'difficulty'],
    [['description' => ['bad']], 'description'],
    [['description' => str_repeat('a', 65536)], 'description'],
    [['description' => str_repeat('😀', 16384)], 'description'],
]);

test('database-sized text and past dates remain valid', function ($description) {
    $this->actingAs($this->student)->post(route('tasks.store'), validTaskInput([
        'title' => str_repeat('😀', 255), 'description' => $description, 'due_date' => '2026-01-01',
    ]))->assertSessionHasNoErrors();
    expect(Task::latest('id')->first()->description)->toBe($description);
})->with([str_repeat('a', 65535), str_repeat('😀', 16383), null]);

test('omitted descriptions are nullable on creation and preserved on update', function () {
    $input = validTaskInput();
    unset($input['description']);
    $this->actingAs($this->student)->post(route('tasks.store'), $input)->assertSessionHasNoErrors();
    expect(Task::latest('id')->first()->description)->toBeNull();
    $this->put(route('tasks.update', $this->task), $input)->assertSessionHasNoErrors();
    expect($this->task->fresh()->description)->toBe('Keep original description');
    $this->put(route('tasks.update', $this->task), validTaskInput(['description' => '']))->assertSessionHasNoErrors();
    expect($this->task->fresh()->description)->toBeNull();
});

test('score calculation failure leaves no partial task data', function ($operation) {
    app()->instance(TaskController::class, new class extends TaskController {
        protected function calculatePriorityScore($task)
        {
            throw new RuntimeException('Simulated scoring failure');
        }
    });
    $original = $this->task->fresh()->getAttributes();
    $this->withoutExceptionHandling()->actingAs($this->student);
    expect(fn () => $operation === 'create'
        ? $this->post(route('tasks.store'), validTaskInput())
        : $this->put(route('tasks.update', $this->task), validTaskInput()))
        ->toThrow(RuntimeException::class, 'Simulated scoring failure');
    expect(Task::count())->toBe(1)->and($this->task->fresh()->getAttributes())->toBe($original);
})->with(['create', 'update']);

test('failure after a database write rolls the task and score back together', function ($operation) {
    $original = $this->task->fresh()->getAttributes();
    Event::listen('eloquent.'.($operation === 'create' ? 'created' : 'updated').': '.Task::class,
        function (Task $task) {
            // A score is already present in the same INSERT/UPDATE before this failure.
            expect($task->priority_score)->toBe(90);
            throw new RuntimeException('Simulated post-write failure');
        });
    $this->withoutExceptionHandling()->actingAs($this->student);
    expect(fn () => $operation === 'create'
        ? $this->post(route('tasks.store'), validTaskInput())
        : $this->put(route('tasks.update', $this->task), validTaskInput()))
        ->toThrow(RuntimeException::class, 'Simulated post-write failure');
    expect(Task::count())->toBe(1)->and($this->task->fresh()->getAttributes())->toBe($original);
})->with(['create', 'update']);

test('another student cannot view edit update delete or complete an owned task', function () {
    $original = $this->task->fresh()->getAttributes();
    $this->actingAs($this->other)->get(route('tasks.index'))->assertOk()->assertDontSee('Original owned task');
    $this->get(route('tasks.edit', $this->task))->assertForbidden();
    $this->put(route('tasks.update', $this->task), validTaskInput())->assertForbidden();
    $this->delete(route('tasks.destroy', $this->task))->assertForbidden();
    $this->patch(route('tasks.complete', $this->task))->assertForbidden();
    expect($this->task->fresh()->getAttributes())->toBe($original)->and(XpTransaction::count())->toBe(0);
});

test('guests cannot access task forms or mutations', function () {
    foreach (['tasks.index', 'tasks.create'] as $route) $this->get(route($route))->assertRedirect(route('login'));
    $this->get(route('tasks.edit', $this->task))->assertRedirect(route('login'));
    $this->post(route('tasks.store'), validTaskInput())->assertRedirect(route('login'));
    $this->put(route('tasks.update', $this->task), validTaskInput())->assertRedirect(route('login'));
    $this->delete(route('tasks.destroy', $this->task))->assertRedirect(route('login'));
    $this->patch(route('tasks.complete', $this->task))->assertRedirect(route('login'));
    expect(Task::count())->toBe(1)->and(XpTransaction::count())->toBe(0);
});

test('completion rewards remain idempotent with unchanged early-date semantics', function ($date, $xp, $bonus) {
    $this->task->update(['due_date' => $date]);
    $this->actingAs($this->student)->patch(route('tasks.complete', $this->task))->assertRedirect(route('tasks.index'));
    $this->patch(route('tasks.complete', $this->task))->assertRedirect(route('tasks.index'));
    expect($this->task->fresh()->status)->toBe('Completed')
        ->and($this->student->xpTransactions()->sum('xp_amount'))->toBe($xp)
        ->and($this->student->xpTransactions()->where('source_type', 'task_completion')->count())->toBe(1)
        ->and($this->student->xpTransactions()->where('source_type', 'task_early_bonus')->count())->toBe($bonus)
        ->and($this->student->gamificationProfile()->first()->total_xp)->toBe($xp)
        ->and($this->student->gamificationProfile()->first()->current_streak)->toBe(1);
    // Editing cannot reopen the task or create a second completion reward.
    $this->put(route('tasks.update', $this->task), validTaskInput(['status' => 'Pending']))->assertSessionHasNoErrors();
    $this->patch(route('tasks.complete', $this->task))->assertRedirect(route('tasks.index'));
    expect($this->task->fresh()->status)->toBe('Completed')
        ->and($this->student->xpTransactions()->sum('xp_amount'))->toBe($xp);
})->with([['2026-11-15', 45, 1], ['2026-11-14', 30, 0], ['2026-11-13', 30, 0]]);

test('gamification failure still rolls back completion status', function () {
    $service = Mockery::mock(GamificationService::class)->makePartial();
    $service->shouldReceive('award')->once()->andThrow(new RuntimeException('Reward failed'));
    app()->instance(GamificationService::class, $service);
    $this->withoutExceptionHandling()->actingAs($this->student);
    expect(fn () => $this->patch(route('tasks.complete', $this->task)))->toThrow(RuntimeException::class, 'Reward failed');
    expect($this->task->fresh()->status)->toBe('Pending')->and(XpTransaction::count())->toBe(0);
});

test('task forms show all validation errors and preserve legal old input', function () {
    $response = $this->actingAs($this->student)->from(route('tasks.create'))->followingRedirects()
        ->post(route('tasks.store'), validTaskInput(['title' => 'Keep this title', 'description' => 'Keep this note', 'priority' => 'Invalid', 'difficulty' => 9]))
        ->assertOk()->assertSee('Please check the task details.')->assertSee('Keep this title')->assertSee('Keep this note');
    $dom = new DOMDocument();
    @$dom->loadHTML($response->getContent());
    $xpath = new DOMXPath($dom);
    expect($xpath->query('//select[@name="priority"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('Invalid')
        ->and($xpath->query('//select[@name="difficulty"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('9');
});

test('malformed array input returns a usable error form rather than a rendering exception', function () {
    $this->actingAs($this->student)->from(route('tasks.edit', $this->task))->followingRedirects()
        ->put(route('tasks.update', $this->task), validTaskInput(['title' => ['bad'], 'description' => ['bad'], 'priority' => ['bad'], 'difficulty' => ['bad']]))
        ->assertOk()->assertSee('Please check the task details.');
    expect($this->task->fresh()->title)->toBe('Original owned task');
});
