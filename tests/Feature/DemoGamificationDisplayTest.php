<?php

use App\Models\Task;
use App\Models\User;
use App\Services\GamificationService;
use App\Services\SyntheticDemoDatasetGenerator;
beforeEach(function () {
    $this->withoutVite();
    config(['demo_mode.enabled' => false]);
});

/** @return array{User, list<User>, array<string, mixed>} */
function createSpsDisplayXpDatasetForFeatureTest(): array
{
    $admin = User::factory()->create([
        'name' => 'Synthetic Demo Admin',
        'email' => 'admin@institution.invalid',
        'role' => 'admin',
        'account_status' => User::ACCOUNT_ACTIVE,
        'email_verified_at' => now(),
    ]);
    $students = [];

    foreach (config('demo_mode.student_ids') as $index => $studentId) {
        $students[] = User::factory()->create([
            'name' => 'Synthetic Demo Student '.($index + 1),
            'email' => strtolower($studentId).'@example.com',
            'student_id' => $studentId,
            'role' => 'student',
            'account_status' => User::ACCOUNT_ACTIVE,
            'email_verified_at' => now(),
            'programme' => $index % 2 === 0 ? 'SVM' : 'DVM',
            'course' => ['BAK', 'KPD', 'BPM', 'OPP', 'KMK'][$index],
            'semester' => (string) (($index % 4) + 1),
        ]);
    }

    config(['demo_mode.enabled' => true]);
    $dataset = app(SyntheticDemoDatasetGenerator::class)->apply();

    return [$admin, $students, $dataset];
}

test('demo progress uses only active dataset-owned completed tasks and labels both student surfaces', function () {
    [, $students] = createSpsDisplayXpDatasetForFeatureTest();
    $student = $students[0];
    $service = app(GamificationService::class);

    foreach ($students as $demoStudent) {
        $progress = $service->progress($demoStudent);
        expect($progress['profile']->total_xp)->toBe(840)
            ->and($progress['level']['number'])->toBe(2)
            ->and($progress['percent'])->toBe(34.0)
            ->and($progress['simulated'])->toBeTrue();
    }

    $this->actingAs($student)->post(route('moods.store'), ['mood' => 'Happy'])
        ->assertRedirect(route('dashboard'));
    $dashboard = $this->actingAs($student)->get(route('dashboard'))->assertOk()
        ->assertSee('Simulated Demo XP')
        ->assertSee('Display-only estimate from completed synthetic tasks. No XP is stored.');
    $penguin = $this->get(route('penguin'))->assertOk()
        ->assertSee('Simulated Demo XP')
        ->assertSee('Demo XP is a display-only estimate from completed synthetic tasks. It is not stored as earned XP, and streaks and achievements remain untracked.');

    expect($dashboard->viewData('gamificationProfile')->total_xp)->toBe($penguin->viewData('profile')->total_xp)
        ->and($dashboard->viewData('gamificationLevel'))->toBe($penguin->viewData('level'))
        ->and($dashboard->viewData('penguinImage'))->toBe($penguin->viewData('penguinImage'));

    $student->tasks()->create([
        'title' => 'Unowned completed task',
        'due_date' => '2026-11-30',
        'priority' => 'High',
        'status' => 'Completed',
        'difficulty' => 3,
        'priority_score' => 90,
        'synthetic_dataset_id' => null,
    ]);

    expect($service->progress($student)['profile']->total_xp)->toBe(840);
    $this->assertDatabaseCount('gamification_profiles', 0);
    $this->assertDatabaseCount('xp_transactions', 0);
    $this->assertDatabaseCount('gamification_streak_days', 0);
    $this->assertDatabaseCount('user_achievements', 0);
});

