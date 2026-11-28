<?php

namespace App\Services;

use Carbon\CarbonImmutable;

interface StudyPlanProvider
{
    /**
     * Plan for the supplied pending tasks. The caller owns data selection and consent.
     *
     * @param  list<array{title: string, due_date: string, priority: string, difficulty: int}>  $tasks
     * @param  array{daily_minutes: int, session_minutes: int, break_minutes: int, horizon: int}  $settings
     * @return array{days: list<array{date: CarbonImmutable, sessions: list<array{title: string, due_date: string, minutes: int, break_before: int}>, study_minutes: int, break_minutes: int}>, overdue: list<array{title: string, due_date: string}>, unscheduled: list<array{title: string, due_date: string, minutes: int, before_deadline: bool}>, task_count: int}
     */
    public function generate(array $tasks, array $settings, CarbonImmutable $start): array;
}
