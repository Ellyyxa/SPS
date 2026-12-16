<?php

use App\Models\Mood;
use App\Models\Task;
use App\Models\User;
use App\Services\AdminReportWorkbook;
use App\Services\DemoModeSafetyGuard;
use App\Services\GamificationService;
use App\Services\StudentActivation;
use App\Services\SyntheticDemoDatasetGenerator;
use App\Services\TaskReminderEmailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Tester\CommandTester;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

beforeEach(function () {
    $this->withoutVite();
    config(['demo_mode.enabled' => false]);
    config(['student_onboarding.import_enabled' => true, 'student_onboarding.public_registration_enabled' => true]);
});

function createSyntheticDemoAccounts(): array
{
    $admin = User::factory()->create([
        'name' => 'Authorized Demo Admin', 'email' => 'admin@institution.invalid', 'role' => 'admin',
        'account_status' => User::ACCOUNT_ACTIVE, 'email_verified_at' => now(),
    ]);
    $students = [];
    foreach (config('demo_mode.student_ids') as $index => $studentId) {
        $students[] = User::factory()->create([
            'name' => 'Synthetic Student '.chr(65 + $index),
            'email' => strtolower($studentId).'@example.com',
            'student_id' => $studentId,
            'role' => 'student',
            'account_status' => User::ACCOUNT_ACTIVE,
            'email_verified_at' => now(),
            'programme' => $index % 2 === 0 ? 'SVM' : 'DVM',
            'course' => ['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK'][$index],
            'semester' => (string) (($index % 4) + 1),
        ]);
    }

    return [$admin, $students];
}

