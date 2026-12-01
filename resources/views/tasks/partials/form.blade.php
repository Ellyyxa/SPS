@php
    // Malformed array/object input should show validation errors, not break rendering.
    $fieldValue = function ($field, $default = '') {
        $value = old($field, $default);
        return is_scalar($value) ? (string) $value : '';
    };
    $selectedPriority = $fieldValue('priority', $task?->priority ?? 'Medium');
    $selectedDifficulty = $fieldValue('difficulty', $task?->difficulty ?? 1);
@endphp
<div class="grid gap-5">
    @if($errors->any())
        <div class="rounded-xl bg-rose-50 p-4 text-sm text-rose-700" role="alert">
            <p class="font-extrabold">Please check the task details.</p>
            <ul class="mt-2 list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <div>
        <label for="task-title" class="text-sm font-extrabold">Title</label>
        <input id="task-title" class="mt-2 block w-full rounded-xl border-slate-300" type="text" name="title" maxlength="255" value="{{ $fieldValue('title', $task?->title) }}" required>
        @error('title')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
    </div>
    <div>
        <label for="task-description" class="text-sm font-extrabold">Description</label>
        <textarea id="task-description" class="mt-2 block w-full rounded-xl border-slate-300" name="description" rows="4">{{ $fieldValue('description', $task?->description) }}</textarea>
        @error('description')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
    </div>
    <div class="grid gap-5 sm:grid-cols-3">
        <div>
            <label for="task-due-date" class="text-sm font-extrabold">Due Date</label>
            <input id="task-due-date" class="mt-2 block w-full rounded-xl border-slate-300" type="date" name="due_date" min="1000-01-01" max="9999-12-31" value="{{ $fieldValue('due_date', $task?->due_date) }}" required>
            @error('due_date')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="task-priority" class="text-sm font-extrabold">Priority</label>
            <select id="task-priority" class="mt-2 block w-full rounded-xl border-slate-300" name="priority" required>
                @if(!in_array($selectedPriority, ['Low', 'Medium', 'High'], true))<option value="{{ $selectedPriority }}" selected>{{ $selectedPriority ?: 'Choose priority' }}</option>@endif
                @foreach(['Low','Medium','High'] as $priority)<option value="{{ $priority }}" @selected($selectedPriority === $priority)>{{ $priority }}</option>@endforeach
            </select>
            @error('priority')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="task-difficulty" class="text-sm font-extrabold">Difficulty</label>
            <select id="task-difficulty" class="mt-2 block w-full rounded-xl border-slate-300" name="difficulty" required>
                @if(!in_array($selectedDifficulty, ['1', '2', '3'], true))<option value="{{ $selectedDifficulty }}" selected>{{ $selectedDifficulty ?: 'Choose difficulty' }}</option>@endif
                @foreach([1=>'Easy',2=>'Medium',3=>'Hard'] as $value=>$label)<option value="{{ $value }}" @selected($selectedDifficulty === (string) $value)>{{ $label }}</option>@endforeach
            </select>
            @error('difficulty')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
        </div>
    </div>
    <div class="flex justify-end gap-3 pt-2">
        <a class="student-button-secondary" href="{{ route('tasks.index') }}">Cancel</a>
        <button class="student-button" type="submit">{{ $submit }}</button>
    </div>
</div>
