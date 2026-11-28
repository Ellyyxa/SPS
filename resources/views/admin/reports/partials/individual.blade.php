<article class="aggregate-report">
    <h2>{{ $report['title'] }}</h2>
    <p class="mt-2 font-bold">{{ $report['college'] }}</p>
    <dl class="report-metadata">
        <div><dt>Student name</dt><dd>{{ $report['student']['name'] }}</dd></div>
        <div><dt>Student ID</dt><dd>{{ $report['student']['student_id'] ?? 'Not recorded' }}</dd></div>
        <div><dt>Programme</dt><dd>{{ $report['student']['programme'] ?? 'Not recorded' }}</dd></div>
        <div><dt>Course</dt><dd>{{ $report['student']['course'] ?? 'Not recorded' }}</dd></div>
        <div><dt>Semester</dt><dd>{{ $report['student']['semester'] ?? 'Not recorded' }}</dd></div>
        <div><dt>Reporting period (inclusive)</dt><dd>{{ $report['filters']['start_date'] }} to {{ $report['filters']['end_date'] }}</dd></div>
        <div><dt>Timezone</dt><dd>{{ $report['timezone'] }}</dd></div>
        <div><dt>Generated at</dt><dd>{{ $report['generated_at'] }}</dd></div>
    </dl>
    @if($report['check_ins'] === 0)
        @if($report['available_history']['entries'] === 0)
            <p class="report-notice">This student has no recorded emotion history.</p>
        @else
            <p class="report-notice">No check-ins fall within the selected period. Recorded emotion history exists outside this range ({{ $report['available_history']['first_date'] }} to {{ $report['available_history']['last_date'] }}). Review the dates before interpreting zero values.</p>
        @endif
    @endif
    <div class="report-metrics">
        <div><h3>Recorded check-in days</h3><p>{{ $report['check_ins'] }}</p></div>
        <div><h3>Selected calendar days</h3><p>{{ $report['calendar_days'] }}</p></div>
        <div><h3>Recorded participation</h3><p>{{ $report['participation_percentage'] }}%</p></div>
        <div><h3>Tasks due in period</h3><p>{{ $report['tasks']['total'] }}</p></div>
    </div>
    <h3>Emotion category distribution</h3>
    <div class="report-table-wrap"><table><thead><tr><th scope="col">Emotion category</th><th scope="col">Check-in entries</th></tr></thead><tbody>
        @foreach($report['distribution'] as $category => $count)<tr><th scope="row">{{ $category }}</th><td>{{ $count }}</td></tr>@endforeach
    </tbody></table></div>
    <h3>Date-based emotion history</h3>
    <div class="report-table-wrap"><table><thead><tr><th scope="col">Represented date (Malaysia)</th><th scope="col">Emotion category</th></tr></thead><tbody>
        @forelse($report['history'] as $mood)<tr><td>{{ $mood->date->format('d M Y') }}</td><td>{{ $mood->mood }}</td></tr>
        @empty<tr><td colspan="2">No check-ins in this reporting period.</td></tr>@endforelse
    </tbody></table></div>
    <h3>Current task status — tasks due in the reporting period</h3>
    <div class="report-table-wrap"><table><thead><tr><th scope="col">Task metric</th><th scope="col">Value</th></tr></thead><tbody>
        <tr><th scope="row">Total due tasks</th><td>{{ $report['tasks']['total'] }}</td></tr>
        <tr><th scope="row">Currently completed</th><td>{{ $report['tasks']['completed'] }}</td></tr>
        <tr><th scope="row">Currently pending</th><td>{{ $report['tasks']['pending'] }}</td></tr>
        <tr><th scope="row">Current completion</th><td>{{ $report['tasks']['completion_percentage'] }}%</td></tr>
    </tbody></table></div>
    @if($report['tasks']['total'] === 0)<p class="report-notice">No tasks are due within this reporting period. Tasks outside the due-date range are excluded.</p>@endif
    <section class="report-definitions" aria-label="Definitions and privacy">
        <h3>Definitions and limitations</h3>
        @foreach($report['definitions'] as $definition)<p>{{ $definition }}</p>@endforeach
        <p>No psychological diagnosis, automated risk score or student ranking is generated.</p>
    </section>
</article>
