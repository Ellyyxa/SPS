@php
    $formFilters = $filters;
    foreach ($formFilters as $key => $value) {
        $oldValue = old($key);
        if (is_string($oldValue)) {
            $formFilters[$key] = $oldValue;
        }
    }
@endphp
@if($errors->any())
    <div role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">
        @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
    </div>
@endif
<form method="GET" action="{{ $filterAction }}" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
    @isset($courses)
        <label class="text-sm font-bold">Student name or ID
            <input class="admin-input mt-2" name="search" maxlength="255" value="{{ $formFilters['search'] }}" placeholder="Search current student accounts">
        </label>
    @else
        @foreach(['programme', 'course', 'semester', 'search'] as $field)
            <input type="hidden" name="{{ $field }}" value="{{ $filters[$field] }}">
        @endforeach
    @endisset
    <label class="text-sm font-bold">Start date (Malaysia)
        <input class="admin-input mt-2" type="date" name="start_date" required max="{{ today('Asia/Kuala_Lumpur')->toDateString() }}" value="{{ $formFilters['start_date'] }}">
    </label>
    <label class="text-sm font-bold">End date (Malaysia)
        <input class="admin-input mt-2" type="date" name="end_date" required max="{{ today('Asia/Kuala_Lumpur')->toDateString() }}" value="{{ $formFilters['end_date'] }}">
    </label>
    @isset($courses)
        <label class="text-sm font-bold">Programme
            <select name="programme" class="admin-input mt-2"><option value="">All programmes</option>
                @foreach(config('academic.programmes') as $value => $label)<option value="{{ $value }}" @selected($formFilters['programme'] === $value)>{{ $label }}</option>@endforeach
            </select>
        </label>
        <label class="text-sm font-bold">Course
            <select name="course" class="admin-input mt-2"><option value="">All courses</option>
                @foreach($courses as $value)<option value="{{ $value }}" @selected($formFilters['course'] === $value)>{{ $value }}</option>@endforeach
            </select>
        </label>
        <label class="text-sm font-bold">Semester
            <select name="semester" class="admin-input mt-2"><option value="">All semesters</option>
                @foreach($semesters as $value)<option value="{{ $value }}" @selected((string)$formFilters['semester'] === (string)$value)>{{ $value }}</option>@endforeach
            </select>
        </label>
    @endisset
    <div class="flex flex-wrap items-end gap-2">
        <button class="admin-button" type="submit">Preview monitoring</button>
        <a class="admin-button-secondary" href="{{ $filterAction }}">Reset</a>
    </div>
</form>
