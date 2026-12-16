<?php

use App\Models\Notification as NotificationModel;
use App\Models\User;
use App\Services\AdminReportWorkbook;
use App\Services\DemoModeSafetyGuard;
use App\Services\SyntheticDemoDatasetGenerator;
use App\Services\SyntheticDemoNotificationGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    $this->withoutVite();
    config(['demo_mode.enabled' => false]);
    NotificationFacade::fake();
    Mail::fake();
    Queue::fake();
});

/** @return array{User, list<User>} */
function setupSpsSyntheticNotificationAccounts(): array
{
    $admin = User::factory()->create([
        'name' => 'Synthetic Demo Admin', 'email' => 'admin@institution.invalid', 'role' => 'admin',
        'account_status' => User::ACCOUNT_ACTIVE, 'email_verified_at' => now(),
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

    return [$admin, $students];
}

function setupSpsEmptySyntheticManifest(array $students): string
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
            'dataset_id' => $datasetId, 'user_id' => $student->id, 'student_id' => $student->student_id,
        ]);
    }

    return $datasetId;
}

function setupSpsAppliedSyntheticDataset(): array
{
    [$admin, $students] = setupSpsSyntheticNotificationAccounts();
    config(['demo_mode.enabled' => true]);
    $dataset = app(SyntheticDemoDatasetGenerator::class)->apply();

    return [$admin, $students, $dataset];
}

test('presentation banner toggle defaults visible and hides only the large notice while keeping a Demo indicator', function () {
    [$admin, $students] = setupSpsSyntheticNotificationAccounts();
    $datasetId = setupSpsEmptySyntheticManifest($students);
    config(['demo_mode.enabled' => true]);
    expect(config('demo_mode.banner_visible'))->toBeTrue();

    $this->get(route('login'))
        ->assertOk()
        ->assertSee('DEMO MODE — SYNTHETIC DATA ONLY');

    config(['demo_mode.banner_visible' => false]);
    $this->get(route('login'))
        ->assertOk()
        ->assertDontSee('DEMO MODE — SYNTHETIC DATA ONLY')
        ->assertSee('Demo');
    $this->actingAs($students[0])->get(route('moods.create'))
        ->assertOk()->assertDontSee('DEMO MODE — SYNTHETIC DATA ONLY')->assertSee('Demo');
    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()->assertDontSee('DEMO MODE — SYNTHETIC DATA ONLY')->assertSee('Demo');

    $report = [
        'title' => 'Overall Student Report', 'students' => 5, 'participants' => 0,
        'participation_percentage' => 0, 'mood_entries' => 0,
        'tasks' => ['total' => 0, 'completed' => 0, 'pending' => 0, 'completion_percentage' => 0],
        'filters' => ['start_date' => '2026-06-01', 'end_date' => '2026-11-30', 'programme' => '', 'course' => '', 'semester' => ''],
        'timezone' => 'Asia/Kuala_Lumpur', 'generated_at' => '2026-12-15',
        'definitions' => ['tasks' => 'Task definition'], 'distribution' => [],
    ];
    $book = app(AdminReportWorkbook::class)->build($report);
    expect($book->getProperties()->getTitle())->toContain('DEMO DATA — SYNTHETIC ONLY');
    $this->actingAs($admin)->get(route('admin.reports.print', [
        'start_date' => '2026-06-01', 'end_date' => '2026-11-30',
    ]))->assertOk()
        ->assertSee('DEMO DATA — SYNTHETIC ONLY')
        ->assertSee('not official student, counselling or productivity data');

    app(DemoModeSafetyGuard::class)->assertSafe();
    $cleanupPreview = app(SyntheticDemoDatasetGenerator::class)->cleanupPreview($datasetId);
    expect($cleanupPreview['writes'])->toBeFalse()
        ->and($cleanupPreview['tasks'])->toBe(0)
        ->and($cleanupPreview['moods'])->toBe(0)
        ->and($cleanupPreview['notifications'])->toBe(0);
    config(['demo_mode.banner_visible' => true]);
    $this->get(route('admin.dashboard'))->assertOk()->assertSee('DEMO MODE — SYNTHETIC DATA ONLY');
    $this->assertDatabaseCount('synthetic_datasets', 1);
    $this->assertDatabaseCount('tasks', 0);
    $this->assertDatabaseCount('moods', 0);
    $this->assertDatabaseCount('notifications', 0);
});

