@extends('layouts.admin')

@section('content')
<div class="space-y-6">
    <div>
        <a href="{{ route('admin.students.index') }}" class="text-sm font-semibold text-blue-700">Back to Student Accounts</a>
        <h1 class="student-page-title mt-2">Import Students</h1>
    </div>

    <section class="space-y-4 rounded-3xl bg-white p-6 shadow-sm">
        <p>Upload a UTF-8 CSV or XLSX roster, up to 1 MB and 250 students. New SPS XLSX templates contain Instructions and Students worksheets; only data from the Students worksheet is imported. Existing supported single-sheet XLSX files and CSV files remain accepted. Course values must be one of: BAK, KPD, BPM, OPP, KMK, HBP, HSK. Semester values must be 1, 2, 3, or 4. Format student IDs as text in Excel to preserve leading zeros.</p>
        @unless ($creationEnabled)
            <p class="text-amber-900">Account creation is disabled for this deployment. You can still preview the roster.</p>
        @endunless
        <div class="flex flex-wrap gap-4">
            <a href="{{ route('admin.students.import.template') }}" class="font-semibold text-blue-700">Download CSV template</a>
            <a href="{{ route('admin.students.import.template.xlsx') }}" class="font-semibold text-blue-700">Download XLSX template</a>
        </div>
        <form method="POST" action="{{ route('admin.students.import.preview') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-4">
            @csrf
            <div>
                <label for="roster" class="mb-1 block text-sm font-semibold">Student roster</label>
                <input id="roster" name="roster" type="file" accept=".csv,.xlsx" required>
            </div>
            <button class="admin-button" type="submit">Preview roster</button>
        </form>
        @if ($error || $errors->any())
            <div role="alert" class="text-red-700">{{ $error ?? $errors->first() }}</div>
        @endif
    </section>

    @if ($preview)
        <section class="space-y-4 rounded-3xl bg-white p-6 shadow-sm">
            <h2 class="text-xl font-semibold">{{ $result ? 'Confirmation result' : 'Import preview' }}</h2>
            @if ($result)
                <p role="status">{{ $result['created'] }} students created with Pending Activation status. The mail transport accepted {{ $result['accepted'] }} invitations.</p>
                @if ($result['failed'])
                    <div role="alert" class="rounded-xl bg-amber-50 p-4 text-amber-900">
                        <p>{{ count($result['failed']) }} invitations could not be sent. Open the student records to retry.</p>
                        <ul class="mt-2 list-disc pl-5">
                            @foreach ($result['failed'] as $studentId => $rosterId)
                                <li><a class="underline" href="{{ route('admin.students.show', $studentId) }}">{{ $rosterId }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @else
                <p>Preview expires in 10 minutes. Duplicate rows are included in the invalid count.</p>
            @endif

            <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                @foreach (['total' => 'Total rows', 'valid' => 'Valid rows', 'invalid' => 'Invalid rows', 'duplicates' => 'Duplicate rows'] as $key => $label)
                    <div class="rounded-xl bg-slate-50 p-3">
                        <dt class="text-sm text-slate-600">{{ $label }}</dt>
                        <dd class="text-xl font-semibold">{{ $preview[$key] }}</dd>
                    </div>
                @endforeach
            </dl>

            @if ($preview['invalid'])
                <h3 class="font-semibold">Rows that need correction</h3>
                <ul class="list-disc space-y-2 pl-6">
                    @foreach ($preview['rows'] as $number => $row)
                        @if ($row['errors'])
                            <li>Row {{ $number }} — {{ implode(' ', $row['errors']) }}</li>
                        @endif
                    @endforeach
                </ul>
                @if ($token)
                    <form method="POST" action="{{ route('admin.students.import.errors') }}">
                        @csrf
                        <input name="preview_token" type="hidden" value="{{ $token }}">
                        <button class="font-semibold text-blue-700" type="submit">Download validation errors</button>
                    </form>
                @endif
            @endif

            <h3 class="font-semibold">{{ $result ? 'Reviewed student accounts' : 'Proposed student accounts' }}</h3>
            @forelse ($preview['proposed'] as $number => $fields)
                @if ($loop->first)
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50">
                                <tr>
                                    @foreach (['Row', 'Student ID', 'Name', 'Email', 'Programme', 'Course', 'Semester'] as $heading)
                                        <th scope="col" class="px-3 py-2">{{ $heading }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                @endif
                <tr class="border-t border-slate-100">
                    <th scope="row" class="px-3 py-2">{{ $number }}</th>
                    @foreach (\App\Services\StudentRoster::HEADERS as $field)
                        <td class="px-3 py-2">{{ $fields[$field] }}</td>
                    @endforeach
                </tr>
                @if ($loop->last)
                            </tbody>
                        </table>
                    </div>
                @endif
            @empty
                <p>No rows are eligible.</p>
            @endforelse

            @if ($creationEnabled && $token && $preview['valid'])
                <form method="POST" action="{{ route('admin.students.import.confirm') }}" class="space-y-3">
                    @csrf
                    <input name="preview_token" type="hidden" value="{{ $token }}">
                    <label class="flex items-center gap-2">
                        <input name="reviewed" type="checkbox" value="1" required>
                        I reviewed the proposed accounts and authorize creation and email invitations.
                    </label>
                    <button class="admin-button" type="submit">Create students and send invitations</button>
                </form>
            @endif
        </section>
    @endif
</div>
@endsection
