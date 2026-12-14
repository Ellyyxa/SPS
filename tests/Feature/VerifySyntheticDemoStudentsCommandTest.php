<?php

use App\Models\Mood;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Console\Tester\CommandTester;

function seedSyntheticVerificationRoster(): array
{
    $admin = User::factory()->create([
        'name' => 'Synthetic Demo Admin',
        'email' => 'demo-admin@institution.test',
        'role' => 'admin',
        'account_status' => User::ACCOUNT_ACTIVE,
        'email_verified_at' => now(),
    ]);

    $students = [];
    foreach (config('demo_mode.student_ids') as $index => $studentId) {
        $students[] = User::factory()->create([
            'name' => 'Synthetic Student '.($index + 1),
            'email' => strtolower($studentId).'@example.com',
            'student_id' => $studentId,
            'role' => 'student',
            'account_status' => User::ACCOUNT_ACTIVE,
            'email_verified_at' => null,
            'programme' => $index % 2 === 0 ? 'SVM' : 'DVM',
            'course' => ['BAK', 'KPD', 'BPM', 'OPP', 'KMK'][$index],
            'semester' => (string) (($index % 4) + 1),
        ]);
    }

    return [$admin, $students];
}

function runSyntheticStudentVerification(array $options = [], array $answers = []): CommandTester
{
    $command = app(\Illuminate\Contracts\Console\Kernel::class)->all()['sps:verify-demo-students'];
    $tester = new CommandTester($command);
    $tester->setInputs($answers);
    $tester->execute($options, ['interactive' => true]);

    return $tester;
}

beforeEach(function () {
    config(['demo_mode.enabled' => false]);
});

test('default preview verifies the exact synthetic roster without writes', function () {
    [, $students] = seedSyntheticVerificationRoster();
    $before = User::query()->orderBy('id')->get()->map(fn (User $user) => [$user->id, $user->email_verified_at?->toISOString()])->all();

    $tester = runSyntheticStudentVerification();

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('status: dry-run', 'target_students: 5', 'students_to_verify: 5', 'writes: no')
        ->and(User::query()->orderBy('id')->get()->map(fn (User $user) => [$user->id, $user->email_verified_at?->toISOString()])->all())->toBe($before)
        ->and($students)->toHaveCount(5);
    $this->assertDatabaseCount('tasks', 0);
    $this->assertDatabaseCount('moods', 0);
});

test('explicit apply verifies only the five approved students and changes no profile or password fields', function () {
    [$admin, $students] = seedSyntheticVerificationRoster();
    $before = collect($students)->map(fn (User $user) => [
        $user->student_id, $user->name, $user->email, $user->role, $user->account_status,
        $user->programme, $user->course, $user->semester, $user->password, $user->updated_at?->toISOString(),
    ])->all();
    Mail::fake();

    $tester = runSyntheticStudentVerification(
        ['--apply' => true, '--confirm' => true],
        ['VERIFY FIVE SPS SYNTHETIC DEMO STUDENTS']
    );

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('status: verified', 'newly_verified: 5', 'already_verified: 0', 'writes: yes');
    foreach ($students as $index => $student) {
        $fresh = $student->fresh();
        expect($fresh->email_verified_at)->not->toBeNull()
            ->and([
                $fresh->student_id, $fresh->name, $fresh->email, $fresh->role, $fresh->account_status,
                $fresh->programme, $fresh->course, $fresh->semester, $fresh->password, $fresh->updated_at?->toISOString(),
            ])->toBe($before[$index]);
    }
    expect($admin->fresh()->email_verified_at)->not->toBeNull();
    Mail::assertNothingOutgoing();
    $this->assertDatabaseCount('users', 6);
});