test('presentation badge visibility is reversible, independent, and retains accessible synthetic disclosure', function () {
    [$admin, $students] = setupSpsSyntheticNotificationAccounts();
    setupSpsEmptySyntheticManifest($students);
    config(['demo_mode.enabled' => true, 'demo_mode.banner_visible' => false]);

    expect(config('demo_mode.badge_visible'))->toBeTrue();

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('data-demo-badge')
        ->assertDontSee('data-demo-disclosure');

    config(['demo_mode.badge_visible' => false]);
    $this->get(route('admin.dashboard'))
        ->assertOk()
        ->assertDontSee('data-demo-badge')
        ->assertSee('data-demo-disclosure')
        ->assertSee('synthetic student activity');

    config(['demo_mode.banner_visible' => true]);
    $this->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('DEMO MODE — SYNTHETIC DATA ONLY')
        ->assertDontSee('data-demo-badge');

    config(['demo_mode.banner_visible' => false, 'demo_mode.badge_visible' => true]);
    $this->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('data-demo-badge');
});

test('synthetic notification preview is read only and apply is exact, idempotent, and leaves existing activity unchanged', function () {
    [, $students, $dataset] = setupSpsAppliedSyntheticDataset();
    $generator = app(SyntheticDemoNotificationGenerator::class);
    $tasksBefore = DB::table('tasks')->orderBy('id')->get()->toJson();
    $moodsBefore = DB::table('moods')->orderBy('id')->get()->toJson();
    $usersBefore = DB::table('users')->orderBy('id')->get()->toJson();
    $preview = $generator->preview();
    expect($preview['status'])->toBe('dry-run')
        ->and($preview['notifications'])->toBe(20)
        ->and($preview['recipients'])->toBe(5)
        ->and($preview['writes'])->toBeFalse();
    $this->assertDatabaseCount('notifications', 0);
    $this->assertDatabaseCount('synthetic_dataset_notifications', 0);

    $command = app(\Illuminate\Contracts\Console\Kernel::class)->all()['sps:demo-notifications'];
    $commandPreview = new CommandTester($command);
    $commandPreview->execute([], ['interactive' => true]);
    expect($commandPreview->getStatusCode())->toBe(0)->and($commandPreview->getDisplay())->toContain('writes: no');
    $this->assertDatabaseCount('notifications', 0);

    $wrong = new CommandTester($command);
    $wrong->setInputs(['DEMO DATA - SYNTHETIC ONLY']);
    $wrong->execute(['--apply' => true, '--confirm' => true], ['interactive' => true]);
    expect($wrong->getStatusCode())->not->toBe(0);
    $this->assertDatabaseCount('notifications', 0);

    $correct = new CommandTester($command);
    $correct->setInputs(['APPLY SPS SYNTHETIC DEMO NOTIFICATIONS V1']);
    $correct->execute(['--apply' => true, '--confirm' => true], ['interactive' => true]);
    expect($correct->getStatusCode())->toBe(0)
        ->and($correct->getDisplay())->toContain('status: applied')
        ->and($correct->getDisplay())->toContain('notifications: 20')
        ->and($correct->getDisplay())->toContain('external_delivery: no');
    $this->assertDatabaseCount('notifications', 20);
    $this->assertDatabaseCount('synthetic_dataset_notifications', 20);
    expect(DB::table('synthetic_datasets')->where('id', $dataset['dataset_id'])->value('expected_notification_count'))->toBe(20);
    foreach ($students as $student) {
        expect(NotificationModel::where('user_id', $student->id)->count())->toBe(4);
    }
    $notices = NotificationModel::query()->orderBy('id')->get();
    expect($notices)->toHaveCount(20);
    foreach ($notices as $notification) {
        expect($notification->admin_id)->toBeNull()
            ->and($notification->task_id)->toBeNull()
            ->and($notification->broadcast_id)->toBeNull()
            ->and($notification->notification_type)->toBe('admin')
            ->and($notification->message)->toContain('Synthetic demo');
        expect(str_starts_with($notification->deduplication_key, 'synthetic-demo:'.$dataset['dataset_id'].':notification:'))->toBeTrue();
        expect($notification->created_at->toDateString() >= '2026-06-01')->toBeTrue()
            ->and($notification->created_at->toDateString() <= '2026-11-30')->toBeTrue();
    }
    $again = $generator->apply();
    expect($again['status'])->toBe('already-applied');
    $this->assertDatabaseCount('notifications', 20);
    $this->assertDatabaseCount('tasks', 170);
    $this->assertDatabaseCount('moods', 720);
    expect(DB::table('tasks')->orderBy('id')->get()->toJson())->toBe($tasksBefore)
        ->and(DB::table('moods')->orderBy('id')->get()->toJson())->toBe($moodsBefore)
        ->and(DB::table('users')->orderBy('id')->get()->toJson())->toBe($usersBefore);
    app(DemoModeSafetyGuard::class)->assertSafe();
    NotificationFacade::assertNothingSent();
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

test('notification generation refuses to adopt unowned notices and dataset cleanup removes only manifested demo notifications', function () {
    [$admin, $students, $dataset] = setupSpsAppliedSyntheticDataset();
    $unowned = $students[0]->notifications()->create([
        'admin_id' => null, 'title' => 'Unowned notice', 'message' => 'Existing non-generator notification',
        'notification_type' => 'admin', 'is_read' => false,
    ]);
    expect(fn () => app(DemoModeSafetyGuard::class)->assertSafe())
        ->toThrow(RuntimeException::class, 'Demo Mode found notifications without active synthetic ownership.');
    expect(fn () => app(SyntheticDemoNotificationGenerator::class)->preview())
        ->toThrow(RuntimeException::class, 'Related notifications include records without exact synthetic dataset ownership.');
    $this->assertDatabaseHas('notifications', ['id' => $unowned->id]);
    $this->assertDatabaseCount('synthetic_dataset_notifications', 0);
    $this->assertDatabaseCount('tasks', 170);
    $this->assertDatabaseCount('moods', 720);

    $unowned->delete();
    app(SyntheticDemoNotificationGenerator::class)->apply();
    $unrelatedAdminNotice = $admin->notifications()->create([
        'admin_id' => null, 'title' => 'Unrelated Admin row', 'message' => 'Must be preserved',
        'notification_type' => 'admin', 'is_read' => false,
    ]);

    $datasetId = $dataset['dataset_id'];
    $preview = app(SyntheticDemoDatasetGenerator::class)->cleanupPreview($datasetId);
    expect($preview['notifications'])->toBe(20)->and($preview['writes'])->toBeFalse();
    $cleanup = app(SyntheticDemoDatasetGenerator::class)->cleanup($datasetId);
    expect($cleanup['notifications_removed'])->toBe(20)->and($cleanup['users_removed'])->toBe(0);
    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseHas('notifications', ['id' => $unrelatedAdminNotice->id, 'message' => 'Must be preserved']);
    $this->assertDatabaseCount('synthetic_dataset_notifications', 0);
    $this->assertDatabaseCount('tasks', 0);
    $this->assertDatabaseCount('moods', 0);
    expect(DB::table('synthetic_datasets')->where('id', $datasetId)->value('status'))->toBe('cleaned');
});

test('notification ownership migration refuses rollback while generated notifications exist', function () {
    [, , $dataset] = setupSpsAppliedSyntheticDataset();
    app(SyntheticDemoNotificationGenerator::class)->apply();
    $migration = require database_path('migrations/2026_12_16_000000_add_synthetic_demo_notification_ownership.php');

    expect(fn () => $migration->down())->toThrow(LogicException::class, 'Clean all manifested synthetic notifications');
    $this->assertDatabaseCount('notifications', 20);
    $this->assertDatabaseCount('synthetic_dataset_notifications', 20);
    expect(DB::table('synthetic_datasets')->where('id', $dataset['dataset_id'])->value('status'))->toBe('active');
});

test('ordinary notification creation remains available when Demo Mode is off and report exports keep synthetic labels', function () {
    [$admin, $students] = setupSpsSyntheticNotificationAccounts();
    config(['demo_mode.enabled' => false]);
    $this->actingAs($admin)->post(route('admin.notifications.store'), [
        'recipient_type' => 'student', 'user_id' => $students[0]->id,
        'title' => 'Regular notice', 'message' => 'Ordinary application notification.',
    ])->assertRedirect(route('admin.notifications.index'));
    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseCount('synthetic_dataset_notifications', 0);

    config(['demo_mode.enabled' => true]);
    $book = app(AdminReportWorkbook::class)->build([
        'title' => 'Overall Student Report', 'students' => 5, 'participants' => 0,
        'participation_percentage' => 0, 'mood_entries' => 0,
        'tasks' => ['total' => 0, 'completed' => 0, 'pending' => 0, 'completion_percentage' => 0],
        'filters' => ['start_date' => '2026-06-01', 'end_date' => '2026-11-30', 'programme' => '', 'course' => '', 'semester' => ''],
        'timezone' => 'Asia/Kuala_Lumpur', 'generated_at' => '2026-12-15',
        'definitions' => ['tasks' => 'Task definition'],
        'distribution' => [],
    ]);
    expect($book->getProperties()->getTitle())->toContain('DEMO DATA — SYNTHETIC ONLY');
});

test('Admin notifications in Demo Mode stay dataset-owned and do not block student access', function () {
    [$admin, $students, $dataset] = setupSpsAppliedSyntheticDataset();

    $send = fn (string $title) => $this->actingAs($admin)->post(route('admin.notifications.store'), [
        'recipient_type' => 'student', 'user_id' => $students[0]->id,
        'title' => $title, 'message' => 'Synthetic presentation notice.',
    ])->assertRedirect(route('admin.notifications.index'));

    $send('Admin notice before generated notices');
    app(DemoModeSafetyGuard::class)->assertSafe();
    expect(app(SyntheticDemoNotificationGenerator::class)->preview()['status'])->toBe('dry-run');

    $generated = app(SyntheticDemoNotificationGenerator::class)->apply();
    expect($generated['notifications'])->toBe(20)
        ->and(DB::table('synthetic_datasets')->where('id', $dataset['dataset_id'])->value('expected_notification_count'))->toBe(21);

    $send('Admin notice after generated notices');
    app(DemoModeSafetyGuard::class)->assertSafe();
    expect(app(SyntheticDemoNotificationGenerator::class)->preview()['status'])->toBe('already-applied');

    $this->post(route('logout'))->assertRedirect('/');
    $this->post(route('login'), ['email' => $students[0]->email, 'password' => 'password'])
        ->assertRedirect(route('moods.create'));
    $this->get(route('dashboard'))->assertRedirect(route('moods.create'));
    $this->get(route('moods.create'))->assertOk();
    $this->post(route('moods.store'), ['mood' => 'Happy'])->assertRedirect(route('dashboard'));
    $this->get(route('profile.edit'))->assertOk()->assertSee('My Profile');
    $this->get(route('notifications.index'))->assertOk()
        ->assertSee('Admin notice before generated notices')
        ->assertSee('Admin notice after generated notices');

    $cleanupPreview = app(SyntheticDemoDatasetGenerator::class)->cleanupPreview($dataset['dataset_id']);
    expect($cleanupPreview['notifications'])->toBe(22)->and($cleanupPreview['writes'])->toBeFalse();
    $cleanup = app(SyntheticDemoDatasetGenerator::class)->cleanup($dataset['dataset_id']);
    expect($cleanup['notifications_removed'])->toBe(22);
    $this->assertDatabaseCount('notifications', 0);
    $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => 'admin']);
    $this->assertDatabaseHas('users', ['id' => $students[0]->id, 'role' => 'student']);
});
