<article class="aggregate-report">
    <h2>{{ $report['title'] }}</h2>
    <dl class="report-metadata">
        <div><dt>Reporting period (inclusive)</dt><dd>{{ $report['filters']['start_date'] }} to {{ $report['filters']['end_date'] }}</dd></div>
        <div><dt>Programme</dt><dd>{{ $report['filters']['programme'] ?: 'All programmes' }}</dd></div>
        <div><dt>Course</dt><dd>{{ $report['filters']['course'] !== '' ? $report['filters']['course'] : 'All courses' }}</dd></div>
        <div><dt>Semester</dt><dd>{{ $report['filters']['semester'] !== '' ? $report['filters']['semester'] : 'All semesters' }}</dd></div>
        <div><dt>Timezone</dt><dd>{{ $report['timezone'] }}</dd></div>
        <div><dt>Generated at</dt><dd>{{ $report['generated_at'] }}</dd></div>
    </dl>
    @if($report['students'] === 0)
        <p class="report-notice">No current student accounts match these filters.</p>
    @elseif($report['small_cohort'])
        <p class="report-notice" role="status">Activity statistics are withheld because fewer than five current student accounts match this cohort.</p>
    @elseif($report['mood_entries'] === 0 && $report['tasks']['total'] === 0)
        <p class="report-notice">No check-ins or tasks due in the selected period. Check the applied cohort and date filters; recorded mood dates and task due dates may fall outside this range.</p>
    @endif
    <div class="report-metrics">
        @foreach([
            'Current student accounts' => $report['students'],
            'Unique check-in participants' => $report['participants'],
            'Period participation' => $report['participation_percentage'] === null ? null : $report['participation_percentage'].'%',
            'Check-in entries' => $report['mood_entries'],
        ] as $label => $value)
            <div><h3>{{ $label }}</h3><p>{{ $value ?? 'Withheld' }}</p></div>
        @endforeach
    </div>
    <h3>Emotion distribution by represented date</h3>
    @if($report['emotions_withheld'])
        <p class="report-notice">The entire emotion distribution is withheld to protect a small cohort or a group with fewer than five participating students.</p>
    @endif
    <div class="report-table-wrap"><table>
        <caption class="sr-only">Check-in entry counts for all five emotion categories</caption>
        <thead><tr><th scope="col">Emotion category</th><th scope="col">Check-in entries</th></tr></thead>
        <tbody>@foreach($report['distribution'] as $category => $count)
            <tr><th scope="row">{{ $category }}</th><td>{{ $count ?? 'Withheld' }}</td></tr>
        @endforeach</tbody>
    </table></div>
    <h3>Current status of tasks due in the reporting period</h3>
    <div class="report-table-wrap"><table>
        <caption class="sr-only">Task totals and current completion percentage</caption>
        <thead><tr><th scope="col">Task metric</th><th scope="col">Value</th></tr></thead>
        <tbody>
            <tr><th scope="row">Total tasks due in period</th><td>{{ $report['tasks']['total'] ?? 'Withheld' }}</td></tr>
            <tr><th scope="row">Currently completed</th><td>{{ $report['tasks']['completed'] ?? 'Withheld' }}</td></tr>
            <tr><th scope="row">Currently pending</th><td>{{ $report['tasks']['pending'] ?? 'Withheld' }}</td></tr>
            <tr><th scope="row">Current completion percentage</th><td>{{ $report['tasks']['completion_percentage'] === null ? 'Withheld' : $report['tasks']['completion_percentage'].'%' }}</td></tr>
        </tbody>
    </table></div>
    <section class="report-definitions" aria-label="Report definitions and limitations">
        <h3>Definitions, privacy and limitations</h3>
        @foreach($report['definitions'] as $definition)<p>{{ $definition }}</p>@endforeach
        <p>Withheld values are not zero. No diagnoses, emotional risk scores or student rankings are produced.</p>
    </section>
</article>
