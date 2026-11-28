<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class RuleBasedStudyPlanner implements StudyPlanProvider
{
    private const PRIORITY = ['High' => 3, 'Medium' => 2, 'Low' => 1];

    public function generate(array $tasks, array $settings, CarbonImmutable $start): array
    {
        $today = $start->toDateString();
        $lastDay = $start->addDays($settings['horizon'] - 1)->toDateString();
        usort($tasks, fn (array $first, array $second) => $this->order($first, $today, $lastDay)
            <=> $this->order($second, $today, $lastDay));

        $schedule = new StudyPlanSchedule($tasks, $settings, $start);
        $dates = $schedule->dates();
        foreach (array_keys($tasks) as $ref) {
            foreach ($dates as $date) {
                while (($remaining = $schedule->remaining($ref)) > 0) {
                    $minutes = $schedule->capacity($date, $ref);
                    if ($minutes < min(10, $remaining)) {
                        break;
                    }

                    $schedule->add($date, $ref, $minutes);
                }
            }
        }

        return $schedule->preview();
    }

    private function order(array $task, string $today, string $lastDay): array
    {
        $window = match (true) {
            $task['due_date'] < $today => 1,
            $task['due_date'] > $lastDay => 2,
            default => 0,
        };

        return [$window, $task['due_date'], -(self::PRIORITY[$task['priority']] ?? 1), -$task['difficulty']];
    }
}
