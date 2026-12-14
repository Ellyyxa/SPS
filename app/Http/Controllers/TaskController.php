<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Services\GamificationService;
use App\Services\SyntheticDemoActivityRecorder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $tasks = auth()->user()
            ->tasks()
            ->orderBy('priority_score', 'desc')
            ->get();

        return view('tasks.index', compact('tasks'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('tasks.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request, SyntheticDemoActivityRecorder $demoActivity)
    {
        $data = $this->validatedTaskData($request);
        $datasetId = $demoActivity->datasetIdFor($request->user());

        DB::transaction(function () use ($request, $data, $datasetId, $demoActivity) {
            $task = $request->user()->tasks()->make($data + ['synthetic_dataset_id' => $datasetId]);
            $task->priority_score = $this->calculatePriorityScore($task);
            if (! $task->saveOrFail()) {
                throw new \RuntimeException('Task creation could not be saved.');
            }
            if ($datasetId !== null) {
                $demoActivity->recordCreated('task', $task, $datasetId);
            }
        });

        return redirect()->route('tasks.index');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Task $task)
    {
        if ($task->user_id !== auth()->id()) {
            abort(403);
        }

        return view('tasks.edit', compact('task'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Task $task)
    {
        if ($task->user_id !== auth()->id()) {
            abort(403);
        }

        $data = $this->validatedTaskData($request);

        DB::transaction(function () use ($request, $task, $data) {
            $lockedTask = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedTask->user_id === $request->user()->id, 403);

            $lockedTask->fill($data);
            $lockedTask->priority_score = $this->calculatePriorityScore($lockedTask);
            if (! $lockedTask->saveOrFail()) {
                throw new \RuntimeException('Task update could not be saved.');
            }
        });

        return redirect()->route('tasks.index')
            ->with('success', 'Task updated successfully.');
    }

    /**
     * Calculate Smart Priority Score.
     */
    protected function calculatePriorityScore($task)
    {
        $score = 0;

        // 1. Due date scoring
        $daysLeft = now()->diffInDays($task->due_date, false);

        if ($daysLeft <= 1) {
            $score += 50;
        } elseif ($daysLeft <= 3) {
            $score += 30;
        } else {
            $score += 10;
        }

        // 2. Priority level scoring
        if ($task->priority == 'High') {
            $score += 30;
        } elseif ($task->priority == 'Medium') {
            $score += 20;
        } else {
            $score += 10;
        }

        // 3. Difficulty scoring
        $score += $task->difficulty * 10;

        return $score;
    }

    private function validatedTaskData(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', function ($attribute, $value, $fail) {
                // MySQL TEXT capacity is bytes, not characters (including UTF-8).
                if (is_string($value) && strlen($value) > 65535) {
                    $fail('The description is too long to store. Please shorten it.');
                }
            }],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'priority' => ['required', 'string', Rule::in(['Low', 'Medium', 'High'])],
            'difficulty' => ['required', 'integer', 'between:1,3'],
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Task $task, SyntheticDemoActivityRecorder $demoActivity)
    {
        if ($task->user_id !== auth()->id()) {
            abort(403);
        }

        DB::transaction(function () use ($task, $demoActivity) {
            $locked = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->user_id === auth()->id(), 403);
            $demoActivity->recordDeleted('task', $locked);
            $locked->delete();
        });

        return redirect()->route('tasks.index')
            ->with('success', 'Task deleted successfully.');
    }

    /**
     * Mark task as completed and award gamification XP.
     */
    public function complete(Task $task, GamificationService $gamification)
{
    if ($task->user_id !== auth()->id()) {
        abort(403);
    }

    $user = auth()->user();
    $alreadyCompleted = false;

    DB::transaction(function () use (
        $task,
        $user,
        $gamification,
        &$alreadyCompleted
    ) {
        // Retrieve and lock the latest version of this task.
        $lockedTask = Task::whereKey($task->id)
            ->lockForUpdate()
            ->firstOrFail();

        // Ownership check again using the locked record.
        if ($lockedTask->user_id !== $user->id) {
            abort(403);
        }

        // Another request may already have completed this task.
        if ($lockedTask->status === 'Completed') {
            $alreadyCompleted = true;
            return;
        }

        $lockedTask->update([
            'status' => 'Completed',
        ]);

        // Base reward: +30 XP once per task.
        $awarded = $gamification->award(
            $user,
            30,
            'Task completed',
            'task_completion',
            $lockedTask->id,
            'task_completion:' . $lockedTask->id
        );

        // Early completion: additional +15 XP.
        // "Early" means strictly before the due date.
        if (
            $awarded &&
            Carbon::today()->lt(
                Carbon::parse($lockedTask->due_date)->startOfDay()
            )
        ) {
            $gamification->award(
                $user,
                15,
                'Task completed before due date',
                'task_early_bonus',
                $lockedTask->id,
                'task_early_bonus:' . $lockedTask->id
            );
        }

        // Only the first legitimate completion qualifies today.
        if ($awarded) {
            $gamification->qualifyDay(
                $user,
                Carbon::today()
            );
        }
    });

    if ($alreadyCompleted) {
        return redirect()->route('tasks.index')
            ->with('success', 'Task is already completed.');
    }

    return redirect()->route('tasks.index')
        ->with('success', 'Task marked as completed.');
}
}
