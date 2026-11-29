<?php

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(Carbon::parse('2026-11-28 02:00:00', 'UTC'));
    $this->student = User::factory()->create(['role' => 'student']);
    $this->student->moods()->create(['date' => today('Asia/Kuala_Lumpur'), 'mood' => 'Neutral']);
});

function studyPlannerInput(array $overrides = []): array
{
    return array_replace([
        'daily_minutes' => 50,
        'session_minutes' => 25,
        'break_minutes' => 5,
        'horizon' => 3,
        'mode' => 'rule_based',
    ], $overrides);
}

function studyPlannerTask(User $student, array $overrides = [])
{
    return $student->tasks()->create(array_replace([
        'title' => 'Local study task',
        'description' => 'Private task notes',
        'due_date' => '2026-11-29',
        'priority' => 'High',
        'difficulty' => 1,
        'status' => 'Pending',
    ], $overrides));
}

test('the student planner is available and labels AI generation as unavailable', function () {
    $this->actingAs($this->student)->get(route('study-planner.index'))
        ->assertOk()->assertSee('Smart Study Planner')->assertSee('Preview rule-based plan')
        ->assertSee('AI generation (unavailable)')->assertDontSee('Generate with AI')
        ->assertDontSee('fonts.bunny.net');
});

test('only owned pending tasks can enter the preview and planning performs no network or business writes', function () {
    Http::preventStrayRequests();
    Http::fake();
    $other = User::factory()->create(['role' => 'student']);
    $mine = studyPlannerTask($this->student, ['title' => '<script>Owned task</script>']);
    studyPlannerTask($this->student, ['title' => 'Completed task excluded', 'status' => 'Completed']);
    $foreign = studyPlannerTask($other, ['title' => 'Other student task excluded']);
    $before = DB::table('tasks')->orderBy('id')->get()->toArray();
    $usersBefore = DB::table('users')->orderBy('id')->get()->toArray();
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    $response = $this->actingAs($this->student)->post(route('study-planner.preview'), studyPlannerInput([
        'user_id' => $other->id, 'task_id' => $foreign->id,
    ]))->assertOk()
        ->assertSee('Rule-based study plan')->assertSee($mine->title)
        ->assertDontSee($mine->title, false)->assertDontSee('Private task notes')
        ->assertDontSee('Other student task excluded')->assertDontSee('Completed task excluded');
    expect($response->viewData('plan')['task_count'])->toBe(1)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and(DB::table('tasks')->orderBy('id')->get()->toArray())->toEqual($before)
        ->and(DB::table('users')->orderBy('id')->get()->toArray())->toEqual($usersBefore)
        ->and($writes)->toBe([]);
    Http::assertNothingSent();
});

test('the planner schedules across days within daily budgets and inserts breaks only between sessions', function () {
    studyPlannerTask($this->student, ['difficulty' => 3, 'due_date' => '2026-11-29']);
    $this->actingAs($this->student);
    $preview = fn () => $this->post(route('study-planner.preview'), studyPlannerInput())->assertOk()->viewData('plan');
    $plan = $preview();
    expect($preview())->toEqual($plan)
        ->and(array_column($plan['days'], 'study_minutes'))->toBe([45, 45, 0])
        ->and(array_column($plan['days'], 'break_minutes'))->toBe([5, 5, 0])
        ->and(array_column($plan['days'][0]['sessions'], 'minutes'))->toBe([25, 20])
        ->and(array_column($plan['days'][0]['sessions'], 'break_before'))->toBe([0, 5])
        ->and($plan['unscheduled'])->toBe([]);
    foreach ($plan['days'] as $day) {
        expect($day['study_minutes'] + $day['break_minutes'])->toBeLessThanOrEqual(50);
    }
});

