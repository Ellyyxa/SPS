<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class StudyPlanSchedule
{
    private array $days = [];

    private array $remaining;

    private string $today;

    private string $lastDay;

    public function __construct(private array $tasks, private array $settings, CarbonImmutable $start)
    {
        $this->today = $start->toDateString();
        $this->lastDay = $start->addDays($settings['horizon'] - 1)->toDateString();
        $this->remaining = array_map(fn (array $task) => 30 * max(1, min(3, $task['difficulty'])), $tasks);

        for ($offset = 0; $offset < $settings['horizon']; $offset++) {
            $date = $start->addDays($offset);
            $this->days[$date->toDateString()] = [
                'date' => $date,
                'sessions' => [],
                'study_minutes' => 0,
                'break_minutes' => 0,
            ];
        }
    }

    public function dates(): array
    {
        return array_keys($this->days);
    }

    public function remaining(int $ref): int
    {
        return $this->remaining[$ref];
    }

    public function capacity(string $date, int $ref): int
    {
        if (! isset($this->days[$date], $this->tasks[$ref])) {
            return 0;
        }

        $task = $this->tasks[$ref];
        if ($task['due_date'] >= $this->today && $date > $task['due_date']) {
            return 0;
        }

        $day = $this->days[$date];
        $available = $this->settings['daily_minutes'] - $day['study_minutes'] - $day['break_minutes'] - $this->nextBreak($day);

        return max(0, min($available, $this->remaining[$ref], $this->settings['session_minutes']));
    }

    public function add(string $date, int $ref, int $minutes): bool
    {
        if ($minutes < 1 || $minutes > $this->capacity($date, $ref)) {
            return false;
        }

        $day = &$this->days[$date];
        $break = $this->nextBreak($day);
        $day['sessions'][] = $this->taskIdentity($this->tasks[$ref]) + ['minutes' => $minutes, 'break_before' => $break];
        $day['study_minutes'] += $minutes;
        $day['break_minutes'] += $break;
        $this->remaining[$ref] -= $minutes;

        return true;
    }

    public function preview(): array
    {
        $overdue = [];
        $unscheduled = [];
        foreach ($this->tasks as $ref => $task) {
            $identity = $this->taskIdentity($task);
            $isOverdue = $task['due_date'] < $this->today;
            if ($isOverdue) {
                $overdue[] = $identity;
            }
            if ($this->remaining[$ref] > 0) {
                $unscheduled[] = $identity + [
                    'minutes' => $this->remaining[$ref],
                    'before_deadline' => ! $isOverdue && $task['due_date'] <= $this->lastDay,
                ];
            }
        }

        return [
            'days' => array_values($this->days),
            'overdue' => $overdue,
            'unscheduled' => $unscheduled,
            'task_count' => count($this->tasks),
        ];
    }

    private function nextBreak(array $day): int
    {
        return $day['sessions'] === [] ? 0 : $this->settings['break_minutes'];
    }

    private function taskIdentity(array $task): array
    {
        return ['title' => $task['title'], 'due_date' => $task['due_date']];
    }
}
