<?php

namespace App\Services;

use App\Models\GamificationProfile;
use App\Models\GamificationStreakDay;
use App\Models\User;
use App\Models\UserAchievement;
use App\Models\XpTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class GamificationService
{
    public const LEVELS = [
        1 => ['name' => 'Beginner', 'xp' => 0],
        2 => ['name' => 'Learning', 'xp' => 500],
        3 => ['name' => 'Focused', 'xp' => 1500],
        4 => ['name' => 'Achiever', 'xp' => 3500],
        5 => ['name' => 'Productivity Master', 'xp' => 7000],
    ];

    public function profile(User $user): GamificationProfile
    {
        if (config('demo_mode.enabled')) {
            return new GamificationProfile(['user_id' => $user->id]);
        }

        return GamificationProfile::firstOrCreate([
            'user_id' => $user->id,
        ]);
    }

    public function levelFor(int $xp): array
    {
        $levelNumber = 1;

        foreach (self::LEVELS as $number => $level) {
            if ($xp >= $level['xp']) {
                $levelNumber = $number;
            }
        }

        return [
            'number' => $levelNumber,
        ] + self::LEVELS[$levelNumber];
    }

    public function progress(User $user): array
{
    $demoXp = config('demo_mode.enabled') ? $this->demoTaskXp($user) : null;
    $simulated = $demoXp !== null;
    $profile = $simulated
        ? new GamificationProfile(['user_id' => $user->id, 'total_xp' => $demoXp])
        : $this->profile($user);

    // Reset the displayed current streak when a day has been missed.
    // Longest streak is preserved.
    if (
        ! $simulated &&
        $profile->current_streak > 0 &&
        $profile->last_qualifying_activity_date &&
        $profile->last_qualifying_activity_date->lt(
            Carbon::today()->subDay()
        )
    ) {
        $profile->current_streak = 0;
        $profile->save();
    }

    $level = $this->levelFor($profile->total_xp);

    $nextNumber = $level['number'] + 1;

    $next = isset(self::LEVELS[$nextNumber])
        ? ['number' => $nextNumber] + self::LEVELS[$nextNumber]
        : null;

    $percent = $next
        ? round(
            (($profile->total_xp - $level['xp']) /
            max(1, $next['xp'] - $level['xp'])) * 100
        )
        : 100;

    return compact('profile', 'level', 'next', 'percent') + ['simulated' => $simulated];
}

    /** Return display-only XP from tasks with exact active synthetic ownership. */
    private function demoTaskXp(User $user): ?int
    {
        if ($user->role !== 'student' || ! $user->hasActiveAccount() || ! $user->hasVerifiedEmail()) {
            return null;
        }

        $studentIds = array_values((array) config('demo_mode.student_ids', []));
        if (count($studentIds) !== 5 || count(array_unique($studentIds)) !== 5
            || ! collect($studentIds)->every(fn ($id) => preg_match('/^BKV0425KA90[1-5]$/', $id) === 1)
            || ! in_array($user->student_id, $studentIds, true)) {
            return null;
        }

        $domain = strtolower((string) substr(strrchr((string) $user->email, '@') ?: '', 1));
        if ($domain !== 'example.com') {
            return null;
        }

        $schema = DB::getSchemaBuilder();
        foreach (['synthetic_datasets', 'synthetic_dataset_users', 'synthetic_dataset_records', 'tasks'] as $table) {
            if (! $schema->hasTable($table)) {
                return null;
            }
        }
        if (! $schema->hasColumn('tasks', 'synthetic_dataset_id')) {
            return null;
        }

        $active = DB::table('synthetic_datasets')->where('status', 'active')->get();
        if ($active->count() !== 1 || $active->first()->dataset_key !== SyntheticDemoDatasetGenerator::DATASET_KEY) {
            return null;
        }
        $dataset = $active->first();

        $manifestUser = DB::table('synthetic_dataset_users')
            ->where('dataset_id', $dataset->id)
            ->where('user_id', $user->id)
            ->where('student_id', $user->student_id)
            ->exists();
        if (! $manifestUser) {
            return null;
        }

        $ownedTaskQuery = DB::table('synthetic_dataset_records as records')
            ->join('tasks', 'tasks.id', '=', 'records.record_id')
            ->where('records.dataset_id', $dataset->id)
            ->where('records.record_type', 'task')
            ->where('records.user_id', $user->id)
            ->where('tasks.user_id', $user->id)
            ->where('tasks.synthetic_dataset_id', $dataset->id);

        $manifestedTaskCount = (clone $ownedTaskQuery)->count();
        $actualDatasetTaskCount = DB::table('tasks')
            ->where('user_id', $user->id)
            ->where('synthetic_dataset_id', $dataset->id)
            ->count();
        if ($manifestedTaskCount !== $actualDatasetTaskCount) {
            return null;
        }

        return (int) (clone $ownedTaskQuery)->where('tasks.status', 'Completed')->count() * 30;
    }

    public function award(
        User $user,
        int $amount,
        string $reason,
        string $source,
        ?int $sourceId,
        string $rewardKey,
        bool $checkAchievements = true
    ): bool {
        if (config('demo_mode.enabled')) {
            return false;
        }

        return DB::transaction(function () use (
            $user,
            $amount,
            $reason,
            $source,
            $sourceId,
            $rewardKey,
            $checkAchievements
        ) {
            $profile = $this->profile($user);

            $profile = GamificationProfile::whereKey($profile->id)
                ->lockForUpdate()
                ->first();

            if (XpTransaction::where('reward_key', $rewardKey)->exists()) {
                return false;
            }

            $beforeLevel = $this->levelFor($profile->total_xp)['number'];

            XpTransaction::create([
                'user_id' => $user->id,
                'source_type' => $source,
                'source_id' => $sourceId,
                'xp_amount' => $amount,
                'reason' => $reason,
                'reward_key' => $rewardKey,
            ]);

            $profile->increment('total_xp', $amount);
            $profile->refresh();

            $afterLevel = $this->levelFor($profile->total_xp)['number'];

            if (
                $afterLevel > $beforeLevel &&
                ! app()->runningInConsole()
            ) {
                session()->flash('level_up', [
                    'level' => $afterLevel,
                    'name' => self::LEVELS[$afterLevel]['name'],
                ]);
            }

            if ($checkAchievements) {
                $this->checkAchievements($user, $profile);
            }

            return true;
        });
    }

    public function qualifyDay(User $user, Carbon $date): void
    {
        if (config('demo_mode.enabled')) {
            return;
        }

        DB::transaction(function () use ($user, $date) {
            $profile = $this->profile($user);

            $profile = GamificationProfile::whereKey($profile->id)
                ->lockForUpdate()
                ->first();

            // Compare calendar dates: SQLite retains the datetime produced by Eloquent's date cast.
            // The profile lock above serializes day creation for this user.
            if (GamificationStreakDay::where('user_id', $user->id)
                ->whereDate('activity_date', $date->toDateString())->lockForUpdate()->first()) {
                return;
            }

            GamificationStreakDay::create([
                'user_id' => $user->id,
                'activity_date' => $date->toDateString(),
            ]);

            // Only rewarded activity days are considered, never historical tasks/moods.
            // Recalculate runs chronologically so yesterday can bridge an existing gap.
            $previousDay = null;
            $run = 0;
            $longest = 0;
            foreach (GamificationStreakDay::where('user_id', $user->id)
                ->orderBy('activity_date')->lockForUpdate()->get(['activity_date']) as $activityDay) {
                // A locking read also sees task days committed while this request waited.
                $day = $activityDay->activity_date->copy()->startOfDay();
                $run = $previousDay && $previousDay->copy()->addDay()->isSameDay($day)
                    ? $run + 1 : 1;
                $longest = max($longest, $run);
                $previousDay = $day;
            }

            // Preserve a later cached date if an older installation has incomplete day rows.
            if (! $profile->last_qualifying_activity_date ||
                $previousDay->gte($profile->last_qualifying_activity_date)) {
                $profile->last_qualifying_activity_date = $previousDay;
                $profile->current_streak = $previousDay->lt(Carbon::today()->subDay()) ? 0 : $run;
            }
            $profile->longest_streak = max($profile->longest_streak, $longest);
            $profile->save();

            if (
                $longest >= 7 &&
                $this->unlock($user, 'consistency_star')
            ) {
                $this->award(
                    $user,
                    75,
                    'Consistency Star achievement',
                    'achievement',
                    null,
                    'achievement_consistency_star:' . $user->id,
                    false
                );

                // Refresh because the +75 XP may cross a level threshold.
                $profile->refresh();
            }

            $this->checkAchievements($user, $profile);
        });
    }

    public function checkAchievements(
        User $user,
        ?GamificationProfile $profile = null
    ): void {
        $profile ??= $this->profile($user);

        $completedTaskCount = XpTransaction::where('user_id', $user->id)
            ->where('source_type', 'task_completion')
            ->count();

        if ($completedTaskCount >= 1) {
            $this->unlock($user, 'first_step');
        }

        if ($completedTaskCount >= 10) {
            $this->unlock($user, 'getting_things_done');
        }

        if ($profile->total_xp >= 7000) {
            $this->unlock($user, 'productivity_master');
        }
    }

    private function unlock(User $user, string $achievementKey): bool
    {
        return UserAchievement::firstOrCreate(
            [
                'user_id' => $user->id,
                'achievement_key' => $achievementKey,
            ],
            [
                'unlocked_at' => now(),
            ]
        )->wasRecentlyCreated;
    }
}
