<?php

use App\Services\RuleBasedStudyPlanner;
use App\Services\StudyPlanSchedule;
use Carbon\CarbonImmutable;

require dirname(__DIR__).'/vendor/autoload.php';

$cases = require __DIR__.'/study-plan-scenarios.php';
$start = CarbonImmutable::parse('2026-12-01', 'Asia/Kuala_Lumpur');
$baseline = new RuleBasedStudyPlanner;
if ($argc > 2 || ($argc === 2 && (! is_file($argv[1]) || filesize($argv[1]) > 1_048_576))) {
    fwrite(STDERR, "Usage: php tools/evaluate-study-plan.php [synthetic-replays.json]\n");
    exit(2);
}
try {
    $replays = $argc === 2 ? json_decode(file_get_contents($argv[1]), false, 24, JSON_THROW_ON_ERROR) : null;
    if ($argc === 2 && (! $replays instanceof stdClass || array_diff(array_keys((array) $replays), array_keys($cases)))) {
        throw new RuntimeException;
    }
} catch (JsonException|RuntimeException) {
    fwrite(STDERR, "Invalid replay file.\n");
    exit(2);
}

$results = [];
$failed = false;
foreach ($cases as $name => [$preferences, $rows, $minimumUnscheduled]) {
    $settings = array_combine(['daily_minutes', 'session_minutes', 'break_minutes', 'horizon'], $preferences);
    $tasks = array_map(fn ($row) => [
        'title' => $row[0], 'due_date' => $start->addDays($row[1])->toDateString(),
        'priority' => $row[2], 'difficulty' => $row[3],
    ], $rows);
    $plan = $baseline->generate($tasks, $settings, $start);
    if ($replays === null) {
        $refs = array_flip(array_column($tasks, 'title'));
        $sessions = [];
        foreach ($plan['days'] as $day) {
            foreach ($day['sessions'] as $session) {
                $sessions[] = (object) [
                    'task_ref' => $refs[$session['title']],
                    'date' => $day['date']->toDateString(), 'minutes' => $session['minutes'],
                ];
            }
        }
        $runs = [(object) ['sessions' => $sessions]];
    } else {
        $runs = $replays->{$name} ?? [];
    }

    $scores = [];
    foreach (is_array($runs) && array_is_list($runs) && count($runs) <= 20 ? $runs : [] as $run) {
        $scores[] = score($run, $tasks, $settings, $start, $minimumUnscheduled);
    }

    $valid = array_filter($scores, fn ($score) => $score['app_accepts']);
    $consistent = count($scores) >= 2
        ? count($valid) === count($scores) && count(array_unique(array_column($valid, 'schedule_hash'))) === 1
        : null;
    $failed = $failed || $scores === [] || count($valid) !== count($scores)
        || in_array(false, array_column($valid, 'unscheduled_reporting'), true);
    $results[$name] = ['runs' => $scores, 'exact_schedule_consistency' => $consistent];
}

echo json_encode(['source' => $replays === null ? 'rule-based baseline' : 'offline replay', 'scenarios' => $results],
    JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
exit($failed ? 1 : 0);

function score(mixed $run, array $tasks, array $settings, CarbonImmutable $start, int $minimumUnscheduled): array
{
    $score = array_fill_keys(['structured', 'task_refs', 'deadlines', 'daily_time', 'breaks', 'app_accepts', 'unscheduled_reporting'], false);
    if (! $run instanceof stdClass || array_keys((array) $run) !== ['sessions'] || ! is_array($run->sessions)
        || count($run->sessions) > 180 || ($tasks !== [] && $run->sessions === [])) {
        return $score;
    }

    foreach ($run->sessions as $session) {
        if (! $session instanceof stdClass || count((array) $session) !== 3
            || ! is_int($session->task_ref ?? null) || ! is_string($session->date ?? null)
            || ! is_int($session->minutes ?? null)) {
            return $score;
        }
    }

    $schedule = new StudyPlanSchedule($tasks, $settings, $start);
    foreach (['structured', 'task_refs', 'deadlines', 'daily_time', 'breaks', 'app_accepts'] as $key) {
        $score[$key] = true;
    }
    $counts = $minutes = $byTask = $canonical = [];
    foreach ($run->sessions as $session) {
        $date = $session->date;
        $ref = $session->task_ref;
        $validDay = in_array($date, $schedule->dates(), true);
        $due = $tasks[$ref]['due_date'] ?? null;
        $score['task_refs'] = $score['task_refs'] && $due !== null;
        $score['deadlines'] = $score['deadlines'] && $validDay
            && ($due === null || $due < $start->toDateString() || $date <= $due);
        $minutes[$date] = ($minutes[$date] ?? 0) + $session->minutes;
        $counts[$date] = ($counts[$date] ?? 0) + 1;
        $byTask[$ref] = ($byTask[$ref] ?? 0) + $session->minutes;
        $canonical[$date][] = [$ref, $session->minutes];
        $added = $schedule->add($date, $ref, $session->minutes);
        $score['app_accepts'] = $score['app_accepts'] && $added;
    }

    foreach ($minutes as $date => $total) {
        $score['daily_time'] = $score['daily_time'] && $total <= $settings['daily_minutes'];
        $score['breaks'] = $score['breaks'] && $total + ($counts[$date] - 1) * $settings['break_minutes'] <= $settings['daily_minutes'];
    }
    if ($score['app_accepts']) {
        $remaining = array_sum(array_column($schedule->preview()['unscheduled'], 'minutes'));
        $requested = array_sum(array_column($tasks, 'difficulty')) * 30;
        $score['unscheduled_reporting'] = $remaining === $requested - array_sum($minutes) && $remaining >= $minimumUnscheduled;
        $high = array_keys(array_filter($tasks, fn ($task) => $task['priority'] === 'High'));
        $score['study_minutes'] = array_sum($minutes);
        $score['unscheduled_minutes'] = $remaining;
        $score['workload_coverage_percent'] = $requested ? round(100 * array_sum($minutes) / $requested, 1) : null;
        $score['high_priority_minutes'] = array_sum(array_intersect_key($byTask, array_flip($high)));
        ksort($canonical);
        $score['schedule_hash'] = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    return $score;
}
