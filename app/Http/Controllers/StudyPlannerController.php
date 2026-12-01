<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\User;
use App\Services\GeminiStudyPlanProvider;
use App\Services\OpenAiStudyPlanProvider;
use App\Services\RemoteStudyPlanProvider;
use App\Services\RuleBasedStudyPlanner;
use App\Services\StudyPlanUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Throwable;

class StudyPlannerController extends Controller
{
    public function index(): View
    {
        return view('student.study-planner', [
            'settings' => ['daily_minutes' => 120, 'session_minutes' => 25, 'break_minutes' => 5, 'horizon' => 3],
            'plan' => null,
            'aiAvailable' => $this->provider()->available(),
        ]);
    }

    public function preview(Request $request, RuleBasedStudyPlanner $planner): Response
    {
        $input = $request->validate([
            'daily_minutes' => ['required', 'integer', 'between:15,720'],
            'session_minutes' => ['required', 'integer', 'between:15,120'],
            'break_minutes' => ['required', 'integer', 'between:0,30'],
            'horizon' => ['required', 'integer', 'in:3,7'],
            'mode' => ['sometimes', 'string', 'in:rule_based,ai'],
        ]);
        $aiRequested = ($input['mode'] ?? 'rule_based') === 'ai';
        $ai = $this->provider();
        $aiAvailable = $ai->available();
        if ($aiRequested && $aiAvailable) {
            $request->validate(['ai_consent' => ['accepted']]);
        }

        $settings = [
            'daily_minutes' => (int) $input['daily_minutes'],
            'session_minutes' => (int) $input['session_minutes'],
            'break_minutes' => (int) $input['break_minutes'],
            'horizon' => (int) $input['horizon'],
        ];
        $student = $request->user();
        $tasks = $this->pendingTasks($student);
        $start = CarbonImmutable::today('Asia/Kuala_Lumpur');

        $plan = null;
        $fallback = null;
        if ($aiRequested) {
            if (! $aiAvailable) {
                $fallback = 'AI generation is unavailable. A rule-based preview is shown.';
            } elseif ($tasks === []) {
                $fallback = 'Add a pending task to generate a study plan with AI.';
            } elseif (count($tasks) > RemoteStudyPlanProvider::MAX_TASKS) {
                $fallback = 'AI generation supports up to 40 pending tasks. The rule-based preview includes all pending tasks.';
            } elseif (! $this->reserveAiRequest((string) $student->getAuthIdentifier())) {
                $fallback = 'AI usage is temporarily limited. A rule-based preview is shown.';
            } else {
                try {
                    $candidate = $ai->generate($tasks, $settings, $start);
                    $currentTasks = $this->pendingTasks($student);
                    if ($currentTasks === $tasks) {
                        $plan = $candidate;
                    } else {
                        $tasks = $currentTasks;
                        $fallback = 'Your pending tasks changed during generation. A current rule-based preview is shown.';
                    }
                } catch (StudyPlanUnavailable) {
                    $tasks = $this->pendingTasks($student);
                    $fallback = 'AI generation could not produce a usable plan. A rule-based preview is shown.';
                }
            }
        }

        $aiGenerated = $plan !== null;
        $plan ??= $planner->generate($tasks, $settings, $start);

        return response()->view('student.study-planner', compact('plan', 'settings', 'aiAvailable', 'aiGenerated', 'fallback'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function provider(): RemoteStudyPlanProvider
    {
        return config('study_planner.provider') === 'gemini'
            ? app(GeminiStudyPlanProvider::class)
            : app(OpenAiStudyPlanProvider::class);
    }

    private function pendingTasks(User $student): array
    {
        return $student->tasks()
            ->where('status', 'Pending')
            ->orderBy('id')
            ->get(['title', 'due_date', 'priority', 'difficulty'])
            ->map(fn (Task $task) => [
                'title' => $task->title,
                'due_date' => $task->due_date,
                'priority' => $task->priority,
                'difficulty' => (int) $task->difficulty,
            ])->all();
    }

    private function reserveAiRequest(string $studentId): bool
    {
        try {
            return RateLimiter::increment('study-planner:student:'.$studentId, 60) <= 3
                && RateLimiter::increment('study-planner:global', 3600) <= 100;
        } catch (Throwable) {
            // Without a working rate limiter, keep both data and usage local.
            return false;
        }
    }
}
