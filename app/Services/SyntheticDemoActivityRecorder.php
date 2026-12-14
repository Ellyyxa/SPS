<?php

namespace App\Services;

use App\Models\Mood;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SyntheticDemoActivityRecorder
{
    public function datasetIdFor(User $user): ?string
    {
        if (! config('demo_mode.enabled')) {
            return null;
        }

        $dataset = DB::table('synthetic_datasets')->where('status', 'active')->sole();
        $owned = DB::table('synthetic_dataset_users')->where('dataset_id', $dataset->id)
            ->where('user_id', $user->id)->where('student_id', $user->student_id)->exists();
        if ($user->role !== 'student' || ! $owned) {
            throw new RuntimeException('This account is not part of the active synthetic dataset.');
        }

        return (string) $dataset->id;
    }

    public function recordCreated(string $type, Task|Mood $record, string $datasetId): void
    {
        if (! in_array($type, ['task', 'mood'], true) || (string) $record->synthetic_dataset_id !== $datasetId) {
            throw new RuntimeException('Synthetic activity ownership could not be confirmed.');
        }

        DB::table('synthetic_dataset_records')->insert([
            'dataset_id' => $datasetId, 'record_type' => $type,
            'record_id' => $record->getKey(), 'user_id' => $record->user_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $countColumn = $type === 'task' ? 'expected_task_count' : 'expected_mood_count';
        $changed = DB::table('synthetic_datasets')->where('id', $datasetId)->where('status', 'active')->increment($countColumn);
        if ($changed !== 1) {
            throw new RuntimeException('The active synthetic dataset changed during the write.');
        }
    }

    public function recordDeleted(string $type, Task|Mood $record): void
    {
        if (! config('demo_mode.enabled')) {
            return;
        }
        if (! in_array($type, ['task', 'mood'], true) || ! $record->synthetic_dataset_id) {
            throw new RuntimeException('Unowned activity cannot be changed while Demo Mode is active.');
        }

        $datasetId = (string) $record->synthetic_dataset_id;
        $deleted = DB::table('synthetic_dataset_records')->where('dataset_id', $datasetId)
            ->where('record_type', $type)->where('record_id', $record->getKey())
            ->where('user_id', $record->user_id)->delete();
        if ($deleted !== 1) {
            throw new RuntimeException('Synthetic activity ownership manifest did not match.');
        }

        $countColumn = $type === 'task' ? 'expected_task_count' : 'expected_mood_count';
        $changed = DB::table('synthetic_datasets')->where('id', $datasetId)->where('status', 'active')
            ->where($countColumn, '>', 0)->decrement($countColumn);
        if ($changed !== 1) {
            throw new RuntimeException('The active synthetic dataset count could not be updated.');
        }
    }
}
