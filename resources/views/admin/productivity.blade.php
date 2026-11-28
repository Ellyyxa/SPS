@extends('layouts.admin')
@section('content')
<div class="mb-8"><p class="text-sm font-bold uppercase tracking-[.18em] text-blue-700">Student monitoring</p><h1 class="student-page-title mt-1">Productivity Report</h1>
<p class="mt-2 text-sm text-slate-600">Current task status across all dates for the selected current student accounts. This is not historical completion activity. Cards cover all matching students, not just this page.</p></div>
<div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
@foreach(['students'=>'Matching students','tasks'=>'Total tasks','completed'=>'Currently completed','pending'=>'Currently pending'] as $key=>$label)<div class="admin-stat"><p>{{ $label }}</p><p>{{ $summary[$key] }}</p></div>@endforeach
</div>
<section class="admin-card mt-6 overflow-hidden">
<form method="GET" class="grid gap-3 p-5 sm:grid-cols-2 xl:grid-cols-5" data-admin-filter>
<label class="text-sm font-bold">Student name or ID<input class="admin-input mt-2 w-full" name="search" value="{{ request('search') }}" data-filter-search placeholder="Search student name or ID"></label>
<label class="text-sm font-bold">Programme<select class="admin-input mt-2 w-full" name="programme"><option value="">All programmes</option>@foreach(config('academic.programmes') as $value=>$label)<option value="{{ $value }}" @selected(request('programme')===$value)>{{ $label }}</option>@endforeach</select></label>
<label class="text-sm font-bold">Course<select class="admin-input mt-2 w-full" name="course"><option value="">All courses</option>@foreach($courses as $value)<option value="{{ $value }}" @selected(request('course')===$value)>{{ $value }}</option>@endforeach</select></label>
<label class="text-sm font-bold">Semester<select class="admin-input mt-2 w-full" name="semester"><option value="">All semesters</option>@foreach($semesters as $value)<option value="{{ $value }}" @selected((string)request('semester')===(string)$value)>{{ $value }}</option>@endforeach</select></label>
<div class="flex flex-wrap items-end gap-2"><button class="admin-button">Apply filters</button><a class="admin-button-secondary" href="{{ route('admin.productivity') }}">Reset</a></div>
@if($errors->any())<div class="sm:col-span-2 text-sm text-red-700" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
</form>
<div class="overflow-x-auto"><table class="admin-table"><thead><tr><th>Student</th><th>Total</th><th>Completed now</th><th>Pending now</th><th>Current completion rate</th><th>Stored avg priority score</th></tr></thead><tbody>
@forelse($students as $student)@php($rate=$student->tasks_count?round($student->completed_tasks/$student->tasks_count*100):0)
<tr><td><a class="font-extrabold text-purple-800" href="{{ route('admin.students.show',$student) }}">{{ $student->name }}</a><small class="block">{{ $student->student_id }}</small></td><td>{{ $student->tasks_count }}</td><td>{{ $student->completed_tasks }}</td><td>{{ $student->pending_tasks }}</td><td>{{ $rate }}%</td><td>{{ number_format($student->tasks_avg_priority_score??0,2) }}</td></tr>
@empty<tr><td colspan="6" class="text-center">No students found.</td></tr>@endforelse
</tbody></table></div><p class="px-5 text-sm text-slate-600">Stored priority scores describe task urgency, not student wellbeing or academic performance.</p><div class="p-5">{{ $students->links() }}</div>
</section>
@endsection