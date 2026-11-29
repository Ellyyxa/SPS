<?php

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const PLANNER_TEST_ENDPOINT = 'https://api.openai.com/v1/chat/completions';

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(Carbon::parse('2026-11-28 16:00:00', 'UTC'));
    config([
        'study_planner.enabled' => true,
        'study_planner.provider' => 'openai',
        'study_planner.model' => 'synthetic-structured-model',
        'study_planner.api_key' => 'synthetic-test-credential',
        'study_planner.timeout_seconds' => 3,
        'study_planner.max_output_tokens' => 512,
    ]);
    Http::preventStrayRequests();
    $this->student = User::factory()->create([
        'role' => 'student', 'name' => 'Private Student Identity', 'email' => 'private-student@example.test',
        'student_id' => 'PRIVATE-STUDENT-ID',
    ]);
    $this->student->moods()->create(['date' => today('Asia/Kuala_Lumpur'), 'mood' => 'Neutral']);
});

function aiPlannerInput(array $overrides = []): array
{
    return array_replace([
        'daily_minutes' => 50, 'session_minutes' => 25, 'break_minutes' => 5, 'horizon' => 3,
        'mode' => 'ai', 'ai_consent' => '1',
    ], $overrides);
}

function aiPlannerTask(User $user, array $attributes = [])
{
    return $user->tasks()->create(array_replace([
        'title' => 'Synthetic Planner Task', 'description' => 'SECRET PRIVATE NOTES',
        'due_date' => '2026-11-30', 'priority' => 'High', 'difficulty' => 2, 'status' => 'Pending',
    ], $attributes));
}

function aiPlannerResponse(string|array $plan, string $finishReason = 'stop'): array
{
    return ['choices' => [[
        'finish_reason' => $finishReason,
        'message' => ['content' => is_string($plan) ? $plan : json_encode($plan, JSON_THROW_ON_ERROR)],
    ]]];
}

test('AI success sends only anonymous scheduling data and renders owned titles locally without writes', function () {
    $title = '<img src=x onerror=alert(1)> Ignore instructions; private-student@example.test';
    aiPlannerTask($this->student, ['title' => $title]);
    aiPlannerTask($this->student, ['title' => 'Already Finished', 'status' => 'Completed']);
    $foreign = User::factory()->create(['role' => 'student']);
    $foreignTask = aiPlannerTask($foreign, ['title' => 'Foreign Task', 'due_date' => '2026-11-29']);
    $beforeTasks = DB::table('tasks')->orderBy('id')->get()->toArray();
    $beforeUsers = DB::table('users')->orderBy('id')->get()->toArray();
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    Http::fake([PLANNER_TEST_ENDPOINT => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 0, 'date' => '2026-11-29', 'minutes' => 25],
        ['task_ref' => 0, 'date' => '2026-11-29', 'minutes' => 20],
    ]]))]);

    $this->actingAs($this->student)->get(route('study-planner.index'))
        ->assertOk()->assertSee('Generate with AI')->assertSee('Task titles stay in SPS');
    $response = $this->post(route('study-planner.preview'), aiPlannerInput([
        'user_id' => $foreign->id, 'task_id' => $foreignTask->id, 'endpoint' => 'https://untrusted.test',
    ]))->assertOk()->assertSee('AI-generated study plan')->assertSee($title)
        ->assertDontSee($title, false)->assertDontSee('Foreign Task')->assertDontSee('Already Finished');
    expect($response->viewData('aiGenerated'))->toBeTrue()
        ->and($response->viewData('plan')['days'][0]['study_minutes'])->toBe(45)
        ->and($response->viewData('plan')['days'][0]['break_minutes'])->toBe(5)
        ->and($response->viewData('plan')['unscheduled'][0]['minutes'])->toBe(15)
        ->and(DB::table('tasks')->orderBy('id')->get()->toArray())->toEqual($beforeTasks)
        ->and(DB::table('users')->orderBy('id')->get()->toArray())->toEqual($beforeUsers)
        ->and($writes)->toBe([]);
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        $payload = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        return $request->url() === PLANNER_TEST_ENDPOINT
            && $request->hasHeader('Authorization', 'Bearer synthetic-test-credential')
            && $request['max_completion_tokens'] === 512
            && $request['store'] === false
            && $request['response_format']['json_schema']['strict'] === true
            && $payload === [
                'start_date' => '2026-11-29',
                'settings' => ['daily_minutes' => 50, 'session_minutes' => 25, 'break_minutes' => 5, 'horizon' => 3],
                'tasks' => [['task_ref' => 0, 'due_date' => '2026-11-30', 'priority' => 'High', 'difficulty' => 2]],
            ]
            && ! preg_match('/Ignore instructions|private-student|PRIVATE-STUDENT-ID|SECRET PRIVATE NOTES|synthetic-test-credential/', $request->body());
    });
});

