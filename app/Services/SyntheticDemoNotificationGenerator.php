<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SyntheticDemoNotificationGenerator
{
    public const NOTIFICATION_COUNT = 20;

    /** @var list<array{date: string, student_index: int, title: string, message: string}> */
    private const NOTIFICATIONS = [
        ['date' => '2026-06-05', 'student_index' => 0, 'title' => 'Demo study planning reminder', 'message' => 'Synthetic demo reminder: choose three small tasks for next week and give each one a realistic study session. This is fictional guidance, not an official assignment.'],
        ['date' => '2026-06-19', 'student_index' => 1, 'title' => 'Demo motivation programme note', 'message' => 'Synthetic demo notice: steady progress comes from manageable steps. Celebrate one study goal you completed this week. This is not an official KVKS programme announcement.'],
        ['date' => '2026-06-30', 'student_index' => 2, 'title' => 'Demo counselling activity idea', 'message' => 'Synthetic demo activity: pause, breathe slowly, and write down one thing that can wait until tomorrow. This fictional example is not a counselling service or official unit notice.'],
        ['date' => '2026-07-08', 'student_index' => 3, 'title' => 'Demo weekly study plan', 'message' => 'Synthetic demo reminder: split a large assignment into research, outline, drafting, and review steps. Add a short break between focused sessions.'],
        ['date' => '2026-07-22', 'student_index' => 4, 'title' => 'Demo academic encouragement', 'message' => 'Synthetic demo notice: a consistent routine can make a busy week feel more manageable. Pick a study time that works for you and protect it.'],
        ['date' => '2026-08-03', 'student_index' => 0, 'title' => 'Demo productivity check-in', 'message' => 'Synthetic demo reminder: review your upcoming deadlines and move one important task into your next available study block.'],
        ['date' => '2026-08-17', 'student_index' => 1, 'title' => 'Demo motivation programme prompt', 'message' => 'Synthetic demo activity: write down a small win from this month and one next step. The example is fictional and does not represent a real programme.'],
        ['date' => '2026-08-28', 'student_index' => 2, 'title' => 'Demo counselling skills activity', 'message' => 'Synthetic demo activity: try a one-minute reset before studying by relaxing your shoulders and taking a few comfortable breaths. This is not professional advice or an official notice.'],
        ['date' => '2026-09-04', 'student_index' => 3, 'title' => 'Demo study planning reminder', 'message' => 'Synthetic demo reminder: check which tasks need preparation time and start with the one that has the nearest deadline.'],
        ['date' => '2026-09-18', 'student_index' => 4, 'title' => 'Demo academic encouragement', 'message' => 'Synthetic demo notice: progress does not need to be perfect. A short, focused review today can help you feel more prepared tomorrow.'],
        ['date' => '2026-09-30', 'student_index' => 0, 'title' => 'Demo productivity reminder', 'message' => 'Synthetic demo reminder: leave a few minutes at the end of a study session to note what is complete and what comes next.'],
        ['date' => '2026-10-05', 'student_index' => 1, 'title' => 'Demo motivation programme note', 'message' => 'Synthetic demo activity: choose one realistic goal for the week, make it specific, and check your progress on Friday. This is a fictional example.'],
        ['date' => '2026-10-16', 'student_index' => 2, 'title' => 'Demo counselling unit activity idea', 'message' => 'Synthetic demo activity: consider which study habits help you feel prepared and which ones you may want to adjust. This is not an official unit announcement.'],
        ['date' => '2026-10-28', 'student_index' => 3, 'title' => 'Demo study plan announcement', 'message' => 'Synthetic demo notice: a balanced plan can include focused work, meals, rest, and time to ask for help when needed. This is not an official college announcement.'],
        ['date' => '2026-11-04', 'student_index' => 4, 'title' => 'Demo academic encouragement', 'message' => 'Synthetic demo notice: you have made it through another busy month. Review your progress and choose one helpful habit to carry forward.'],
        ['date' => '2026-11-13', 'student_index' => 0, 'title' => 'Demo deadline planning reminder', 'message' => 'Synthetic demo reminder: check your task list, estimate how long each item may take, and leave a buffer before the due date.'],
        ['date' => '2026-11-20', 'student_index' => 1, 'title' => 'Demo motivation programme prompt', 'message' => 'Synthetic demo activity: ask a classmate to study alongside you for one focused session, if that works for both of you. This is not a real programme notice.'],
        ['date' => '2026-11-24', 'student_index' => 2, 'title' => 'Demo counselling activity idea', 'message' => 'Synthetic demo activity: take a brief pause and identify one person or resource you could approach if you need support. This is not a counselling notice.'],
        ['date' => '2026-11-27', 'student_index' => 3, 'title' => 'Demo weekly planning reminder', 'message' => 'Synthetic demo reminder: before the weekend, choose the first task you will work on next week and prepare what you need to begin.'],
        ['date' => '2026-11-30', 'student_index' => 4, 'title' => 'Demo academic encouragement', 'message' => 'Synthetic demo notice: notice the effort you put in this month and give yourself time to rest before setting your next study goal.'],
    ];

    /** @return array<string, mixed> */
    public function preview(): array
    {
        $this->assertDemoModeAndSchema();
        $dataset = DB::table('synthetic_datasets')
            ->where('dataset_key', SyntheticDemoDatasetGenerator::DATASET_KEY)
            ->where('status', 'active')->first();
        if (! $dataset) {
            throw new RuntimeException('An active reviewed synthetic dataset is required before notification generation.');
        }

        $activity = app(SyntheticDemoDatasetGenerator::class)->preview();
        if ($activity['status'] !== 'already-applied'
            || $activity['tasks'] !== SyntheticDemoDatasetGenerator::TASK_COUNT
            || $activity['moods'] !== SyntheticDemoDatasetGenerator::MOOD_COUNT) {
            throw new RuntimeException('The complete reviewed synthetic activity dataset is required.');
        }

        $owned = DB::table('synthetic_dataset_notifications')->where('dataset_id', $dataset->id)->count();
        $expected = (int) $dataset->expected_notification_count;
        if ($owned !== $expected) {
            throw new RuntimeException('Notification ownership is partial or unexpected; refusing to adopt records.');
        }

        $prefix = 'synthetic-demo:'.$dataset->id.':notification:';
        $generated = DB::table('synthetic_dataset_notifications as ownership')
            ->join('notifications', 'notifications.id', '=', 'ownership.notification_id')
            ->where('ownership.dataset_id', $dataset->id)
            ->get(['notifications.deduplication_key'])
            ->filter(fn ($row) => preg_match('/^'.preg_quote($prefix, '/').'(?:[1-9]|1[0-9]|20)$/', (string) $row->deduplication_key) === 1)
            ->count();

        if ($generated === self::NOTIFICATION_COUNT) {
            return [
                'status' => 'already-applied', 'dataset_id' => $dataset->id,
                'notifications' => self::NOTIFICATION_COUNT, 'window' => ['2026-06-01', '2026-11-30'],
                'writes' => false,
            ];
        }
        if ($generated !== 0) {
            throw new RuntimeException('Notification ownership is partial or unexpected; refusing to adopt records.');
        }

        return [
            'status' => 'dry-run', 'dataset_id' => $dataset->id,
            'notifications' => self::NOTIFICATION_COUNT, 'recipients' => 5,
            'window' => ['2026-06-01', '2026-11-30'], 'writes' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function apply(): array
    {
        $preview = $this->preview();
        if ($preview['status'] === 'already-applied') {
            return $preview;
        }

        return DB::transaction(function () use ($preview): array {
            $dataset = DB::table('synthetic_datasets')->where('id', $preview['dataset_id'])->lockForUpdate()->first();
            if (! $dataset || $dataset->status !== 'active') {
                throw new RuntimeException('The reviewed synthetic dataset is no longer active.');
            }

            $freshPreview = $this->preview();
            if ($freshPreview['status'] === 'already-applied') {
                return $freshPreview;
            }
            if ($freshPreview['dataset_id'] !== $preview['dataset_id']) {
                throw new RuntimeException('Synthetic dataset ownership changed before notification generation.');
            }

            $users = DB::table('synthetic_dataset_users')->where('dataset_id', $dataset->id)->orderBy('student_id')->get();
            if ($users->count() !== 5) {
                throw new RuntimeException('The synthetic recipient manifest is incomplete.');
            }
            $studentByIndex = $users->values();
            $now = now();

            foreach (self::NOTIFICATIONS as $index => $item) {
                $recipient = $studentByIndex[$item['student_index']];
                $createdAt = CarbonImmutable::parse($item['date'].' 09:00:00', 'Asia/Kuala_Lumpur');
                $notificationId = DB::table('notifications')->insertGetId([
                    'admin_id' => null,
                    'user_id' => $recipient->user_id,
                    'task_id' => null,
                    'broadcast_id' => null,
                    'notification_type' => 'admin',
                    'deduplication_key' => 'synthetic-demo:'.$dataset->id.':notification:'.($index + 1),
                    'title' => $item['title'],
                    'message' => $item['message'],
                    'is_read' => false,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);

                DB::table('synthetic_dataset_notifications')->insert([
                    'notification_id' => $notificationId,
                    'dataset_id' => $dataset->id,
                    'user_id' => $recipient->user_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('synthetic_datasets')->where('id', $dataset->id)->update([
                'expected_notification_count' => DB::table('synthetic_dataset_notifications')
                    ->where('dataset_id', $dataset->id)->count(),
                'updated_at' => $now,
            ]);

            return [
                'status' => 'applied', 'dataset_id' => $dataset->id,
                'notifications' => self::NOTIFICATION_COUNT, 'recipients' => 5,
                'window' => ['2026-06-01', '2026-11-30'], 'writes' => true,
                'external_delivery' => false,
            ];
        });
    }

    private function assertDemoModeAndSchema(): void
    {
        if (! config('demo_mode.enabled')) {
            throw new RuntimeException('Synthetic notification generation requires SPS_DEMO_MODE=true.');
        }

        if (! DB::getSchemaBuilder()->hasTable('synthetic_dataset_notifications')
            || ! DB::getSchemaBuilder()->hasColumn('synthetic_datasets', 'expected_notification_count')) {
            throw new RuntimeException('Synthetic notification ownership migration is required.');
        }
    }
}