test('demo XP recalculates after completion repetition, status reversal, and task deletion', function () {
    [, $students] = createSpsDisplayXpDatasetForFeatureTest();
    $student = $students[0];
    $service = app(GamificationService::class);

    expect($service->progress($student)['profile']->total_xp)->toBe(840);
    $this->actingAs($student)->post(route('moods.store'), ['mood' => 'Happy'])
        ->assertRedirect(route('dashboard'));

    $pending = Task::where('user_id', $student->id)->where('status', 'Pending')->firstOrFail();
    $this->patch(route('tasks.complete', $pending))->assertRedirect(route('tasks.index'));
    expect($service->progress($student)['profile']->total_xp)->toBe(870);

    $this->patch(route('tasks.complete', $pending))->assertRedirect(route('tasks.index'));
    expect($service->progress($student)['profile']->total_xp)->toBe(870);

    $pending->refresh()->update(['status' => 'Pending']);
    expect($service->progress($student)['profile']->total_xp)->toBe(840);

    $completed = Task::where('user_id', $student->id)->where('status', 'Completed')->firstOrFail();
    $this->delete(route('tasks.destroy', $completed))->assertRedirect(route('tasks.index'));
    expect($service->progress($student)['profile']->total_xp)->toBe(810);

    $this->assertDatabaseCount('gamification_profiles', 0);
    $this->assertDatabaseCount('xp_transactions', 0);
    $this->assertDatabaseCount('gamification_streak_days', 0);
    $this->assertDatabaseCount('user_achievements', 0);
});

test('only the exact allowlist gets simulated XP and dataset cleanup removes the display value', function () {
    [, $students, $dataset] = createSpsDisplayXpDatasetForFeatureTest();
    $service = app(GamificationService::class);
    $extraStudent = User::factory()->create([
        'role' => 'student',
        'student_id' => 'OUTSIDE-DEMO-ALLOWLIST',
        'account_status' => User::ACCOUNT_ACTIVE,
        'email_verified_at' => now(),
    ]);

    $outsideProgress = $service->progress($extraStudent);
    expect($outsideProgress['profile']->total_xp)->toBe(0)
        ->and($outsideProgress['simulated'])->toBeFalse();
    $extraStudent->delete();

    $student = $students[0];
    expect($service->progress($student)['profile']->total_xp)->toBe(840);
    $cleanup = app(SyntheticDemoDatasetGenerator::class)->cleanup($dataset['dataset_id']);
    expect($cleanup['status'])->toBe('cleaned');

    $afterCleanup = $service->progress($student);
    expect($afterCleanup['profile']->total_xp)->toBe(0)
        ->and($afterCleanup['simulated'])->toBeFalse();
    $this->assertDatabaseCount('gamification_profiles', 0);
    $this->assertDatabaseCount('xp_transactions', 0);
    $this->assertDatabaseCount('gamification_streak_days', 0);
    $this->assertDatabaseCount('user_achievements', 0);
});

test('normal mode continues to use persisted XP and established level thresholds', function () {
    $student = User::factory()->create([
        'role' => 'student',
        'account_status' => User::ACCOUNT_ACTIVE,
        'email_verified_at' => now(),
    ]);
    $student->moods()->create(['date' => today('Asia/Kuala_Lumpur')->toDateString(), 'mood' => 'Neutral']);

    expect(app(GamificationService::class)->award(
        $student, 520, 'Test task completion', 'task_completion', 1, 'demo-display-normal-mode-test'
    ))->toBeTrue();

    $dashboard = $this->actingAs($student)->get(route('dashboard'))->assertOk()
        ->assertSee('520 XP')->assertDontSee('Simulated Demo XP');
    $penguin = $this->get(route('penguin'))->assertOk()
        ->assertSee('520 Total XP')->assertDontSee('Simulated Demo XP');
    expect($dashboard->viewData('gamificationLevel')['number'])->toBe(2)
        ->and($penguin->viewData('level')['number'])->toBe(2)
        ->and(app(GamificationService::class)->levelFor(499)['number'])->toBe(1)
        ->and(app(GamificationService::class)->levelFor(500)['number'])->toBe(2)
        ->and(app(GamificationService::class)->levelFor(1500)['number'])->toBe(3)
        ->and(app(GamificationService::class)->levelFor(3500)['number'])->toBe(4)
        ->and(app(GamificationService::class)->levelFor(7000)['number'])->toBe(5);
    $this->assertDatabaseCount('gamification_profiles', 1);
    $this->assertDatabaseCount('xp_transactions', 1);
});
