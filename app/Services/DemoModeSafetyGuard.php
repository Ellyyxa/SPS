<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class DemoModeSafetyGuard
{
    public function reportsAreSafe(): bool
    {
        try {
            config('demo_mode.enabled') ? $this->assertSafe() : $this->assertOfficialSafe();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Refuse official data views while reserved demo accounts or synthetic activity remain. */
    public function assertOfficialSafe(): void
    {
        $db = app('db');
        $schema = $db->getSchemaBuilder();
        $studentIds = array_values((array) config('demo_mode.student_ids', []));
        $targetUserIds = $db->table('users')->whereIn('student_id', $studentIds)->pluck('id')->all();
        $syntheticAccountsRemain = $targetUserIds !== [];
        $taggedActivity = 0;
        $targetActivity = 0;
        foreach (['tasks', 'moods'] as $table) {
            if (! $schema->hasTable($table)) {
                continue;
            }
            $query = $db->table($table);
            if ($targetUserIds !== []) {
                $targetActivity += (clone $query)->whereIn('user_id', $targetUserIds)->count();
            }
            if ($schema->hasColumn($table, 'synthetic_dataset_id')) {
                $taggedActivity += (clone $query)->whereNotNull('synthetic_dataset_id')->count();
            }
        }

        $activeDataset = $schema->hasTable('synthetic_datasets')
            && $db->table('synthetic_datasets')->where('status', 'active')->exists();

        if ($syntheticAccountsRemain || $targetActivity > 0 || $taggedActivity > 0 || $activeDataset) {
            throw new RuntimeException('Synthetic demo accounts or activity remain.');
        }

        if (! $schema->hasTable('synthetic_datasets')
            || ! $schema->hasTable('synthetic_dataset_users')
            || ! $schema->hasTable('synthetic_dataset_records')) {
            return;
        }

        $datasetsExist = $db->table('synthetic_datasets')->exists();

        if (! $datasetsExist) {
            return;
        }

        $demoUserIds = $db->table('synthetic_dataset_users')->pluck('user_id')->unique()->all();
        if ($demoUserIds === []) {
            return;
        }

        foreach (['notifications', 'gamification_profiles', 'xp_transactions', 'gamification_streak_days', 'user_achievements'] as $table) {
            if ($schema->hasTable($table) && $db->table($table)->whereIn('user_id', $demoUserIds)->exists()) {
                throw new RuntimeException('Synthetic demo side-effect records remain.');
            }
        }

        if ($schema->hasTable('task_reminder_email_deliveries') && $schema->hasTable('notifications')
            && $db->table('task_reminder_email_deliveries')
                ->join('notifications', 'notifications.id', '=', 'task_reminder_email_deliveries.notification_id')
                ->whereIn('notifications.user_id', $demoUserIds)->exists()) {
            throw new RuntimeException('Synthetic demo reminder records remain.');
        }
    }

    /** Refuse web requests unless every account and activity row belongs to the synthetic demo environment. */
    public function assertSafe(): void
    {
        foreach (['synthetic_datasets', 'synthetic_dataset_users', 'synthetic_dataset_records', 'synthetic_dataset_notifications'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Demo Mode manifest is unavailable.');
            }
        }
        if (! Schema::hasColumn('synthetic_datasets', 'expected_notification_count')) {
            throw new RuntimeException('Demo Mode notification ownership schema is unavailable.');
        }

        $studentIds = array_values((array) config('demo_mode.student_ids', []));
        if (count($studentIds) !== 5 || count(array_unique($studentIds)) !== 5
            || ! collect($studentIds)->every(fn ($id) => preg_match('/^BKV0425KA90[1-5]$/', $id) === 1)) {
            throw new RuntimeException('Demo Mode account allowlist is invalid.');
        }

        $users = User::query()->orderBy('id')->get();
        $students = $users->where('role', 'student')->sortBy('student_id')->values();
        $admins = $users->where('role', 'admin')->values();
        $configured = collect($studentIds)->sort()->values()->all();
        if ($users->count() !== 6 || $students->count() !== 5 || $admins->count() !== 1
            || $students->pluck('student_id')->sort()->values()->all() !== $configured) {
            throw new RuntimeException('Demo Mode contains accounts outside its reviewed synthetic allowlist.');
        }

        foreach ($admins as $admin) {
            if (! $admin->hasActiveAccount() || ! $admin->hasVerifiedEmail()) {
                throw new RuntimeException('Demo Mode authorized Admin eligibility check failed.');
            }
        }
        foreach ($students as $user) {
            $domain = strtolower((string) substr(strrchr((string) $user->email, '@') ?: '', 1));
            if (! $user->hasActiveAccount() || ! $user->hasVerifiedEmail() || $domain !== 'example.com') {
                throw new RuntimeException('Demo Mode account eligibility check failed.');
            }
        }

        $active = DB::table('synthetic_datasets')->where('status', 'active')->get();
        if ($active->count() > 1) {
            throw new RuntimeException('Demo Mode permits only one active synthetic dataset.');
        }
        foreach ($active as $dataset) {
            if ($dataset->dataset_key !== SyntheticDemoDatasetGenerator::DATASET_KEY) {
                throw new RuntimeException('Demo Mode dataset key is not on the reviewed allowlist.');
            }
            $manifestUsers = DB::table('synthetic_dataset_users')->where('dataset_id', $dataset->id)->orderBy('student_id')->get();
            $current = $students->keyBy('student_id');
            if ($manifestUsers->count() !== 5) {
                throw new RuntimeException('Demo Mode dataset ownership manifest is incomplete.');
            }
            foreach ($manifestUsers as $manifestUser) {
                $user = $current->get($manifestUser->student_id);
                if (! $user || (int) $manifestUser->user_id !== (int) $user->id) {
                    throw new RuntimeException('Demo Mode account ownership manifest does not match.');
                }
            }

            foreach (['task' => (int) $dataset->expected_task_count, 'mood' => (int) $dataset->expected_mood_count] as $type => $expected) {
                $manifest = DB::table('synthetic_dataset_records')->where('dataset_id', $dataset->id)->where('record_type', $type)->count();
                $table = $type === 'task' ? 'tasks' : 'moods';
                $owned = DB::table('synthetic_dataset_records as records')
                    ->join($table, $table.'.id', '=', 'records.record_id')
                    ->where('records.dataset_id', $dataset->id)
                    ->where('records.record_type', $type)
                    ->join('synthetic_dataset_users as dataset_users', function ($join) {
                        $join->on('dataset_users.dataset_id', '=', 'records.dataset_id')
                            ->on('dataset_users.user_id', '=', 'records.user_id');
                    })
                    ->whereColumn($table.'.user_id', 'records.user_id')
                    ->where($table.'.synthetic_dataset_id', $dataset->id)
                    ->count();
                if ($manifest !== $expected || $owned !== $expected) {
                    throw new RuntimeException('Demo Mode activity does not match its exact ownership manifest.');
                }
            }

            $notificationRows = DB::table('synthetic_dataset_notifications')
                ->where('dataset_id', $dataset->id)->orderBy('notification_id')->get();
            $expectedNotifications = (int) $dataset->expected_notification_count;
            if (! in_array($expectedNotifications, [0, SyntheticDemoNotificationGenerator::NOTIFICATION_COUNT], true)
                || $notificationRows->count() !== $expectedNotifications) {
                throw new RuntimeException('Demo Mode notification manifest count does not match.');
            }
            foreach ($notificationRows as $row) {
                $notification = DB::table('notifications')->where('id', $row->notification_id)->first();
                $manifestUser = DB::table('synthetic_dataset_users')
                    ->where('dataset_id', $dataset->id)->where('user_id', $row->user_id)->exists();
                $keyPrefix = 'synthetic-demo:'.$dataset->id.':notification:';
                if (! $notification || ! $manifestUser || (int) $notification->user_id !== (int) $row->user_id
                    || $notification->admin_id !== null || $notification->task_id !== null
                    || $notification->broadcast_id !== null || $notification->notification_type !== 'admin'
                    || ! str_starts_with((string) $notification->deduplication_key, $keyPrefix)) {
                    throw new RuntimeException('Demo Mode notification ownership manifest does not match its records.');
                }
            }
        }

        foreach (['tasks' => 'task', 'moods' => 'mood'] as $table => $type) {
            $total = DB::table($table)->count();
            $owned = DB::table('synthetic_dataset_records as records')
                ->join($table, $table.'.id', '=', 'records.record_id')
                ->join('synthetic_datasets as datasets', 'datasets.id', '=', 'records.dataset_id')
                ->where('datasets.status', 'active')
                ->where('records.record_type', $type)
                ->join('synthetic_dataset_users as dataset_users', function ($join) {
                    $join->on('dataset_users.dataset_id', '=', 'records.dataset_id')
                        ->on('dataset_users.user_id', '=', 'records.user_id');
                })
                ->whereColumn($table.'.user_id', 'records.user_id')
                ->whereColumn($table.'.synthetic_dataset_id', 'records.dataset_id')
                ->count();
            if ($total !== $owned) {
                throw new RuntimeException('Demo Mode found activity without active synthetic ownership.');
            }
        }

        $syntheticStudentUserIds = $students->pluck('id')->all();
        $actualNotificationIds = DB::table('notifications')->whereIn('user_id', $syntheticStudentUserIds)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ownedNotificationIds = DB::table('synthetic_dataset_notifications as owned')
            ->join('synthetic_datasets as datasets', 'datasets.id', '=', 'owned.dataset_id')
            ->where('datasets.status', 'active')->orderBy('owned.notification_id')
            ->pluck('owned.notification_id')->map(fn ($id) => (int) $id)->all();
        if ($actualNotificationIds !== $ownedNotificationIds) {
            throw new RuntimeException('Demo Mode found notifications without active synthetic ownership.');
        }

        $activeManifest = DB::table('synthetic_dataset_records')
            ->join('synthetic_datasets', 'synthetic_datasets.id', '=', 'synthetic_dataset_records.dataset_id')
            ->where('synthetic_datasets.status', 'active')
            ->count();
        $activeUserManifest = DB::table('synthetic_dataset_users')
            ->join('synthetic_datasets', 'synthetic_datasets.id', '=', 'synthetic_dataset_users.dataset_id')
            ->where('synthetic_datasets.status', 'active')
            ->count();
        if ($activeUserManifest !== $active->count() * 5 || $activeManifest !== $active->sum(fn ($row) => (int) $row->expected_task_count + (int) $row->expected_mood_count)) {
            throw new RuntimeException('Demo Mode ownership manifest contains unexpected records.');
        }
    }
}