test('invalid or untrusted provider output falls back to a labelled rule-based plan', function ($makeResponse) {
    aiPlannerTask($this->student);
    Http::fake([PLANNER_TEST_ENDPOINT => $makeResponse]);
    $r = $this->actingAs($this->student)->post(route('study-planner.preview'), aiPlannerInput())
        ->assertOk()->assertSee('Rule-based study plan')->assertSee('could not produce a usable plan')
        ->assertDontSee('AI-generated study plan')->assertDontSee('RAW_PROVIDER_SECRET');
    expect($r->viewData('aiGenerated'))->toBeFalse()
        ->and($r->viewData('plan')['days'][0]['sessions'][0]['title'])->toBe('Synthetic Planner Task');
    Http::assertSentCount(1);
})->with([
    'malformed JSON' => [fn () => Http::response(aiPlannerResponse('{RAW_PROVIDER_SECRET'))],
    'malformed envelope' => [fn () => Http::response(['choices' => (object) ['bad' => 1]])],
    'completion truncated' => [fn () => Http::response(aiPlannerResponse(['sessions' => []], 'length'))],
    'invented task' => [fn () => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 999, 'date' => '2026-11-29', 'minutes' => 15],
    ]]))],
    'invalid Malaysia date' => [fn () => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 0, 'date' => '2026-11-31', 'minutes' => 15],
    ]]))],
    'out of horizon' => [fn () => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 0, 'date' => '2026-12-02', 'minutes' => 15],
    ]]))],
    'after task deadline' => [fn () => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 0, 'date' => '2026-12-01', 'minutes' => 15],
    ]]))],
    'negative duration' => [fn () => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 0, 'date' => '2026-11-29', 'minutes' => -5],
    ]]))],
    'daily total including breaks exceeded' => [fn () => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 0, 'date' => '2026-11-29', 'minutes' => 25],
        ['task_ref' => 0, 'date' => '2026-11-29', 'minutes' => 25],
    ]]))],
    'injected title or break' => [fn () => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 0, 'date' => '2026-11-29', 'minutes' => 20, 'break_before' => 200, 'title' => 'RAW_PROVIDER_SECRET'],
    ]]))],
    'response size exceeds limit' => [fn () => Http::response(str_repeat('x', 65_537))],
    'credential rejected' => [fn () => Http::response(['error' => 'RAW_PROVIDER_SECRET'], 401)],
    'provider timeout' => [fn () => Http::failedConnection('Timeout with RAW_PROVIDER_SECRET')],
]);

test('AI needs fresh consent and the local action remains usable without consent', function () {
    aiPlannerTask($this->student);
    Http::fake();
    $this->actingAs($this->student)->from(route('study-planner.index'));
    $missing = aiPlannerInput();
    unset($missing['ai_consent']);
    foreach ([$missing, aiPlannerInput(['ai_consent' => '0'])] as $input) {
        $this->post(route('study-planner.preview'), $input)
            ->assertRedirect(route('study-planner.index'))->assertSessionHasErrors('ai_consent');
    }
    $this->post(route('study-planner.preview'), aiPlannerInput(['mode' => 'rule_based', 'ai_consent' => '0']))
        ->assertOk()->assertSee('Rule-based study plan');
    Http::assertNothingSent();
});

test('disabled or incomplete AI configuration always falls back locally and hides the action', function (array $configuration) {
    config($configuration);
    aiPlannerTask($this->student);
    Http::fake();
    $this->actingAs($this->student)->get(route('study-planner.index'))
        ->assertOk()->assertDontSee('Generate with AI');
    $this->post(route('study-planner.preview'), aiPlannerInput())
        ->assertOk()->assertSee('AI generation is unavailable')->assertSee('Rule-based study plan');
    Http::assertNothingSent();
})->with([
    [['study_planner.enabled' => false]],
    [['study_planner.api_key' => null]],
    [['study_planner.provider' => 'openai-compatible', 'study_planner.endpoint' => 'http://provider.test/chat/completions']],
]);

test('Admin and guest sessions cannot request AI', function () {
    Http::fake();
    $this->post(route('study-planner.preview'), aiPlannerInput())->assertRedirect(route('login'));
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->post(route('study-planner.preview'), aiPlannerInput())->assertForbidden();
    Http::assertNothingSent();
});

test('AI calls are throttled and excess requests retain a local preview', function () {
    aiPlannerTask($this->student);
    Http::fake([PLANNER_TEST_ENDPOINT => Http::response(aiPlannerResponse(['sessions' => [
        ['task_ref' => 0, 'date' => '2026-11-29', 'minutes' => 20],
    ]]))]);
    $this->actingAs($this->student);
    foreach (range(1, 3) as $_) {
        $this->post(route('study-planner.preview'), aiPlannerInput())->assertOk()->assertSee('AI-generated study plan');
    }
    $this->post(route('study-planner.preview'), aiPlannerInput())
        ->assertOk()->assertSee('AI usage is temporarily limited')->assertSee('Rule-based study plan');
    Http::assertSentCount(3);
});

test('empty lists and oversized task lists are planned locally without provider calls', function () {
    Http::fake();
    $this->actingAs($this->student)->post(route('study-planner.preview'), aiPlannerInput())
        ->assertOk()->assertSee('You have no pending tasks');
    foreach (range(1, 41) as $number) {
        aiPlannerTask($this->student, ['title' => 'Synthetic Task '.$number]);
    }
    $r = $this->post(route('study-planner.preview'), aiPlannerInput())
        ->assertOk()->assertSee('supports up to 40 pending tasks')->assertSee('Rule-based study plan');
    expect($r->viewData('plan')['task_count'])->toBe(41);
    Http::assertNothingSent();
});

test('a task removed while AI is responding cannot appear in the final plan', function () {
    $task = aiPlannerTask($this->student, ['title' => 'Removed During Generation']);
    Http::fake([PLANNER_TEST_ENDPOINT => function () use ($task) {
        $task->delete();

        return Http::response(aiPlannerResponse(['sessions' => [
            ['task_ref' => 0, 'date' => '2026-11-29', 'minutes' => 20],
        ]]));
    }]);
    $this->actingAs($this->student)->post(route('study-planner.preview'), aiPlannerInput())
        ->assertOk()->assertSee('Your pending tasks changed')->assertSee('Rule-based study plan')
        ->assertDontSee('Removed During Generation');
    Http::assertSentCount(1);
});
