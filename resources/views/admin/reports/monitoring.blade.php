@extends('layouts.admin')
@section('content')
<div class="mb-6">
    <p class="text-sm font-bold uppercase tracking-[.18em] text-purple-700">Restricted admin access</p>
    <h1 class="student-page-title mt-1">Student Monitoring</h1>
    <p class="mt-2 text-sm text-slate-600">Current student accounts and recorded check-ins by represented date. Check-ins are optional.</p>
    <a class="admin-button-secondary mt-3" href="{{ route('admin.reports.index') }}">Aggregate reports</a>
</div>
<section class="admin-card p-5">
    @include('admin.reports.partials.monitoring-filters', ['filterAction' => route('admin.reports.students.index')])
    <p class="mt-4 text-sm text-slate-600">Applied period: {{ $filters['start_date'] }} to {{ $filters['end_date'] }} (inclusive), Asia/Kuala_Lumpur. {{ $students->total() }} matching current student accounts.</p>
</section>
<section class="admin-card mt-6 overflow-hidden">
    <div class="overflow-x-auto"><table class="admin-table">
        <caption class="p-4 text-left font-bold text-purple-950">Select a student for a restricted, note-free report preview</caption>
        <thead><tr><th scope="col">Student</th><th scope="col">Student ID</th><th scope="col">Programme</th><th scope="col">Course</th><th scope="col">Semester</th><th scope="col">Recorded check-ins</th><th scope="col">Report</th></tr></thead>
        <tbody>
        @forelse($students as $student)
            <tr><td>{{ $student->name }}</td><td>{{ $student->student_id ?? 'Not recorded' }}</td><td>{{ $student->programme ?? 'Not recorded' }}</td><td>{{ $student->course ?? 'Not recorded' }}</td><td>{{ $student->semester ?? 'Not recorded' }}</td><td>{{ $student->check_in_count }}</td>
                <td><a class="font-bold text-purple-800 underline" href="{{ route('admin.reports.students.show', ['student' => $student->id] + $filters) }}">Preview <span class="sr-only">{{ $student->name }} report</span></a></td></tr>
        @empty
            <tr><td colspan="7">No current student accounts match these filters. Check the search and academic filters.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <p class="px-5 py-3 text-sm text-slate-600">Zero means no check-in recorded in this period, not a negative emotion. Open a preview to distinguish no recorded history from records outside the selected dates.</p>
    <div class="p-5">{{ $students->links() }}</div>
</section>
@endsection