function createEmptySyntheticOwnershipManifest(array $students): void
{
    $datasetId = (string) \Illuminate\Support\Str::uuid();
    DB::table('synthetic_datasets')->insert([
        'id' => $datasetId,
        'dataset_key' => SyntheticDemoDatasetGenerator::DATASET_KEY,
        'name' => SyntheticDemoDatasetGenerator::DATASET_NAME,
        'seed' => SyntheticDemoDatasetGenerator::SEED,
        'expected_task_count' => 0,
        'expected_mood_count' => 0,
        'status' => 'active',
        'applied_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    foreach ($students as $student) {
        DB::table('synthetic_dataset_users')->insert([
            'dataset_id' => $datasetId,
            'user_id' => $student->id,
            'student_id' => $student->student_id,
        ]);
    }
}

function createManifestedSyntheticActivity(array $students): string
{
    $datasetId = (string) \Illuminate\Support\Str::uuid();
    DB::table('synthetic_datasets')->insert([
        'id' => $datasetId,
        'dataset_key' => SyntheticDemoDatasetGenerator::DATASET_KEY,
        'name' => SyntheticDemoDatasetGenerator::DATASET_NAME,
        'seed' => SyntheticDemoDatasetGenerator::SEED,
        'expected_task_count' => 1,
        'expected_mood_count' => 1,
        'status' => 'active',
        'applied_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    foreach ($students as $student) {
        DB::table('synthetic_dataset_users')->insert([
            'dataset_id' => $datasetId,
            'user_id' => $student->id,
            'student_id' => $student->student_id,
        ]);
    }
    $task = $students[0]->tasks()->create([
        'title' => 'Synthetic fixture task', 'due_date' => '2026-12-01', 'priority' => 'Low', 'difficulty' => 1,
    ]);
    $mood = $students[0]->moods()->create(['mood' => 'Happy', 'date' => '2026-12-01']);
    DB::table('tasks')->where('id', $task->id)->update(['synthetic_dataset_id' => $datasetId]);
    DB::table('moods')->where('id', $mood->id)->update(['synthetic_dataset_id' => $datasetId]);
    foreach ([['task', $task], ['mood', $mood]] as [$type, $record]) {
        DB::table('synthetic_dataset_records')->insert([
            'dataset_id' => $datasetId,
            'record_type' => $type,
            'record_id' => $record->id,
            'user_id' => $students[0]->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return $datasetId;
}

function syntheticDemoCommandTester(array $options = [], array $answers = []): CommandTester
{
    $command = app(\Illuminate\Contracts\Console\Kernel::class)->all()['sps:demo-data'];
    $tester = new CommandTester($command);
    $tester->setInputs($answers);
    $tester->execute($options, ['interactive' => true]);

    return $tester;
}

test('ownership migration adds nullable indexed synthetic ids without relabeling existing records', function () {
    $student = User::factory()->create(['role' => 'student']);
    $task = $student->tasks()->create(['title' => 'Existing record', 'due_date' => '2026-12-01', 'priority' => 'Low', 'difficulty' => 1]);
    $mood = $student->moods()->create(['mood' => 'Happy', 'date' => '2026-12-01']);

    expect(Schema::hasColumn('tasks', 'synthetic_dataset_id'))->toBeTrue()
        ->and(Schema::hasColumn('moods', 'synthetic_dataset_id'))->toBeTrue()
        ->and($task->fresh()->synthetic_dataset_id)->toBeNull()
        ->and($mood->fresh()->synthetic_dataset_id)->toBeNull();
});

test('ownership migration rolls back safely when no synthetic dataset is active', function () {
    $migration = require database_path('migrations/2026_12_15_000000_create_synthetic_demo_dataset_manifest_tables.php');
    $migration->down();

    expect(Schema::hasTable('synthetic_datasets'))->toBeFalse()
        ->and(Schema::hasColumn('tasks', 'synthetic_dataset_id'))->toBeFalse()
        ->and(Schema::hasColumn('moods', 'synthetic_dataset_id'))->toBeFalse();
});

test('ownership migration refuses rollback while tagged synthetic rows remain', function () {
    [$admin, $students] = createSyntheticDemoAccounts();
    $datasetId = (string) \Illuminate\Support\Str::uuid();
    DB::table('synthetic_datasets')->insert([
        'id' => $datasetId, 'dataset_key' => SyntheticDemoDatasetGenerator::DATASET_KEY,
        'name' => SyntheticDemoDatasetGenerator::DATASET_NAME, 'seed' => SyntheticDemoDatasetGenerator::SEED,
        'expected_task_count' => 1, 'expected_mood_count' => 1, 'status' => 'cleaned',
        'applied_at' => now(), 'cleaned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $task = $students[0]->tasks()->create(['title' => 'Synthetic tagged task', 'due_date' => '2026-12-01', 'priority' => 'Low', 'difficulty' => 1]);
    $mood = $students[0]->moods()->create(['mood' => 'Happy', 'date' => '2026-12-01']);
    DB::table('tasks')->where('id', $task->id)->update(['synthetic_dataset_id' => $datasetId]);
    DB::table('moods')->where('id', $mood->id)->update(['synthetic_dataset_id' => $datasetId]);

    $migration = require database_path('migrations/2026_12_15_000000_create_synthetic_demo_dataset_manifest_tables.php');
    expect(fn () => $migration->down())->toThrow(LogicException::class, 'Remove all synthetic task and mood records');
    $this->assertDatabaseCount('tasks', 1);
    $this->assertDatabaseCount('moods', 1);
    expect(User::find($admin->id))->not->toBeNull()->and($students)->toHaveCount(5);
});

test('demo mode is off by default and displays a prominent banner on login student and admin pages when enabled', function () {
    [$admin, $students] = createSyntheticDemoAccounts();
    expect(config('demo_mode.enabled'))->toBeFalse();

    config(['demo_mode.enabled' => true]);
    $this->get(route('login'))->assertOk()->assertSee('DEMO MODE — SYNTHETIC DATA ONLY');
    $this->actingAs($students[0])->get(route('moods.create'))->assertOk()->assertSee('DEMO MODE — SYNTHETIC DATA ONLY');
    $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('DEMO MODE — SYNTHETIC DATA ONLY');
});

test('Admin dashboard is available in Demo Mode with a valid empty ownership manifest', function () {
    [$admin, $students] = createSyntheticDemoAccounts();
    createEmptySyntheticOwnershipManifest($students);
    config(['demo_mode.enabled' => true]);

    $this->post(route('login'), ['email' => $admin->email, 'password' => 'password'])
        ->assertRedirect(route('admin.dashboard'));
    $this->get(route('admin.dashboard'))->assertOk()->assertSee('DEMO MODE — SYNTHETIC DATA ONLY');
});

test('demo mode blocks registration activation and Admin identity mutations without bypasses', function () {
    [$admin, $students] = createSyntheticDemoAccounts();
    config(['demo_mode.enabled' => true]);

    $this->get(route('register'))->assertNotFound();
    $this->post(route('register'), ['name' => 'Synthetic', 'email' => 'x@sps-demo.example.test'])->assertNotFound();
    $this->get(route('student.activation.show'))->assertNotFound();
    $this->actingAs($admin)->get(route('admin.students.index'))
        ->assertOk()
        ->assertSee('Student account creation and roster import are disabled while Demo Mode is active.')
        ->assertDontSee('Import Students')
        ->assertDontSee('+ Add Student');
    $this->actingAs($admin)->get(route('admin.students.create'))->assertNotFound();
    $this->actingAs($admin)->get(route('admin.students.import.index'))->assertNotFound();
    $this->actingAs($admin)->post(route('admin.students.store'), [])->assertNotFound();
    $this->actingAs($admin)->get(route('admin.students.edit', $students[0]))->assertNotFound();
    $this->actingAs($admin)->patch(route('admin.students.update', $students[0]), [])->assertNotFound();
    $this->actingAs($admin)->delete(route('admin.students.destroy', $students[0]))->assertNotFound();
    $this->actingAs($admin)->patch(route('admin.profile.update'), [])->assertNotFound();

    expect(User::count())->toBe(6);
});

test('demo mode fails closed when task or mood activity lacks exact active synthetic ownership', function () {
    [$admin, $students] = createSyntheticDemoAccounts();
    $students[0]->tasks()->create(['title' => 'Unowned task', 'due_date' => '2026-12-01', 'priority' => 'Low', 'difficulty' => 1]);
    config(['demo_mode.enabled' => true]);

    $this->withoutExceptionHandling();
    expect(fn () => $this->actingAs($admin)->get(route('admin.dashboard')))->toThrow(RuntimeException::class);
});

test('official mode preserves Admin login logout and account recovery while guarding analytics', function () {
    [$admin, $students] = createSyntheticDemoAccounts();
    config(['demo_mode.enabled' => false]);

    $this->post(route('login'), ['email' => $admin->email, 'password' => 'password'])
        ->assertRedirect(route('admin.students.index'));
    $this->get(route('admin.students.index'))->assertOk()->assertSee('Hidden during data safety review');
    $this->post(route('logout'))->assertRedirect('/');
    $this->actingAs($students[0])->get(route('dashboard'))->assertForbidden();
    $this->withoutExceptionHandling();
    expect(fn () => $this->actingAs($admin)->get(route('admin.dashboard')))
        ->toThrow(RuntimeException::class, 'Synthetic demo accounts or activity remain.');
    expect(app(SyntheticDemoDatasetGenerator::class)->officialReadiness()['status'])->toBe('blocked');
});

test('Admin login remains recoverable before ownership migrations and account activity preflight reveals aggregates only', function () {
    [$admin, $students] = createSyntheticDemoAccounts();
    Schema::drop('synthetic_dataset_records');
    Schema::drop('synthetic_dataset_users');
    Schema::drop('synthetic_datasets');
    Schema::table('tasks', fn ($table) => $table->dropIndex('tasks_synthetic_dataset_id_index'));
    Schema::table('tasks', fn ($table) => $table->dropColumn('synthetic_dataset_id'));
    Schema::table('moods', fn ($table) => $table->dropIndex('moods_synthetic_dataset_id_index'));
    Schema::table('moods', fn ($table) => $table->dropColumn('synthetic_dataset_id'));
    $students[0]->tasks()->create(['title' => 'Private legacy title', 'due_date' => '2026-12-01', 'priority' => 'Low', 'difficulty' => 1]);
    $students[0]->moods()->create(['mood' => 'Neutral', 'date' => '2026-12-01', 'note' => 'Private legacy note']);
    config(['demo_mode.enabled' => true]);

    $this->post(route('login'), ['email' => $admin->email, 'password' => 'password'])
        ->assertRedirect(route('admin.students.index'));
    $this->actingAs($admin)->get(route('admin.students.index'))->assertOk()->assertSee('Hidden during data safety review');
    $this->withoutExceptionHandling();
    expect(fn () => $this->actingAs($admin)->get(route('admin.reports.index')))
        ->toThrow(RuntimeException::class, 'Demo Mode manifest is unavailable.');

    $result = app(SyntheticDemoDatasetGenerator::class)->existingActivityPreflight();
    expect($result['status'])->toBe('existing-activity-requires-reconciliation-review')
        ->and($result['reserved_accounts_found'])->toBe(5)
        ->and($result['activity']['tasks']['total_for_reserved_accounts'])->toBe(1)
        ->and($result['activity']['tasks']['untagged'])->toBe(1)
        ->and($result['activity']['moods']['total_for_reserved_accounts'])->toBe(1)
        ->and($result['activity']['moods']['untagged'])->toBe(1)
        ->and($result['writes'])->toBeFalse()
        ->and($result['personal_data_returned'])->toBeFalse()
        ->and($result['apply_allowed'])->toBeFalse();
    $command = syntheticDemoCommandTester(['--preflight-existing' => true]);
    expect($command->getStatusCode())->toBe(0)
        ->and($command->getDisplay())->toContain('existing-activity-requires-reconciliation-review')
        ->and($command->getDisplay())->not->toContain('Private legacy title', 'Private legacy note', $students[0]->email, $students[0]->student_id);
    expect(app(SyntheticDemoDatasetGenerator::class)->officialReadiness()['status'])->toBe('blocked');
});

test('dry run reports exact scope without writing and apply creates only manifested synthetic tasks and moods', function () {
    [, $students] = createSyntheticDemoAccounts();
    config(['demo_mode.enabled' => true]);
    $generator = app(SyntheticDemoDatasetGenerator::class);

    $preview = $generator->preview();
    expect($preview['status'])->toBe('dry-run')->and($preview['tasks'])->toBe(170)->and($preview['moods'])->toBe(720)
        ->and($preview['writes'])->toBeFalse();
    expect(count($preview['counts_by_student']))->toBe(5)
        ->and(array_sum(array_column($preview['counts_by_student'], 'tasks')))->toBe(170)
        ->and(array_sum(array_column($preview['counts_by_student'], 'moods')))->toBe(720)
        ->and(count($preview['counts_by_month']))->toBe(6)
        ->and(array_sum($preview['counts_by_mood']))->toBe(720)
        ->and(array_sum($preview['counts_by_task_status']))->toBe(170);
    $this->assertDatabaseCount('tasks', 0);
    $this->assertDatabaseCount('moods', 0);
    $this->assertDatabaseCount('synthetic_datasets', 0);

    $result = $generator->apply();
    expect($result['status'])->toBe('applied')->and($result['label'])->toBe('DEMO DATA — SYNTHETIC ONLY')
        ->and($result['tasks'])->toBe(170)->and($result['moods'])->toBe(720);
    $this->assertDatabaseCount('tasks', 170);
    $this->assertDatabaseCount('moods', 720);
    $this->assertDatabaseCount('synthetic_datasets', 1);
    $this->assertDatabaseCount('synthetic_dataset_records', 890);

    $datasetId = $result['dataset_id'];
    expect(DB::table('tasks')->whereNull('synthetic_dataset_id')->count())->toBe(0)
        ->and(DB::table('moods')->whereNull('synthetic_dataset_id')->count())->toBe(0)
        ->and(DB::table('tasks')->where('synthetic_dataset_id', $datasetId)->count())->toBe(170)
        ->and(DB::table('moods')->where('synthetic_dataset_id', $datasetId)->count())->toBe(720);
    foreach ($students as $student) {
        expect(Task::where('user_id', $student->id)->count())->toBe(34)
            ->and(Mood::where('user_id', $student->id)->count())->toBe(144);
    }
    expect(DB::table('gamification_profiles')->count())->toBe(0)
        ->and(DB::table('xp_transactions')->count())->toBe(0)
        ->and(DB::table('gamification_streak_days')->count())->toBe(0)
        ->and(DB::table('user_achievements')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(DB::table('task_reminder_email_deliveries')->count())->toBe(0);

    $again = $generator->apply();
    expect($again['status'])->toBe('already-applied')->and($again['dataset_id'])->toBe($datasetId);
    $this->assertDatabaseCount('tasks', 170);
    $this->assertDatabaseCount('moods', 720);
    app(DemoModeSafetyGuard::class)->assertSafe();
});

test('artisan generation requires explicit options and the exact typed confirmation phrase', function () {
    createSyntheticDemoAccounts();
    config(['demo_mode.enabled' => true]);

    $missingConfirmation = syntheticDemoCommandTester(['--apply' => true]);
    expect($missingConfirmation->getStatusCode())->not->toBe(0);
    $this->assertDatabaseCount('synthetic_datasets', 0);

    $wrongPhrase = syntheticDemoCommandTester(['--apply' => true, '--confirm' => true], ['I confirm']);
    expect($wrongPhrase->getStatusCode())->not->toBe(0)
        ->and($wrongPhrase->getDisplay())->toContain('DEMO DATA — SYNTHETIC ONLY');
    $this->assertDatabaseCount('synthetic_datasets', 0);

    $rightPhrase = syntheticDemoCommandTester(
        ['--apply' => true, '--confirm' => true],
        ['APPLY SPS SIX-MONTH SYNTHETIC DATASET V1']
    );
    expect($rightPhrase->getStatusCode())->toBe(0)->and($rightPhrase->getDisplay())->toContain('DEMO DATA — SYNTHETIC ONLY');
    $this->assertDatabaseCount('synthetic_datasets', 1);
    $this->assertDatabaseCount('tasks', 170);
    $this->assertDatabaseCount('moods', 720);
});

test('generator is unavailable while demo mode is off and refuses pre-existing unowned activity', function () {
    [, $students] = createSyntheticDemoAccounts();
    expect(fn () => app(SyntheticDemoDatasetGenerator::class)->preview())->toThrow(RuntimeException::class);

    config(['demo_mode.enabled' => true]);
    $dryRun = app(SyntheticDemoDatasetGenerator::class)->preview();
    expect($dryRun['status'])->toBe('dry-run')->and($dryRun['writes'])->toBeFalse();
    $this->assertDatabaseCount('tasks', 0);
    $this->assertDatabaseCount('moods', 0);
    $students[0]->moods()->create(['mood' => 'Neutral', 'date' => '2026-06-03']);
    expect(fn () => app(SyntheticDemoDatasetGenerator::class)->apply())->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('synthetic_datasets', 0);
    $this->assertDatabaseCount('moods', 1);
});

test('cleanup preview is read only and confirms the exact manifested records', function () {
    [, $students] = createSyntheticDemoAccounts();
    $datasetId = createManifestedSyntheticActivity($students);

    $preview = app(SyntheticDemoDatasetGenerator::class)->cleanupPreview($datasetId);
    expect($preview['writes'])->toBeFalse()->and($preview['tasks'])->toBe(1)->and($preview['moods'])->toBe(1);
    $this->assertDatabaseCount('tasks', 1);
    $this->assertDatabaseCount('moods', 1);
    $this->assertDatabaseCount('synthetic_dataset_records', 2);
    expect(DB::table('synthetic_datasets')->where('id', $datasetId)->value('status'))->toBe('active');
});

test('cleanup preview refuses unmanifested activity without changing records', function () {
    [, $students] = createSyntheticDemoAccounts();
    $datasetId = createManifestedSyntheticActivity($students);
    $students[0]->tasks()->create(['title' => 'Unmanifested fixture task', 'due_date' => '2026-12-02', 'priority' => 'Low', 'difficulty' => 1]);

    expect(fn () => app(SyntheticDemoDatasetGenerator::class)->cleanupPreview($datasetId))
        ->toThrow(RuntimeException::class, 'Unmanifested activity exists for a target account; refusing cleanup.');
    $this->assertDatabaseCount('tasks', 2);
    $this->assertDatabaseCount('moods', 1);
    $this->assertDatabaseCount('synthetic_dataset_records', 2);
    expect(DB::table('synthetic_datasets')->where('id', $datasetId)->value('status'))->toBe('active');
});

test('student task and mood activity stays in the exact synthetic manifest without gamification writes', function () {
    [, $students] = createSyntheticDemoAccounts();
    config(['demo_mode.enabled' => true]);
    $generator = app(SyntheticDemoDatasetGenerator::class);
    $created = $generator->apply();
    $student = $students[0];
    $this->actingAs($student)->post(route('moods.store'), ['mood' => 'Happy'])->assertRedirect(route('dashboard'));
    $this->actingAs($student)->post(route('tasks.store'), [
        'title' => 'Browser-created synthetic task',
        'description' => 'Synthetic only.',
        'due_date' => today('Asia/Kuala_Lumpur')->addDays(2)->toDateString(),
        'priority' => 'High',
        'difficulty' => 2,
    ])->assertRedirect(route('tasks.index'));

    $task = Task::where('title', 'Browser-created synthetic task')->sole();
    expect($task->synthetic_dataset_id)->toBe($created['dataset_id'])
        ->and(Mood::where('user_id', $student->id)->whereDate('date', today('Asia/Kuala_Lumpur'))->sole()->synthetic_dataset_id)->toBe($created['dataset_id'])
        ->and(DB::table('synthetic_datasets')->where('id', $created['dataset_id'])->value('expected_task_count'))->toBe(171)
        ->and(DB::table('synthetic_datasets')->where('id', $created['dataset_id'])->value('expected_mood_count'))->toBe(721);

    $this->actingAs($student)->delete(route('tasks.destroy', $task))->assertRedirect(route('tasks.index'));
    expect(DB::table('synthetic_datasets')->where('id', $created['dataset_id'])->value('expected_task_count'))->toBe(170)
        ->and(DB::table('synthetic_dataset_records')->where('record_type', 'task')->count())->toBe(170);
    $this->assertDatabaseCount('tasks', 170);
    $this->assertDatabaseCount('moods', 721);
    $this->assertDatabaseCount('xp_transactions', 0);
    $this->assertDatabaseCount('gamification_profiles', 0);
    app(DemoModeSafetyGuard::class)->assertSafe();
});

test('demo mode suppresses email invitations reminders and gamification writes', function () {
    [, $students] = createSyntheticDemoAccounts();
    config(['demo_mode.enabled' => true]);
    Mail::fake();

    expect(app(StudentActivation::class)->invitationMailer())->toBeNull();
    app(TaskReminderEmailService::class)->deliver(12345);
    app(TaskReminderEmailService::class)->processDue();
    expect(app(GamificationService::class)->award($students[0], 10, 'test', 'test', null, 'test-key'))->toBeFalse();
    app(GamificationService::class)->qualifyDay($students[0], now());
    expect(app(GamificationService::class)->progress($students[0])['profile']->total_xp)->toBe(0);
    $this->artisan('sps:send-task-due-reminders')->assertExitCode(0);
    $this->artisan('sps:retry-task-reminder-emails')->assertExitCode(0);
    $this->artisan('sps:send-evening-emotion-reminders')->assertExitCode(0);

    Mail::assertNothingOutgoing();
    $this->assertDatabaseCount('gamification_profiles', 0);
    $this->assertDatabaseCount('xp_transactions', 0);
    $this->assertDatabaseCount('gamification_streak_days', 0);
    $this->assertDatabaseCount('user_achievements', 0);
});

test('admin printable and workbook reports are unmistakably labeled as synthetic demo data', function () {
    [$admin] = createSyntheticDemoAccounts();
    config(['demo_mode.enabled' => true]);
    $filters = ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'];
    $this->actingAs($admin)->get(route('admin.reports.print', $filters))->assertOk()
        ->assertSee('DEMO DATA — SYNTHETIC ONLY')->assertSee('not official student, counselling or productivity data');

    $report = [
        'title' => 'Overall Student Report', 'students' => 5, 'participants' => 0,
        'participation_percentage' => 0, 'mood_entries' => 0,
        'tasks' => ['total' => 0, 'completed' => 0, 'pending' => 0, 'completion_percentage' => 0],
        'distribution' => ['Happy' => 0, 'Neutral' => 0, 'Sad' => 0, 'Stress' => 0, 'Angry' => 0],
        'filters' => $filters + ['report_type' => 'overall', 'programme' => '', 'course' => '', 'semester' => ''],
        'timezone' => 'Asia/Kuala_Lumpur', 'generated_at' => now()->toDateTimeString(),
        'definitions' => ['tasks' => 'Current task status.'],
    ];
    $book = app(AdminReportWorkbook::class)->build($report);
    expect($book)->toBeInstanceOf(Spreadsheet::class)
        ->and($book->getProperties()->getTitle())->toContain('DEMO DATA — SYNTHETIC ONLY')
        ->and($book->getActiveSheet()->getCell('A1')->getValue())->toContain('DEMO DATA — SYNTHETIC ONLY');
});
