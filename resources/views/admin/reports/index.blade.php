@extends('layouts.admin')
@section('content')
@php
    $formFilters = $report['filters'];
    foreach ($formFilters as $key => $value) {
        $oldValue = old($key);
        if (is_string($oldValue)) {
            $formFilters[$key] = $oldValue;
        }
    }
@endphp
<div class="mb-6">
    <p class="text-sm font-bold uppercase tracking-[.18em] text-purple-700">Student monitoring</p>
    <h1 class="student-page-title mt-1">Admin Reports</h1>
    <p class="mt-2 text-sm text-slate-600">Preview privacy-safe aggregate reports for Unit Psikologi dan Kerjaya before printing or downloading.</p>
</div>
<p class="mb-5"><a class="admin-button-secondary" href="{{ route('admin.reports.students.index') }}">Student Monitoring — named student previews</a></p>
<section class="admin-card p-5">
    <h2 class="text-lg font-extrabold text-purple-950">Report filters</h2>
    @if($errors->any())
        <div role="alert" class="my-3 rounded-lg bg-red-50 p-3 text-sm text-red-800">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif
    <form method="GET" action="{{ route('admin.reports.index') }}" class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <label class="text-sm font-bold">Report type
            <select name="report_type" class="admin-input mt-2">
                <option value="overall" @selected($formFilters['report_type'] === 'overall')>Overall Student Report</option>
                <option value="cohort" @selected($formFilters['report_type'] === 'cohort')>Programme / Course / Semester Aggregate Report</option>
                <option disabled>Individual reports — open Student Monitoring</option>
            </select>
        </label>
        <label class="text-sm font-bold">Start date (Malaysia)
            <input class="admin-input mt-2" type="date" name="start_date" required max="{{ today('Asia/Kuala_Lumpur')->toDateString() }}" value="{{ $formFilters['start_date'] }}">
        </label>
        <label class="text-sm font-bold">End date (Malaysia)
            <input class="admin-input mt-2" type="date" name="end_date" required max="{{ today('Asia/Kuala_Lumpur')->toDateString() }}" value="{{ $formFilters['end_date'] }}">
        </label>
        <label class="text-sm font-bold">Programme
            <select class="admin-input mt-2" name="programme">
                <option value="">All programmes</option>
                @foreach(config('academic.programmes') as $value => $label)
                    <option value="{{ $value }}" @selected($formFilters['programme'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-sm font-bold">Course
            <select class="admin-input mt-2" name="course">
                <option value="">All courses</option>
                @foreach($courses as $value)
                    <option value="{{ $value }}" @selected($formFilters['course'] === $value)>{{ $value }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-sm font-bold">Semester
            <select class="admin-input mt-2" name="semester">
                <option value="">All semesters</option>
                @foreach($semesters as $value)
                    <option value="{{ $value }}" @selected((string)$formFilters['semester'] === (string)$value)>{{ $value }}</option>
                @endforeach
            </select>
        </label>
        <div class="flex flex-wrap gap-2 sm:col-span-2 xl:col-span-3">
            <button class="admin-button" type="submit">Preview report</button>
            <a class="admin-button-secondary" href="{{ route('admin.reports.index') }}">Reset</a>
        </div>
    </form>
    <p class="mt-3 text-sm text-slate-600">Cohort reports require at least one cohort filter. Maximum reporting period: five years. Individual reports require a separate approved scope.</p>
</section>
<section class="admin-card mt-6 p-5" aria-labelledby="report-preview-heading">
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <h2 id="report-preview-heading" class="text-xl font-extrabold text-purple-950">Report preview</h2>
        <div class="flex flex-wrap gap-2">
            <a class="admin-button-secondary" target="_blank" rel="noopener" href="{{ route('admin.reports.print', $report['filters']) }}">Print / Save as PDF <span class="sr-only">(opens a new tab)</span></a>
            <a class="admin-button" href="{{ route('admin.reports.excel', $report['filters']) }}">Download Excel (.xlsx)</a>
        </div>
    </div>
    <p class="mb-4 text-sm text-slate-600">Exports use the applied filters shown below. After changing filters, select Preview report before exporting. Figures are refreshed at export time.</p>
    @include('admin.reports.partials.report')
</section>
@endsection