test('deadlines, priority and difficulty determine order, and unfinished work stays visible', function () {
    studyPlannerTask($this->student, ['title' => 'Urgent low priority', 'due_date' => '2026-11-28', 'priority' => 'Low']);
    studyPlannerTask($this->student, ['title' => 'Medium priority', 'priority' => 'Medium']);
    studyPlannerTask($this->student, ['title' => 'Easy high priority', 'difficulty' => 1]);
    studyPlannerTask($this->student, ['title' => 'Hard high priority', 'difficulty' => 3]);
    $response = $this->actingAs($this->student)->post(route('study-planner.preview'), studyPlannerInput([
        'daily_minutes' => 15, 'session_minutes' => 25,
    ]))->assertOk()->assertSee('Study time that did not fit');
    $plan = $response->viewData('plan');
    expect($plan['days'][0]['sessions'][0]['title'])->toBe('Urgent low priority')
        ->and($plan['days'][1]['sessions'][0]['title'])->toBe('Hard high priority')
        ->and($plan['days'][2]['sessions'])->toBe([])
        ->and(array_column($plan['unscheduled'], 'title'))->toBe([
            'Urgent low priority', 'Hard high priority', 'Easy high priority', 'Medium priority',
        ])
        ->and($plan['unscheduled'][0]['minutes'])->toBe(15)
        ->and($plan['unscheduled'][0]['before_deadline'])->toBeTrue();
});

test('Kuala Lumpur midnight determines overdue status and the seven-day horizon', function () {
    studyPlannerTask($this->student, ['title' => 'Cross-midnight task', 'due_date' => '2026-11-28']);
    $this->actingAs($this->student);
    $preview = fn () => $this->post(route('study-planner.preview'), studyPlannerInput(['horizon' => 7]))
        ->assertOk()->viewData('plan');

    $this->travelTo(Carbon::parse('2026-11-28 15:59:59', 'UTC'));
    expect($preview()['overdue'])->toBe([]);
    $this->travelTo(Carbon::parse('2026-11-28 16:00:00', 'UTC'));
    $this->student->moods()->create(['date' => today('Asia/Kuala_Lumpur'), 'mood' => 'Neutral']);
    $plan = $preview();
    expect($plan['days'])->toHaveCount(7)
        ->and($plan['days'][0]['date']->toDateString())->toBe('2026-11-29')
        ->and($plan['days'][6]['date']->toDateString())->toBe('2026-12-05')
        ->and($plan['overdue'])->toBe([['title' => 'Cross-midnight task', 'due_date' => '2026-11-28']])
        ->and($plan['days'][0]['sessions'][0]['title'])->toBe('Cross-midnight task');
});

test('an empty pending list displays the empty state', function () {
    $this->actingAs($this->student)->post(route('study-planner.preview'), studyPlannerInput())
        ->assertOk()->assertSee('You have no pending tasks to schedule.');
});

test('invalid settings and an unknown mode are rejected before generating a preview', function () {
    $this->actingAs($this->student)->from(route('study-planner.index'))
        ->post(route('study-planner.preview'), studyPlannerInput([
            'daily_minutes' => ['15'], 'session_minutes' => 121, 'break_minutes' => -1,
            'horizon' => 4, 'mode' => 'unknown',
        ]))->assertRedirect(route('study-planner.index'))
        ->assertSessionHasErrors(['daily_minutes', 'session_minutes', 'break_minutes', 'horizon', 'mode']);
    $this->get(route('study-planner.index'))->assertOk();
});

test('guests, admins and pending students cannot use the planner', function () {
    $index = route('study-planner.index');
    $preview = route('study-planner.preview');
    $this->get($index)->assertRedirect(route('login'));
    $this->post($preview, studyPlannerInput())->assertRedirect(route('login'));

    foreach ([['role' => 'admin'], ['role' => 'student', 'account_status' => User::ACCOUNT_PENDING]] as $account) {
        $this->actingAs(User::factory()->create($account));
        $this->get($index)->assertForbidden();
        $this->post($preview, studyPlannerInput())->assertForbidden();
    }
});
