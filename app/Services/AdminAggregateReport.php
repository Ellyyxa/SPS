<?php

namespace App\Services;

use App\Models\Mood;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;

class AdminAggregateReport
{
    public const MINIMUM_GROUP = 5;

    // One definition is used by preview, print and XLSX. Only SQL aggregates leave queries.
    public function build(array $filters): array
    {
        $cohort = User::query()->where('role', 'student');
        foreach (['programme', 'course', 'semester'] as $field) {
            if ($filters[$field] !== '') {
                $cohort->where($field, $filters[$field]);
            }
        }

        $students = (clone $cohort)->count();
        $endExclusive = CarbonImmutable::parse($filters['end_date'], 'Asia/Kuala_Lumpur')->addDay()->toDateString();
        $moods = Mood::query()->whereIn('user_id', (clone $cohort)->select('id'))
            ->where('date', '>=', $filters['start_date'])->where('date', '<', $endExclusive);
        $participants = (clone $moods)->distinct()->count('user_id');
        $counts = (clone $moods)->selectRaw('mood, count(*) as total')->groupBy('mood')->pluck('total', 'mood');

        $tasks = Task::query()->whereIn('user_id', (clone $cohort)->select('id'))
            ->where('due_date', '>=', $filters['start_date'])->where('due_date', '<', $endExclusive)
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $taskTotal = (int) $tasks->sum();
        $completed = (int) ($tasks['Completed'] ?? 0);
        $pending = (int) ($tasks['Pending'] ?? 0);

        // Whole-distribution suppression prevents subtracting visible cells to reveal hidden cells.
        // This is a minimum disclosure safeguard, not a guarantee against repeated-query inference.
        $smallCohort = $students > 0 && $students < self::MINIMUM_GROUP;
        $hideEmotions = $smallCohort || ($participants > 0 && $participants < self::MINIMUM_GROUP);
        $distribution = [];
        foreach (['Happy', 'Neutral', 'Sad', 'Stress', 'Angry'] as $mood) {
            $distribution[$mood] = $hideEmotions ? null : (int) ($counts[$mood] ?? 0);
        }

        return [
            'title' => $filters['report_type'] === 'cohort' ? 'Programme / Course / Semester Aggregate Report' : 'Overall Student Report',
            'filters' => $filters,
            'generated_at' => now('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s P'),
            'timezone' => 'Asia/Kuala_Lumpur',
            'students' => $students,
            'participants' => $smallCohort ? null : $participants,
            'participation_percentage' => $smallCohort ? null : ($students ? round($participants / $students * 100, 1) : 0),
            'mood_entries' => $smallCohort ? null : (int) $counts->sum(),
            'distribution' => $distribution,
            'tasks' => [
                'total' => $smallCohort ? null : $taskTotal,
                'completed' => $smallCohort ? null : $completed,
                'pending' => $smallCohort ? null : $pending,
                'completion_percentage' => $smallCohort ? null : ($taskTotal ? round($completed / $taskTotal * 100, 1) : 0),
            ],
            'small_cohort' => $smallCohort,
            'emotions_withheld' => $hideEmotions,
            'definitions' => [
                'denominator' => 'Current student accounts matching the selected cohort; not verified historical enrollment.',
                'participation' => 'Distinct current students with at least one check-in represented within the reporting period, divided by current matching student accounts. This is not a daily adherence rate.',
                'moods' => 'Emotion entries are filtered by represented mood date, not creation time. Missing check-ins are not an emotion category or evidence of distress.',
                'tasks' => 'Tasks due within the selected period, grouped by current status as of generation. Completion percentage = currently completed / total due tasks. This is not historical completion activity; updated_at is not a completion date.',
                'privacy' => 'Aggregate reports contain no student identities, mood notes or task descriptions. Activity metrics for cohorts of 1–4 are withheld. The entire emotion distribution is withheld when only 1–4 students participated.',
                'as_of' => 'Figures are live as of generation; late check-ins and later task or cohort changes can change a subsequent preview or export.',
            ],
        ];
    }

    public function options(): array
    {
        $students = User::query()->where('role', 'student');

        return [
            'courses' => (clone $students)->whereNotNull('course')->where('course', '<>', '')->distinct()->orderBy('course')->pluck('course'),
            'semesters' => (clone $students)->whereNotNull('semester')->where('semester', '<>', '')->distinct()->orderBy('semester')->pluck('semester'),
        ];
    }
}
