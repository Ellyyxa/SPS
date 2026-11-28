<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class StudentMonitoringReport
{
    public const EXPORT_GATE = 'export-identifiable-student-reports';

    public function cohort(array $filters): Builder
    {
        $query = User::query()->where('role', 'student');
        foreach (['programme', 'course', 'semester'] as $field) {
            if ($filters[$field] !== '') {
                $query->where($field, $filters[$field]);
            }
        }
        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('student_id', 'like', '%'.$search.'%'));
        }

        return $query;
    }

    public function students(array $filters)
    {
        $end = $this->endExclusive($filters);
        return $this->cohort($filters)
            ->select(['id', 'name', 'student_id', 'programme', 'course', 'semester'])
            ->withCount(['moods as check_in_count' => fn ($q) => $q->where('date', '>=', $filters['start_date'])->where('date', '<', $end)])
            ->orderBy('name')->orderBy('id')->paginate(15)->withQueryString();
    }

    public function build(string $id, array $filters, bool $export = false): array
    {
        // Existing admins may preview category history; exporting it is a separate, closed permission.
        Gate::authorize('preview-student-monitoring');
        if ($export) {
            Gate::authorize(self::EXPORT_GATE, $id);
        }
        $student = $this->cohort($filters)->select(['id', 'name', 'student_id', 'programme', 'course', 'semester'])->findOrFail($id);
        $end = $this->endExclusive($filters);
        $moods = $student->moods()->where('date', '>=', $filters['start_date'])->where('date', '<', $end);
        $counts = (clone $moods)->selectRaw('mood, count(*) as total')->groupBy('mood')->pluck('total', 'mood');
        $checkIns = (int) $counts->sum();
        $days = (int) CarbonImmutable::parse($filters['start_date'], 'Asia/Kuala_Lumpur')
            ->diffInDays(CarbonImmutable::parse($end, 'Asia/Kuala_Lumpur'));
        $taskCounts = $student->tasks()->where('due_date', '>=', $filters['start_date'])->where('due_date', '<', $end)
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $total = (int) $taskCounts->sum();
        $completed = (int) ($taskCounts['Completed'] ?? 0);
        // No mood notes or task details are hydrated, including on the full bounded export path.
        $history = (clone $moods)->select(['moods.id', 'moods.date', 'moods.mood'])->orderByDesc('date')->orderByDesc('id');
        $available = $student->moods()->selectRaw('count(*) as entries, min(date) as first_date, max(date) as last_date')->first();

        return [
            'title' => 'Individual Student Monitoring Report',
            'college' => 'Kolej Vokasional Kuala Selangor',
            'student' => $student->only(['id', 'name', 'student_id', 'programme', 'course', 'semester']),
            'filters' => $filters,
            'timezone' => 'Asia/Kuala_Lumpur',
            'generated_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s P'),
            'check_ins' => $checkIns,
            'calendar_days' => $days,
            'participation_percentage' => $days ? round($checkIns / $days * 100, 1) : 0,
            'distribution' => collect(['Happy', 'Neutral', 'Sad', 'Stress', 'Angry'])->mapWithKeys(fn ($mood) => [$mood => (int) ($counts[$mood] ?? 0)])->all(),
            'history' => $export ? $history->get() : $history->paginate(20, ['*'], 'history_page')->withQueryString(),
            'tasks' => [
                'total' => $total, 'completed' => $completed, 'pending' => (int) ($taskCounts['Pending'] ?? 0),
                'completion_percentage' => $total ? round($completed / $total * 100, 1) : 0,
            ],
            'available_history' => [
                'entries' => (int) $available->entries,
                'first_date' => $available->first_date ? substr($available->first_date, 0, 10) : null,
                'last_date' => $available->last_date ? substr($available->last_date, 0, 10) : null,
            ],
            'definitions' => [
                'participation' => 'Recorded check-in days / inclusive calendar days in the selected period. This is not an attendance, compliance or historical-enrollment measure. Check-ins are optional.',
                'moods' => 'History uses represented mood dates in Asia/Kuala_Lumpur. Missing dates are unrecorded days, not negative emotions or evidence of distress.',
                'tasks' => 'Tasks due within the selected period, grouped by current status at generation. Current completion = completed / total due tasks. updated_at is not a completion date; this is not historical completion activity.',
                'privacy' => 'Restricted admin preview. No mood notes, passwords, email addresses or task descriptions are included. Identifiable exports require separate college-approved authorization.',
            ],
        ];
    }

    private function endExclusive(array $filters): string
    {
        return CarbonImmutable::parse($filters['end_date'], 'Asia/Kuala_Lumpur')->addDay()->toDateString();
    }
}
