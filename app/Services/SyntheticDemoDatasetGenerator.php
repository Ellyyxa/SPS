<?php

namespace App\Services;

use App\Models\Mood;
use App\Models\Notification;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class SyntheticDemoDatasetGenerator
{
    public const DATASET_KEY = 'sps-six-month-synthetic-v1';

    public const DATASET_NAME = 'SPS six-month synthetic demonstration dataset';

    public const SEED = 20261215;

    public const TASK_COUNT = 170;

    public const MOOD_COUNT = 720;

    private const PROGRAMMES = ['SVM', 'DVM'];

    private const COURSES = ['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK'];

    private const SEMESTERS = ['1', '2', '3', '4'];

    private const MOODS = ['Happy', 'Neutral', 'Sad', 'Stress', 'Angry'];

    /** @return array<string, mixed> */
    public function preview(): array
    {
        $students = $this->assertEnvironmentAndStudents();
        $existing = DB::table('synthetic_datasets')->where('dataset_key', self::DATASET_KEY)->first();

        if ($existing?->status === 'active') {
            $students = $this->assertManifestUsers($existing);
            $records = $this->assertManifestRecords($existing, $students);
            $this->assertNotificationManifest($existing, $students);
            $this->assertNoUnmanifestedActivity($students, $records);
            $this->assertNoSideEffects($students, (string) $existing->id);

            return $this->summary((string) $existing->id, 'already-applied', $students);
        }

        if ($existing) {
            throw new RuntimeException('This dataset was already cleaned and cannot be reapplied.');
        }

        $this->assertNoExistingActivity($students);

        $plan = $this->plannedSummary($students);

        return [
            'status' => 'dry-run',
            'dataset_key' => self::DATASET_KEY,
            'window' => ['2026-06-01', '2026-11-30'],
            'students' => array_map(fn (User $user) => $user->student_id, $students),
            'tasks' => self::TASK_COUNT,
            'moods' => self::MOOD_COUNT,
            'counts_by_student' => $plan['student'],
            'counts_by_month' => $plan['month'],
            'counts_by_mood' => $plan['mood'],
            'counts_by_task_status' => $plan['task_status'],
            'writes' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function apply(): array
    {
        if (! config('demo_mode.enabled')) {
            throw new RuntimeException('Synthetic data generation requires SPS_DEMO_MODE=true.');
        }

        $preview = $this->preview();
        if ($preview['status'] === 'already-applied') {
            return $preview;
        }

        $students = $this->assertEnvironmentAndStudents();
        $id = (string) Str::uuid();
        $now = now();
        $taskIds = [];
        $moodIds = [];

        DB::transaction(function () use ($students, $id, $now, &$taskIds, &$moodIds): void {
            $freshStudents = $this->assertEnvironmentAndStudents();
            if (array_map(fn (User $student) => (int) $student->id, $freshStudents)
                !== array_map(fn (User $student) => (int) $student->id, $students)) {
                throw new RuntimeException('Synthetic account ownership changed before apply.');
            }
            $this->assertNoExistingActivity($freshStudents);

            DB::table('synthetic_datasets')->insert([
                'id' => $id,
                'dataset_key' => self::DATASET_KEY,
                'name' => self::DATASET_NAME,
                'seed' => self::SEED,
                'expected_task_count' => self::TASK_COUNT,
                'expected_mood_count' => self::MOOD_COUNT,
                'status' => 'active',
                'applied_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($students as $studentIndex => $student) {
                DB::table('synthetic_dataset_users')->insert([
                    'dataset_id' => $id,
                    'user_id' => $student->id,
                    'student_id' => $student->student_id,
                ]);

                foreach ($this->moodRows($student, $studentIndex, $id, $now) as $row) {
                    $mood = Mood::create($row);
                    $moodIds[] = (int) $mood->getKey();
                    DB::table('synthetic_dataset_records')->insert([
                        'dataset_id' => $id, 'record_type' => 'mood', 'record_id' => $mood->id,
                        'user_id' => $student->id, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }

                foreach ($this->taskRows($student, $studentIndex, $id, $now) as $row) {
                    $task = Task::create($row);
                    $taskIds[] = (int) $task->getKey();
                    DB::table('synthetic_dataset_records')->insert([
                        'dataset_id' => $id, 'record_type' => 'task', 'record_id' => $task->id,
                        'user_id' => $student->id, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            if (count($taskIds) !== self::TASK_COUNT || count($moodIds) !== self::MOOD_COUNT) {
                throw new RuntimeException('Generated record counts did not match the reviewed plan.');
            }
        });

        return $this->summary($id, 'applied', $students);
    }

    /** @return array<string, mixed> */
    public function cleanupPreview(string $datasetId): array
    {
        $dataset = $this->activeDataset($datasetId);
        $students = $this->assertManifestUsers($dataset);
        $records = $this->assertManifestRecords($dataset, $students);
        $notificationIds = $this->assertNotificationManifest($dataset, $students);
        $this->assertNoUnmanifestedActivity($students, $records);
        $this->assertNoSideEffects($students, (string) $dataset->id);

        return [
            'status' => 'cleanup-dry-run',
            'dataset_id' => $dataset->id,
            'tasks' => count($records['task']),
            'moods' => count($records['mood']),
            'notifications' => count($notificationIds),
            'writes' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function cleanup(string $datasetId): array
    {
        if (! config('demo_mode.enabled')) {
            throw new RuntimeException('Synthetic cleanup requires SPS_DEMO_MODE=true.');
        }

        $preview = $this->cleanupPreview($datasetId);
        $dataset = $this->activeDataset($datasetId);
        $students = $this->assertManifestUsers($dataset);
        $records = $this->assertManifestRecords($dataset, $students);
        $notificationIds = $this->assertNotificationManifest($dataset, $students);

        DB::transaction(function () use ($dataset, $students, $records, $notificationIds): void {
            // Recheck under the transaction immediately before deleting exact manifest IDs.
            $freshNotificationIds = $this->assertNotificationManifest($dataset, $students);
            if ($freshNotificationIds !== $notificationIds) {
                throw new RuntimeException('Synthetic notification ownership changed before cleanup.');
            }
            $this->assertNoSideEffects($students, (string) $dataset->id);
            $this->assertNoUnmanifestedActivity($students, $records);

            Notification::whereIn('id', $notificationIds)->delete();
            DB::table('moods')->whereIn('id', $records['mood'])->delete();
            DB::table('tasks')->whereIn('id', $records['task'])->delete();
            DB::table('synthetic_datasets')->where('id', $dataset->id)->update([
                'status' => 'cleaned', 'cleaned_at' => now(), 'updated_at' => now(),
            ]);
        });

        return [
            'status' => 'cleaned', 'dataset_id' => $dataset->id,
            'tasks_removed' => $preview['tasks'], 'moods_removed' => $preview['moods'],
            'notifications_removed' => $preview['notifications'],
            'users_removed' => 0,
        ];
    }

    /** @return array<string, mixed> */
    public function officialReadiness(): array
    {
        $schema = DB::getSchemaBuilder();
        $ownershipSchemaAvailable = collect(['synthetic_datasets', 'synthetic_dataset_users', 'synthetic_dataset_records', 'synthetic_dataset_notifications'])
            ->every(fn ($table) => $schema->hasTable($table))
            && $schema->hasColumn('synthetic_datasets', 'expected_notification_count')
            && $schema->hasColumn('tasks', 'synthetic_dataset_id')
            && $schema->hasColumn('moods', 'synthetic_dataset_id');
        $active = $schema->hasTable('synthetic_datasets')
            ? DB::table('synthetic_datasets')->where('status', 'active')->count() : 0;
        $configuredIds = $this->studentIds();
        $remainingStudents = User::whereIn('student_id', $configuredIds)->count();
        $remainingAdminCount = User::where('role', 'admin')->where('account_status', User::ACCOUNT_ACTIVE)->whereNotNull('email_verified_at')->count();
        $remainingActivity = ($schema->hasColumn('tasks', 'synthetic_dataset_id') ? Task::whereNotNull('synthetic_dataset_id')->count() : 0)
            + ($schema->hasColumn('moods', 'synthetic_dataset_id') ? Mood::whereNotNull('synthetic_dataset_id')->count() : 0);
        $officialSafe = true;
        try {
            app(DemoModeSafetyGuard::class)->assertOfficialSafe();
        } catch (RuntimeException) {
            $officialSafe = false;
        }
        $ready = $ownershipSchemaAvailable && $officialSafe && $active === 0 && $remainingStudents === 0 && $remainingAdminCount > 0 && $remainingActivity === 0;

        return [
            'status' => $ready ? 'ready-for-separate-review' : 'blocked',
            'active_datasets' => $active,
            'configured_synthetic_students_remaining' => $remainingStudents,
            'authorized_active_admins' => $remainingAdminCount,
            'synthetic_activity_remaining' => $remainingActivity,
            'ownership_schema_available' => $ownershipSchemaAvailable,
            'demo_mode_changed' => false,
        ];
    }

    /** Aggregate-only, read-only check for pre-existing activity on the reserved accounts. */
    public function existingActivityPreflight(): array
    {
        $ids = $this->studentIds();
        $userIds = DB::table('users')->whereIn('student_id', $ids)->pluck('id')->all();
        $counts = [];
        foreach (['tasks', 'moods'] as $table) {
            $query = DB::table($table);
            $total = $userIds === [] ? 0 : (clone $query)->whereIn('user_id', $userIds)->count();
            $hasOwnership = DB::getSchemaBuilder()->hasColumn($table, 'synthetic_dataset_id');
            $tagged = $hasOwnership && $userIds !== []
                ? (clone $query)->whereIn('user_id', $userIds)->whereNotNull('synthetic_dataset_id')->count()
                : 0;
            $counts[$table] = [
                'total_for_reserved_accounts' => $total,
                'tagged' => $tagged,
                'untagged' => $total - $tagged,
                'ownership_column_available' => $hasOwnership,
            ];
        }

        return [
            'status' => ($counts['tasks']['total_for_reserved_accounts'] + $counts['moods']['total_for_reserved_accounts']) === 0
                ? 'clear-for-separate-review' : 'existing-activity-requires-reconciliation-review',
            'reserved_accounts_found' => count($userIds),
            'activity' => $counts,
            'writes' => false,
            'personal_data_returned' => false,
            'apply_allowed' => false,
        ];
    }

    /** @return list<User> */
    private function assertEnvironmentAndStudents(): array
    {
        if (! config('demo_mode.enabled')) {
            throw new RuntimeException('Synthetic data generation requires SPS_DEMO_MODE=true.');
        }

        foreach (['synthetic_datasets', 'synthetic_dataset_users', 'synthetic_dataset_records', 'synthetic_dataset_notifications'] as $table) {
            if (! DB::getSchemaBuilder()->hasTable($table)) {
                throw new RuntimeException('Synthetic dataset manifest migration is required before generation.');
            }
        }

        $ids = $this->studentIds();
        if (count($ids) !== 5 || count(array_unique($ids)) !== 5 || ! collect($ids)->every(fn ($id) => preg_match('/^BKV0425KA90[1-5]$/', $id) === 1)) {
            throw new RuntimeException('Configured synthetic student allowlist is invalid.');
        }

        $students = User::whereIn('student_id', $ids)->orderBy('student_id')->get();
        if ($students->count() !== 5 || User::count() !== 6 || User::where('role', 'admin')->count() !== 1 || User::where('role', 'student')->count() !== 5) {
            throw new RuntimeException('Expected exactly one Admin and the five configured synthetic students.');
        }

        $admin = User::where('role', 'admin')->sole();
        if (! $admin->hasActiveAccount() || ! $admin->hasVerifiedEmail()) {
            throw new RuntimeException('The authorized Admin failed safe eligibility checks.');
        }

        foreach ($students as $student) {
            $email = strtolower((string) $student->email);
            if ($student->role !== 'student' || ! $student->hasActiveAccount() || ! $student->hasVerifiedEmail()
                || filter_var($email, FILTER_VALIDATE_EMAIL) === false
                || strtolower((string) substr(strrchr($email, '@') ?: '', 1)) !== 'example.com'
                || ! in_array($student->programme, self::PROGRAMMES, true)
                || ! in_array($student->course, self::COURSES, true)
                || ! in_array((string) $student->semester, self::SEMESTERS, true)) {
                throw new RuntimeException('A configured synthetic account failed its safe eligibility checks.');
            }
        }

        return $students->all();
    }

    /** @return list<string> */
    private function studentIds(): array
    {
        return array_values((array) config('demo_mode.student_ids', []));
    }

    /** @param list<User> $students */
    private function assertNoExistingActivity(array $students): void
    {
        $ids = array_map(fn (User $user) => $user->id, $students);
        if (Task::query()->exists() || Mood::query()->exists()) {
            throw new RuntimeException('Existing task or mood activity is not owned by this generator; refusing to adopt or overwrite it.');
        }
        $this->assertNoSideEffects($students);
    }

    /** @param list<User> $students */
    private function assertNoSideEffects(array $students, ?string $datasetId = null): void
    {
        $ids = array_map(fn (User $user) => $user->id, $students);
        foreach ([
            'gamification_profiles' => 'user_id',
            'xp_transactions' => 'user_id', 'gamification_streak_days' => 'user_id',
            'user_achievements' => 'user_id',
        ] as $table => $column) {
            if (! DB::getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            $query = DB::table($table);
            if ($column !== null) {
                $query->whereIn($column, $ids);
            }
            if ($query->exists()) {
                throw new RuntimeException('Related notifications, gamification or reminder side effects exist; refusing cleanup or generation.');
            }
        }

        if (! DB::getSchemaBuilder()->hasTable('synthetic_dataset_notifications')) {
            throw new RuntimeException('Synthetic notification ownership migration is required.');
        }
        $ownedNotificationIds = $datasetId === null
            ? []
            : DB::table('synthetic_dataset_notifications')->where('dataset_id', $datasetId)->orderBy('notification_id')->pluck('notification_id')->map(fn ($id) => (int) $id)->all();
        $actualNotificationIds = Notification::whereIn('user_id', $ids)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($actualNotificationIds !== $ownedNotificationIds) {
            throw new RuntimeException('Related notifications include records without exact synthetic dataset ownership.');
        }

        if (DB::getSchemaBuilder()->hasTable('task_reminder_email_deliveries')) {
            $hasDelivery = DB::table('task_reminder_email_deliveries')
                ->join('notifications', 'notifications.id', '=', 'task_reminder_email_deliveries.notification_id')
                ->whereIn('notifications.user_id', $ids)
                ->exists();
            if ($hasDelivery) {
                throw new RuntimeException('Related notifications, gamification or reminder side effects exist; refusing cleanup or generation.');
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function moodRows(User $student, int $studentIndex, string $datasetId, mixed $now): array
    {
        $rows = [];
        $patterns = [
            ['Happy', 'Happy', 'Happy', 'Neutral', 'Happy', 'Sad'],
            ['Stress', 'Stress', 'Neutral', 'Stress', 'Sad', 'Happy'],
            ['Neutral', 'Neutral', 'Happy', 'Neutral', 'Stress', 'Sad'],
            ['Sad', 'Sad', 'Neutral', 'Stress', 'Sad', 'Happy'],
            ['Happy', 'Stress', 'Angry', 'Neutral', 'Sad', 'Happy'],
        ];
        $pattern = $patterns[$studentIndex];
        $ordinal = 0;

        for ($month = 6; $month <= 11; $month++) {
            $dates = [];
            for ($day = 1; $day <= 28; $day++) {
                $date = sprintf('2026-%02d-%02d', $month, $day);
                $dates[] = $date;
            }
            usort($dates, fn ($a, $b) => strcmp(
                hash('sha256', self::SEED.'|'.$student->student_id.'|'.$month.'|'.$a),
                hash('sha256', self::SEED.'|'.$student->student_id.'|'.$month.'|'.$b)
            ));
            $dates = array_slice($dates, 0, 24);
            sort($dates);
            foreach ($dates as $date) {
                $mood = $pattern[($ordinal + $month) % count($pattern)];
                if (! in_array($mood, self::MOODS, true)) {
                    throw new RuntimeException('Generated mood category is invalid.');
                }
                $rows[] = [
                    'user_id' => $student->id, 'mood' => $mood,
                    'synthetic_dataset_id' => $datasetId,
                    'note' => 'Synthetic demonstration entry. Not a real self-reported emotion.',
                    'date' => $date, 'created_at' => $now, 'updated_at' => $now,
                ];
                $ordinal++;
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function taskRows(User $student, int $studentIndex, string $datasetId, mixed $now): array
    {
        $rows = [];
        $priorities = ['Low', 'Medium', 'High'];
        for ($index = 1; $index <= 34; $index++) {
            $month = 6 + (($index + $studentIndex) % 6);
            $day = 1 + (hexdec(substr(hash('sha256', self::SEED.'|'.$student->student_id.'|task|'.$index), 0, 6)) % 28);
            $dueDate = CarbonImmutable::create(2026, $month, $day, 12, 0, 0, 'Asia/Kuala_Lumpur');
            $priority = $priorities[($index + $studentIndex) % count($priorities)];
            $difficulty = 1 + (($index + $studentIndex) % 3);
            $daysLeft = now()->startOfDay()->diffInDays($dueDate, false);
            $score = ($daysLeft <= 1 ? 50 : ($daysLeft <= 3 ? 30 : 10))
                + match ($priority) { 'High' => 30, 'Medium' => 20, default => 10 }
                + ($difficulty * 10);

            $rows[] = [
                'user_id' => $student->id,
                'synthetic_dataset_id' => $datasetId,
                'title' => sprintf('Synthetic study task %02d', $index),
                'description' => 'Generated demonstration workload. This task is synthetic and not an official student assignment.',
                'due_date' => $dueDate->toDateString(),
                'priority' => $priority,
                'status' => $index % 5 === 0 ? 'Pending' : 'Completed',
                'difficulty' => $difficulty,
                'priority_score' => $score,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }

    private function activeDataset(string $datasetId): object
    {
        $dataset = DB::table('synthetic_datasets')->where('id', $datasetId)->first();
        if (! $dataset || $dataset->status !== 'active') {
            throw new RuntimeException('The requested active synthetic dataset was not found.');
        }

        return $dataset;
    }

    /** @return list<User> */
    private function assertManifestUsers(object $dataset): array
    {
        $students = User::whereIn('student_id', $this->studentIds())->orderBy('student_id')->get();
        $manifest = DB::table('synthetic_dataset_users')->where('dataset_id', $dataset->id)->orderBy('student_id')->get();
        if ($students->count() !== 5 || $manifest->count() !== 5) {
            throw new RuntimeException('Synthetic dataset account manifest no longer matches the configured accounts.');
        }
        foreach ($students as $index => $student) {
            $row = $manifest[$index];
            if ((int) $row->user_id !== (int) $student->id || $row->student_id !== $student->student_id) {
                throw new RuntimeException('Synthetic dataset account ownership changed; refusing cleanup.');
            }
            $email = strtolower((string) $student->email);
            $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
            if ($student->role !== 'student' || ! $student->hasActiveAccount() || ! $student->hasVerifiedEmail()
                || filter_var($email, FILTER_VALIDATE_EMAIL) === false || $domain !== 'example.com') {
                throw new RuntimeException('Synthetic dataset student identity changed; refusing cleanup.');
            }
        }

        return $students->all();
    }

    /** @param list<User> $students
     *  @return array{task: list<int>, mood: list<int>}
     */
    private function assertManifestRecords(object $dataset, array $students): array
    {
        $rows = DB::table('synthetic_dataset_records')->where('dataset_id', $dataset->id)->orderBy('record_type')->orderBy('record_id')->get();
        $records = ['task' => [], 'mood' => []];
        $owners = collect($students)->keyBy('id');
        foreach ($rows as $row) {
            if (! isset($records[$row->record_type]) || ! isset($owners[(int) $row->user_id])) {
                throw new RuntimeException('Synthetic record manifest contains an unexpected type or owner.');
            }
            $table = $row->record_type === 'task' ? 'tasks' : 'moods';
            $record = DB::table($table)->where('id', $row->record_id)->first();
            if (! $record || (int) $record->user_id !== (int) $row->user_id || $record->synthetic_dataset_id !== $dataset->id) {
                throw new RuntimeException('A manifested synthetic record is missing or has a changed owner.');
            }
            $records[$row->record_type][] = (int) $row->record_id;
        }

        if (count($records['task']) !== (int) $dataset->expected_task_count || count($records['mood']) !== (int) $dataset->expected_mood_count) {
            throw new RuntimeException('Synthetic record manifest counts do not match; refusing partial cleanup.');
        }

        return $records;
    }

    /** @param list<User> $students
     *  @return list<int>
     */
    private function assertNotificationManifest(object $dataset, array $students): array
    {
        if (! DB::getSchemaBuilder()->hasTable('synthetic_dataset_notifications')
            || ! DB::getSchemaBuilder()->hasColumn('synthetic_datasets', 'expected_notification_count')) {
            throw new RuntimeException('Synthetic notification ownership migration is required.');
        }

        $rows = DB::table('synthetic_dataset_notifications')->where('dataset_id', $dataset->id)->orderBy('notification_id')->get();
        $expected = (int) $dataset->expected_notification_count;
        if (! in_array($expected, [0, SyntheticDemoNotificationGenerator::NOTIFICATION_COUNT], true)
            || $rows->count() !== $expected) {
            throw new RuntimeException('Synthetic notification ownership manifest count does not match.');
        }

        $allowedUsers = collect($students)->keyBy(fn (User $student) => (int) $student->id);
        $ids = [];
        foreach ($rows as $row) {
            $notification = Notification::find($row->notification_id);
            $prefix = 'synthetic-demo:'.$dataset->id.':notification:';
            if (! isset($allowedUsers[(int) $row->user_id]) || ! $notification
                || (int) $notification->user_id !== (int) $row->user_id
                || $notification->admin_id !== null
                || $notification->task_id !== null
                || $notification->broadcast_id !== null
                || $notification->notification_type !== 'admin'
                || ! str_starts_with((string) $notification->deduplication_key, $prefix)) {
                throw new RuntimeException('Synthetic notification ownership contains an unexpected record or recipient.');
            }
            $ids[] = (int) $notification->id;
        }

        return $ids;
    }

    /** @param list<User> $students
     *  @param array{task: list<int>, mood: list<int>} $records
     */
    private function assertNoUnmanifestedActivity(array $students, array $records): void
    {
        $ids = array_map(fn (User $user) => $user->id, $students);
        $taskIds = Task::whereIn('user_id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $moodIds = Mood::whereIn('user_id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($taskIds);
        sort($moodIds);
        sort($records['task']);
        sort($records['mood']);
        if ($taskIds !== $records['task'] || $moodIds !== $records['mood']) {
            throw new RuntimeException('Unmanifested activity exists for a target account; refusing cleanup.');
        }
    }

    /** @param list<User> $students
     *  @return array<string, mixed>
     */
    private function summary(string $id, string $status, array $students): array
    {
        $records = DB::table('synthetic_dataset_records')->where('dataset_id', $id)->get()->groupBy('record_type');
        $studentByUserId = DB::table('synthetic_dataset_users')->where('dataset_id', $id)->pluck('student_id', 'user_id')->all();
        $studentCounts = [];
        $monthCounts = [];
        $moodCounts = array_fill_keys(self::MOODS, 0);
        $taskStatusCounts = ['Completed' => 0, 'Pending' => 0];
        foreach (DB::table('tasks')->where('synthetic_dataset_id', $id)->get(['user_id', 'due_date', 'status']) as $task) {
            $studentId = $studentByUserId[$task->user_id] ?? 'unmapped';
            $studentCounts[$studentId] ??= ['tasks' => 0, 'moods' => 0];
            $studentCounts[$studentId]['tasks']++;
            $month = substr((string) $task->due_date, 0, 7);
            $monthCounts[$month] ??= ['tasks' => 0, 'moods' => 0];
            $monthCounts[$month]['tasks']++;
            $taskStatusCounts[$task->status] = ($taskStatusCounts[$task->status] ?? 0) + 1;
        }
        foreach (DB::table('moods')->where('synthetic_dataset_id', $id)->get(['user_id', 'date', 'mood']) as $mood) {
            $studentId = $studentByUserId[$mood->user_id] ?? 'unmapped';
            $studentCounts[$studentId] ??= ['tasks' => 0, 'moods' => 0];
            $studentCounts[$studentId]['moods']++;
            $month = substr((string) $mood->date, 0, 7);
            $monthCounts[$month] ??= ['tasks' => 0, 'moods' => 0];
            $monthCounts[$month]['moods']++;
            $moodCounts[$mood->mood] = ($moodCounts[$mood->mood] ?? 0) + 1;
        }
        ksort($studentCounts);
        ksort($monthCounts);

        return [
            'status' => $status,
            'dataset_id' => $id,
            'label' => 'DEMO DATA — SYNTHETIC ONLY',
            'students' => array_map(fn (User $user) => $user->student_id, $students),
            'tasks' => $records->get('task', collect())->count(),
            'moods' => $records->get('mood', collect())->count(),
            'notifications' => DB::table('synthetic_dataset_notifications')->where('dataset_id', $id)->count(),
            'counts_by_student' => $studentCounts,
            'counts_by_month' => $monthCounts,
            'counts_by_mood' => $moodCounts,
            'counts_by_task_status' => $taskStatusCounts,
            'writes' => $status === 'applied',
        ];
    }

    /** @param list<User> $students
     *  @return array{student: array<string, array{tasks: int, moods: int}>, month: array<string, array{tasks: int, moods: int}>, mood: array<string, int>, task_status: array<string, int>}
     */
    private function plannedSummary(array $students): array
    {
        $summary = ['student' => [], 'month' => [], 'mood' => array_fill_keys(self::MOODS, 0), 'task_status' => ['Completed' => 0, 'Pending' => 0]];
        foreach ($students as $index => $student) {
            $summary['student'][$student->student_id] = ['tasks' => 0, 'moods' => 0];
            foreach ($this->moodRows($student, $index, 'dry-run', now()) as $row) {
                $month = substr($row['date'], 0, 7);
                $summary['month'][$month] ??= ['tasks' => 0, 'moods' => 0];
                $summary['month'][$month]['moods']++;
                $summary['student'][$student->student_id]['moods']++;
                $summary['mood'][$row['mood']]++;
            }
            foreach ($this->taskRows($student, $index, 'dry-run', now()) as $row) {
                $month = substr($row['due_date'], 0, 7);
                $summary['month'][$month] ??= ['tasks' => 0, 'moods' => 0];
                $summary['month'][$month]['tasks']++;
                $summary['student'][$student->student_id]['tasks']++;
                $summary['task_status'][$row['status']]++;
            }
        }
        ksort($summary['student']);
        ksort($summary['month']);

        return $summary;
    }
}
