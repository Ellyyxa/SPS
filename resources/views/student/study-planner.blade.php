@extends('layouts.student', ['title' => 'Smart Study Planner', 'offlinePage' => true])

@section('content')
<div class="space-y-6">
    <h1 class="student-page-title">Smart Study Planner</h1>

    <form method="POST" action="{{ route('study-planner.preview') }}" class="student-card space-y-5 p-6">
        @csrf
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ([
                'daily_minutes' => ['Daily availability (minutes)', 15, 720],
                'session_minutes' => ['Preferred session (minutes)', 15, 120],
                'break_minutes' => ['Break between sessions (minutes)', 0, 30],
            ] as $field => [$label, $min, $max])
                <div>
                    <x-input-label :for="$field" :value="$label" />
                    @php($previous = old($field, $settings[$field]))
                    <x-text-input :id="$field" :name="$field" :value="is_scalar($previous) ? $previous : $settings[$field]" type="number"
                        :min="$min" :max="$max" class="mt-1 block w-full" required />
                    <x-input-error :messages="$errors->get($field)" class="mt-1" />
                </div>
            @endforeach

            <div>
                <x-input-label for="horizon" value="Planning horizon" />
                <select id="horizon" name="horizon" class="mt-1 block w-full rounded-md border-gray-300">
                    @foreach ([3, 7] as $days)
                        <option value="{{ $days }}" @selected((int) old('horizon', $settings['horizon']) === $days)>{{ $days }} days</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('horizon')" class="mt-1" />
            </div>
        </div>

        @if ($aiAvailable)
            <div>
                <label class="flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="ai_consent" value="1" class="mt-0.5 rounded border-gray-300">
                    <span>I agree to send my pending task due dates, priorities, difficulty levels, and planning preferences to the external AI provider for this request. Task titles stay in SPS.</span>
                </label>
                <x-input-error :messages="$errors->get('ai_consent')" class="mt-1" />
            </div>
        @endif

        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" name="mode" value="rule_based" class="student-button">Preview rule-based plan</button>
            @if ($aiAvailable)
                <button type="submit" name="mode" value="ai" class="student-button-secondary">Generate with AI</button>
            @else
                <span class="text-sm text-slate-600">AI generation (unavailable)</span>
            @endif
        </div>
        <x-input-error :messages="$errors->get('mode')" class="mt-1" />
        <p class="text-sm text-slate-600">Daily availability includes breaks. The preview keeps your tasks and calendar as they are.</p>
    </form>

    @if ($plan !== null)
        <section class="space-y-4 [overflow-wrap:anywhere]" aria-labelledby="plan-heading">
            <div>
                <h2 id="plan-heading" class="text-xl font-bold text-indigo-950">{{ $aiGenerated ? 'AI-generated study plan' : 'Rule-based study plan' }}</h2>
                @if ($fallback)
                    <p class="mt-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-950" role="status">{{ $fallback }}</p>
                @endif
                <p class="mt-1 text-sm text-slate-600">Dates use Kuala Lumpur time. Study time is estimated at 30, 60, or 90 minutes by task difficulty.</p>
            </div>

            @if ($plan['task_count'] === 0)
                <p class="student-card p-5">You have no pending tasks to schedule.</p>
            @else
                @if ($plan['overdue'] || $plan['unscheduled'])
                    <div class="grid gap-4 lg:grid-cols-2">
                        @if ($plan['overdue'])
                            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-amber-950">
                                <h3 class="font-semibold">Overdue tasks</h3>
                                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm">
                                    @foreach ($plan['overdue'] as $task)
                                        <li>{{ $task['title'] }} (due {{ $task['due_date'] }})</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        @if ($plan['unscheduled'])
                            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-amber-950">
                                <h3 class="font-semibold">{{ $aiGenerated ? 'Estimated study time not scheduled' : 'Study time that did not fit' }}</h3>
                                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm">
                                    @foreach ($plan['unscheduled'] as $task)
                                        <li>
                                            {{ $task['title'] }} · {{ $task['minutes'] }} min of estimated study time
                                            @if ($aiGenerated)
                                                not scheduled in this preview.
                                            @else
                                                could not fit {{ $task['before_deadline'] ? 'before the due date' : 'within this preview' }}.
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                @endif

                <div class="grid gap-4 lg:grid-cols-2">
                    @foreach ($plan['days'] as $day)
                        <article class="student-card p-5">
                            <h3 class="font-semibold text-indigo-950"><time datetime="{{ $day['date']->toDateString() }}">{{ $day['date']->format('D, j M Y') }}</time></h3>
                            <p class="mt-1 text-sm text-slate-600">{{ $day['study_minutes'] }} min study + {{ $day['break_minutes'] }} min breaks</p>
                            @if ($day['sessions'])
                                <ol class="mt-3 divide-y divide-slate-100">
                                    @foreach ($day['sessions'] as $session)
                                        <li class="py-2 text-sm">
                                            @if ($session['break_before'])
                                                <span class="mb-1 block text-slate-500">{{ $session['break_before'] }} min break</span>
                                            @endif
                                            <span class="font-semibold">{{ $session['title'] }}</span>
                                            <span class="text-slate-600"> · {{ $session['minutes'] }} min · Due {{ $session['due_date'] }}</span>
                                        </li>
                                    @endforeach
                                </ol>
                            @else
                                <p class="mt-3 text-sm text-slate-500">No sessions scheduled.</p>
                            @endif
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    @endif
</div>
@endsection
