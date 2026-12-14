<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\StudentActivation;
use App\Services\DemoModeSafetyGuard;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;

class AdminStudentController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            // Keep legacy course filtering available for historical records; the selector itself offers only current choices.
            'course' => ['nullable', 'string', 'max:255'],
            'semester' => ['nullable', 'string', Rule::in(array_keys(config('academic.semesters')))],
        ]);
        $students = User::where('role', 'student')
            ->when($request->filled('search'), fn ($query) => $query->where(fn ($inner) => $inner->where('name', 'like', '%'.$request->string('search').'%')->orWhere('student_id', 'like', '%'.$request->string('search').'%')))
            ->when($request->filled('programme'),fn ($query) => $query->where('programme', $request->string('programme')))
            ->when(isset($filters['course']) && $filters['course'] !== '', fn ($query) => $query->where('course', $filters['course']))
            ->when(isset($filters['semester']) && $filters['semester'] !== '', fn ($query) => $query->where('semester', $filters['semester']))
            ->withCount(['tasks', 'tasks as completed_tasks' => fn ($query) => $query->where('status', 'Completed')])
            ->orderBy('name')
            ->paginate(12)
            ->withQueryString();

        $courses = array_keys(config('academic.courses'));
        $semesters = array_keys(config('academic.semesters'));
        $activityMetricsSafe = app(DemoModeSafetyGuard::class)->reportsAreSafe();

        return view('admin.students.index', compact('students', 'courses', 'semesters', 'activityMetricsSafe'));
    }

    public function create()
{
    return view('admin.students.create');
}

public function store(Request $request)
{
    $validated = $request->validate([
        'student_id' => ['required', 'string', 'max:255', 'unique:users,student_id'],
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
        'programme' => ['required', 'string', Rule::in(array_keys(config('academic.programmes')))],
        'course' => ['required', 'string', Rule::in(array_keys(config('academic.courses')))],
        'semester' => ['required', 'string', Rule::in(array_keys(config('academic.semesters')))],
        'password' => ['required', 'confirmed', Rules\Password::defaults()],
    ]);

    $student = User::create([
        'student_id' => $validated['student_id'],
        'name' => $validated['name'],
        'email' => $validated['email'],
        'programme' => $validated['programme'],
        'course' => $validated['course'],
        'semester' => $validated['semester'],
        'password' => Hash::make($validated['password']),
        'role' => 'student',
    ]);

    event(new Registered($student));

    return redirect()
        ->route('admin.students.show', $student)
        ->with('success', 'Student account created successfully.');
}

    public function destroy(User $user)
    {
        DB::transaction(function () use ($user) {
            $student = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($student->role === 'student', 404);

            // Preserve authorization history and notifications sent to other users.
            if (Schema::hasTable('support_staff_authorizations')) {
                abort_if(DB::table('support_staff_authorizations')
                    ->where('user_id', $student->id)
                    ->orWhere('granted_by', $student->id)
                    ->orWhere('revoked_by', $student->id)
                    ->exists(), 409, 'This account is linked to institutional authorization history.');
            }

            // Lock task rows before checking for cross-user notification references.
            $student->tasks()->getQuery()->toBase()->lockForUpdate()->pluck('id');
            abort_if(DB::table('notifications')
                ->where('user_id', '<>', $student->id)
                ->where(fn ($query) => $query->where('admin_id', $student->id)
                    ->orWhereIn('task_id', $student->tasks()->select('id')))
                ->exists(), 409, 'This account is linked to notifications for other users.');

            Password::broker(StudentActivation::BROKER)->deleteToken($student);
            Password::broker()->deleteToken($student);
            if (! $student->delete()) {
                throw new \RuntimeException('Student account deletion could not be completed.');
            }
        });

        return redirect()->route('admin.students.index')->with('success', 'Student account deleted.');
    }

    public function show(User $user)
    {
        abort_unless($user->role === 'student', 404);

        $user->loadCount([
            'tasks',
            'tasks as completed_tasks' => fn ($query) => $query->where('status', 'Completed'),
            'tasks as pending_tasks' => fn ($query) => $query->where('status', 'Pending'),
        ]);
        $moods = $user->moods()->select(['id', 'user_id', 'mood', 'date'])
            ->latest('date')->latest('id')->take(12)->get();

        return view('admin.students.show', compact('user', 'moods'));
    }

    public function edit(User $user)
{
    abort_unless($user->role === 'student', 404);

    return view('admin.students.edit', compact('user'));
}

public function update(Request $request, User $user)
{
    abort_unless($user->role === 'student', 404);

    // An unchanged field is excluded from the write, preserving even legacy blanks
    // and whitespace that TrimStrings/ConvertEmptyStringsToNull remove on input.
    $unchangedAcademic = function (string $field) use ($request, $user): bool {
        $existing = $user->getAttribute($field);
        $normalized = is_string($existing) ? Str::trim($existing) : $existing;
        $normalized = $normalized === '' ? null : $normalized;

        return $request->input($field) === $existing || $request->input($field) === $normalized;
    };

    $validated = $request->validate([
        'student_id' => [
            'required',
            'string',
            'max:255',
            'unique:users,student_id,' . $user->id,
        ],
        'name' => [
            'required',
            'string',
            'max:255',
        ],
        'email' => [
            'required',
            'string',
            'lowercase',
            'email',
            'max:255',
            'unique:users,email,' . $user->id,
        ],
        'programme' => [
            Rule::excludeIf(fn () => $unchangedAcademic('programme')),
            'sometimes', 'required', 'string', Rule::in(array_keys(config('academic.programmes'))),
        ],
        'course' => [
            Rule::excludeIf(fn () => $unchangedAcademic('course')),
            'sometimes',
            'required',
            'string',
            Rule::in(array_keys(config('academic.courses'))),
        ],
        'semester' => [
            Rule::excludeIf(fn () => $unchangedAcademic('semester')),
            'sometimes',
            'required',
            'string',
            Rule::in(array_keys(config('academic.semesters'))),
        ],
    ]);

    DB::transaction(function () use ($user, $validated) {
        $student = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        abort_unless($student->role === 'student', 404);
        if ($student->isPendingStudent() && isset($validated['email']) && $validated['email'] !== $student->email) {
            Password::broker(StudentActivation::BROKER)->deleteToken($student);
        }
        $student->fill($validated);
        if ($student->isDirty('email')) {
            $student->email_verified_at = null;
        }
        if (! $student->saveOrFail()) {
            throw new \RuntimeException('Student account update could not be saved.');
        }
    });

    return redirect()
        ->route('admin.students.show', $user)
        ->with('success', 'Student account updated successfully.');
}
}
