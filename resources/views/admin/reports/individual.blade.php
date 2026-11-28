@extends('layouts.admin')
@section('content')
<div class="mb-6">
    <h1 class="student-page-title">Individual Student Monitoring</h1>
    <p class="mt-2 text-sm text-slate-600">Restricted admin preview for existing student monitoring. Private notes are excluded.</p>
    <a class="admin-button-secondary mt-3" href="{{ route('admin.reports.students.index', $report['filters']) }}">Back to Student Monitoring</a>
</div>
<section class="admin-card p-5">
    @include('admin.reports.partials.monitoring-filters', ['filters' => $report['filters'], 'filterAction' => route('admin.reports.students.show', ['student' => $report['student']['id']])])
</section>
<section class="admin-card mt-6 p-5">
    @can('export-identifiable-student-reports', (string)$report['student']['id'])
        <div class="mb-4 flex flex-wrap gap-2">
            <a class="admin-button-secondary" target="_blank" rel="noopener" href="{{ route('admin.reports.students.print', ['student' => $report['student']['id']] + $report['filters']) }}">Print / Save as PDF <span class="sr-only">(opens a new tab)</span></a>
            <a class="admin-button" href="{{ route('admin.reports.students.excel', ['student' => $report['student']['id']] + $report['filters']) }}">Download individual Excel</a>
        </div>
    @else
        <div class="report-notice" role="status">
            <p>Identifiable print/PDF and Excel exports are disabled pending college approval of staff access and disclosure policy.</p>
            <div class="mt-2 flex flex-wrap gap-2"><button type="button" class="admin-button-secondary" disabled>Individual Print / PDF unavailable</button><button type="button" class="admin-button-secondary" disabled>Individual Excel unavailable</button></div>
        </div>
    @endcan
    @include('admin.reports.partials.individual')
    <p class="mt-4 text-sm text-slate-600">Preview history is paginated; the summary counts cover the entire selected period.</p>
    <div class="mt-4">{{ $report['history']->links() }}</div>
</section>
@endsection