test('verification is idempotent even after later activity exists', function () {
    [, $students] = seedSyntheticVerificationRoster();
    $first = runSyntheticStudentVerification(['--apply' => true, '--confirm' => true], ['VERIFY FIVE SPS SYNTHETIC DEMO STUDENTS']);
    expect($first->getStatusCode())->toBe(0);
    $timestamps = collect($students)->map(fn (User $user) => $user->fresh()->email_verified_at?->toISOString())->all();
    $students[0]->tasks()->create(['title' => 'Synthetic later task', 'due_date' => '2026-12-15', 'priority' => 'Low', 'difficulty' => 1]);
    $students[0]->moods()->create(['mood' => 'Happy', 'date' => '2026-12-15']);

    $again = runSyntheticStudentVerification(['--apply' => true, '--confirm' => true]);

    expect($again->getStatusCode())->toBe(0)
        ->and($again->getDisplay())->toContain('status: already-verified', 'newly_verified: 0', 'tasks: 1', 'moods: 1', 'writes: no')
        ->and(collect($students)->map(fn (User $user) => $user->fresh()->email_verified_at?->toISOString())->all())->toBe($timestamps);
    $this->assertDatabaseCount('tasks', 1);
    $this->assertDatabaseCount('moods', 1);
});

test('a non-synthetic email domain blocks verification without changing any timestamp', function () {
    [, $students] = seedSyntheticVerificationRoster();
    $students[2]->forceFill(['email' => 'student@real-college.edu'])->save();

    $tester = runSyntheticStudentVerification(['--apply' => true, '--confirm' => true], ['VERIFY FIVE SPS SYNTHETIC DEMO STUDENTS']);

    expect($tester->getStatusCode())->not->toBe(0)
        ->and(User::whereNull('email_verified_at')->count())->toBe(5);
});

test('unexpected accounts and invalid Admin states block verification', function () {
    [, $students] = seedSyntheticVerificationRoster();
    User::factory()->create(['role' => 'student', 'email' => 'unexpected@sps.test']);
    $withExtra = runSyntheticStudentVerification();
    expect($withExtra->getStatusCode())->not->toBe(0);

    User::where('role', 'student')->where('email', 'unexpected@sps.test')->delete();
    User::where('role', 'admin')->update(['email_verified_at' => null]);
    $unverifiedAdmin = runSyntheticStudentVerification();
    expect($unverifiedAdmin->getStatusCode())->not->toBe(0)
        ->and(User::whereIn('id', collect($students)->pluck('id'))->whereNull('email_verified_at')->count())->toBe(5);

    User::where('role', 'admin')->update(['email_verified_at' => now(), 'account_status' => User::ACCOUNT_PENDING]);
    $inactiveAdmin = runSyntheticStudentVerification();
    expect($inactiveAdmin->getStatusCode())->not->toBe(0)
        ->and(User::whereIn('id', collect($students)->pluck('id'))->whereNull('email_verified_at')->count())->toBe(5);
});

test('any pre-existing task or mood blocks first verification', function () {
    [, $students] = seedSyntheticVerificationRoster();
    $students[0]->tasks()->create(['title' => 'Existing task', 'due_date' => '2026-12-15', 'priority' => 'Low', 'difficulty' => 1]);
    $students[1]->moods()->create(['mood' => 'Neutral', 'date' => '2026-12-15']);

    $tester = runSyntheticStudentVerification(['--apply' => true, '--confirm' => true], ['VERIFY FIVE SPS SYNTHETIC DEMO STUDENTS']);

    expect($tester->getStatusCode())->not->toBe(0)
        ->and(User::where('role', 'student')->whereNull('email_verified_at')->count())->toBe(5);
    $this->assertDatabaseCount('tasks', 1);
    $this->assertDatabaseCount('moods', 1);
});

test('ordinary verified middleware remains in force for targeted students until verified', function () {
    [, $students] = seedSyntheticVerificationRoster();
    $this->actingAs($students[0])->get(route('dashboard'))->assertRedirect(route('verification.notice'));

    $verified = runSyntheticStudentVerification(['--apply' => true, '--confirm' => true], ['VERIFY FIVE SPS SYNTHETIC DEMO STUDENTS']);
    expect($verified->getStatusCode())->toBe(0);

    // The verified gate now passes; the reserved-account guard still blocks this student in official mode.
    $students[0]->refresh();
    $this->actingAs($students[0])->get(route('dashboard'))->assertForbidden();
});
