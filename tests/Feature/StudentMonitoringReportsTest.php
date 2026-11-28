<?php

use App\Models\User;
use App\Services\IndividualReportWorkbook;
use App\Services\StudentMonitoringReport;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function () {
    Mail::fake();
    Notification::fake();
    $this->travelTo(Carbon::parse('2026-11-27 00:30:00', 'Asia/Kuala_Lumpur'));
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->alpha = User::factory()->create(['role' => 'student', 'name' => 'Monitoring Alpha', 'student_id' => 'MON-A', 'programme' => 'SVM', 'course' => 'Synthetic A', 'semester' => '1']);
    $this->beta = User::factory()->create(['role' => 'student', 'name' => 'Monitoring Beta', 'student_id' => 'MON-B', 'programme' => 'DVM', 'course' => 'Synthetic B', 'semester' => '2']);
    $this->gamma = User::factory()->create(['role' => 'student', 'name' => 'Monitoring Gamma', 'student_id' => 'MON-C', 'programme' => 'SVM', 'course' => 'Synthetic A', 'semester' => '2']);
    foreach ([[$this->alpha, '2026-11-25', 'Happy'], [$this->alpha, '2026-11-26', 'Neutral'], [$this->alpha, '2025-01-01', 'Sad'], [$this->beta, '2026-11-26', 'Stress'], [$this->admin, '2026-11-26', 'Angry']] as [$user, $date, $mood]) {
        $user->moods()->create(['date' => $date, 'mood' => $mood, 'note' => 'PRIVATE_MONITORING_NOTE']);
    }
    foreach ([[$this->alpha, '2026-11-25', 'Completed'], [$this->alpha, '2026-11-26', 'Pending'], [$this->alpha, '2026-11-27', 'Completed'], [$this->beta, '2026-11-26', 'Pending']] as [$user, $due, $status]) {
        $user->tasks()->create(['title' => 'PRIVATE_TASK_TITLE', 'description' => 'PRIVATE_TASK_DESCRIPTION', 'due_date' => $due, 'status' => $status, 'priority' => 'Medium', 'difficulty' => 2]);
    }
    $this->filters = ['start_date' => '2026-11-25', 'end_date' => '2026-11-26'];
});

afterEach(function () {
    $this->travelBack();
});

function monitoringTestExportPermission(User $admin, User $student): void
{
    // Synthetic SQLite authorization only. The production gate remains false for every account.
    Gate::define(StudentMonitoringReport::EXPORT_GATE, fn (User $actor, string $target): bool => $actor->id === $admin->id && $target === (string) $student->id);
}

test('monitoring list shows only projected student identity and period check-in counts', function () {
    $response = $this->actingAs($this->admin)->get(route('admin.reports.students.index', $this->filters))->assertOk();
    $students = $response->viewData('students');
    expect($students->total())->toBe(3);
    expect($students->keyBy('id')[$this->alpha->id]->check_in_count)->toBe(2)
        ->and($students->keyBy('id')[$this->beta->id]->check_in_count)->toBe(1);
    foreach ($students as $student) {
        expect($student->id)->not->toBe($this->admin->id);
        expect($student->getAttributes())->not->toHaveKeys(['email', 'password', 'remember_token']);
    }
    $response->assertSee('MON-A')->assertSee('MON-B')->assertDontSee('PRIVATE_MONITORING_NOTE');
});

test('monitoring search and combined academic filters scope the same student list', function ($changes, $ids) {
    $expected = array_map(fn ($key) => $this->$key->id, $ids);
    $response = $this->actingAs($this->admin)->get(route('admin.reports.students.index', $this->filters + $changes))->assertOk();
    expect($response->viewData('students')->pluck('id')->all())->toBe($expected);
})->with([
    [['search' => 'MON-A'], ['alpha']],
    [['search' => 'Beta', 'programme' => 'DVM', 'course' => 'Synthetic B', 'semester' => '2'], ['beta']],
    [['programme' => 'SVM', 'course' => 'Synthetic A', 'semester' => '2'], ['gamma']],
    [['programme' => 'DVM', 'course' => 'Synthetic A'], []],
]);

test('monitoring pagination preserves filter query and bounded student results', function () {
    User::factory()->count(17)->create(['role' => 'student', 'programme' => 'SVM', 'course' => 'Paged Course', 'semester' => '1']);
    $response = $this->actingAs($this->admin)->get(route('admin.reports.students.index', $this->filters + ['course' => 'Paged Course']))->assertOk();
    $rows = $response->viewData('students');
    expect($rows->count())->toBe(15)->and($rows->total())->toBe(17)->and($rows->nextPageUrl())->toContain('course=Paged%20Course', 'start_date=2026-11-25');
});

test('individual preview contains only selected student and accurate date-scoped summaries', function () {
    $response = $this->actingAs($this->admin)->get(route('admin.reports.students.show', ['student' => $this->alpha->id] + $this->filters))->assertOk();
    $r = $response->viewData('report');
    expect($r['student']['name'])->toBe('Monitoring Alpha')->and($r['check_ins'])->toBe(2)->and($r['calendar_days'])->toBe(2)
        ->and($r['participation_percentage'])->toBe(100.0)->and($r['distribution'])->toBe(['Happy' => 1, 'Neutral' => 1, 'Sad' => 0, 'Stress' => 0, 'Angry' => 0])
        ->and($r['tasks'])->toBe(['total' => 2, 'completed' => 1, 'pending' => 1, 'completion_percentage' => 50.0]);
    expect($r['history']->first()->date->toDateString())->toBe('2026-11-26');
    foreach ($r['history'] as $mood) {
        expect($mood->getAttributes())->not->toHaveKey('note');
    }
    $response->assertSee('25 Nov 2026')->assertSee('26 Nov 2026')->assertSee('not historical completion activity')
        ->assertDontSee('Monitoring Beta')->assertDontSee('MON-B')->assertDontSee('PRIVATE_MONITORING_NOTE')->assertDontSee('PRIVATE_TASK_DESCRIPTION')
        ->assertDontSee($this->alpha->email)->assertSee('exports are disabled');
});

test('individual category history is paginated while totals cover all selected days', function () {
    for ($day = 1; $day <= 24; $day++) {
        $this->alpha->moods()->create(['date' => sprintf('2026-11-%02d', $day), 'mood' => 'Happy']);
    }
    $response = $this->actingAs($this->admin)->get(route('admin.reports.students.show', ['student' => $this->alpha->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-26']))->assertOk();
    $r = $response->viewData('report');
    expect($r['history']->count())->toBe(20)->and($r['history']->total())->toBe(26)->and($r['check_ins'])->toBe(26)
        ->and($r['history']->nextPageUrl())->toContain('history_page=2', 'start_date=2026-11-01');
});

test('student and nonmatching cohort targets are not valid report objects', function () {
    $this->actingAs($this->admin)->get(route('admin.reports.students.show', ['student' => $this->admin->id] + $this->filters))->assertNotFound();
    $this->get(route('admin.reports.students.show', ['student' => 999999] + $this->filters))->assertNotFound();
    $this->get(route('admin.reports.students.show', ['student' => $this->alpha->id, 'programme' => 'DVM'] + $this->filters))->assertNotFound();
});

test('students cannot access their own or another student admin report or exports', function () {
    $this->actingAs($this->alpha);
    foreach (['admin.reports.students.show', 'admin.reports.students.print', 'admin.reports.students.excel'] as $route) {
        foreach ([$this->alpha, $this->beta] as $student) {
            $this->get(route($route, ['student' => $student->id] + $this->filters))->assertForbidden();
        }
    }
    $this->get(route('admin.reports.students.index'))->assertForbidden();
});

test('guest monitoring access requires login', function () {
    foreach (['admin.reports.students.index', 'admin.reports.students.show', 'admin.reports.students.print', 'admin.reports.students.excel'] as $route) {
        $this->get(route($route, ['student' => $this->alpha->id] + $this->filters))->assertRedirect(route('login'));
    }
});

test('general admin and unrelated support authorization cannot export identifiable data', function () {
    $this->actingAs($this->admin);
    expect(Gate::allows(StudentMonitoringReport::EXPORT_GATE, (string) $this->alpha->id))->toBeFalse();
    Gate::define('access-student-support', fn (User $user) => true); // Independent permission cannot authorize reports.
    foreach (['admin.reports.students.print', 'admin.reports.students.excel'] as $route) {
        $this->get(route($route, ['student' => $this->alpha->id] + $this->filters))->assertForbidden();
    }
    $report = app(StudentMonitoringReport::class)->build((string) $this->alpha->id, [
        'search' => '', 'programme' => '', 'course' => '', 'semester' => '',
    ] + $this->filters);
    expect(fn () => app(IndividualReportWorkbook::class)->build($report))->toThrow(\Illuminate\Auth\Access\AuthorizationException::class);
    $this->get(route('admin.reports.excel', $this->filters))->assertOk()->assertDownload();
});

test('prepared individual print uses same summary and full bounded history only under scoped test grant', function () {
    monitoringTestExportPermission($this->admin, $this->alpha);
    $this->actingAs($this->admin);
    $preview = $this->get(route('admin.reports.students.show', ['student' => $this->alpha->id] + $this->filters))->assertOk()->viewData('report');
    $printed = $this->get(route('admin.reports.students.print', ['student' => $this->alpha->id] + $this->filters))->assertOk();
    $r = $printed->viewData('report');
    expect($r['student'])->toBe($preview['student'])->and($r['distribution'])->toBe($preview['distribution'])
        ->and($r['tasks'])->toBe($preview['tasks'])->and($r['history']->count())->toBe(2);
    $printed->assertSee('Kolej Vokasional Kuala Selangor')->assertSee('MON-A')->assertSee('Print / Save as PDF')
        ->assertDontSee('PRIVATE_MONITORING_NOTE')->assertDontSee('admin-sidebar')->assertDontSee('MON-B');
    $this->get(route('admin.reports.students.print', ['student' => $this->beta->id] + $this->filters))->assertForbidden();
});

test('prepared individual XLSX has four formatted sheets without notes and with literal formula-like identifiers', function () {
    $this->alpha->update(['name' => '=1+1', 'student_id' => '+MON-A']);
    monitoringTestExportPermission($this->admin, $this->alpha);
    $response = $this->actingAs($this->admin)->get(route('admin.reports.students.excel', ['student' => $this->alpha->id] + $this->filters))
        ->assertOk()->assertDownload('sps-individual-2026-11-25-to-2026-11-26.xlsx');
    $bytes = $response->streamedContent();
    expect(substr($bytes, 0, 2))->toBe('PK');
    $file = tempnam(sys_get_temp_dir(), 'sps-monitoring-test-');
    try {
        file_put_contents($file, $bytes);
        $book = IOFactory::load($file);
        expect($book->getSheetNames())->toBe(['Student Summary', 'Emotion History', 'Emotion Distribution', 'Task Statistics']);
        $summary = $book->getSheet(0);
        expect($summary->getCell('B3')->getValue())->toBe('=1+1')->and($summary->getCell('B3')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($summary->getCell('B4')->getValue())->toBe('+MON-A')->and($summary->getCell('B12')->getValue())->toBe(1.0);
        expect($summary->getStyle('B12')->getNumberFormat()->getFormatCode())->toBe('0.0%')
            ->and($summary->getStyle('B8')->getNumberFormat()->getFormatCode())->toBe('dd mmm yyyy');
        expect($book->getSheet(1)->getHighestRow())->toBe(3)->and($book->getSheet(3)->getCell('B5')->getValue())->toBe(0.5);
        foreach ($book->getAllSheets() as $sheet) {
            $json = json_encode($sheet->toArray());
            expect($json)->not->toContain('PRIVATE_MONITORING_NOTE', 'PRIVATE_TASK_DESCRIPTION', $this->alpha->email, 'MON-B');
            expect($sheet->getPageSetup()->getFitToWidth())->toBe(1);
        }
        $book->disconnectWorksheets();
    } finally {
        unlink($file);
    }
});

test('empty state distinguishes no recorded history from a date range excluding existing data', function () {
    $this->actingAs($this->admin)->get(route('admin.reports.students.show', ['student' => $this->gamma->id] + $this->filters))->assertOk()->assertSee('no recorded emotion history');
    $this->get(route('admin.reports.students.show', ['student' => $this->alpha->id, 'start_date' => '2024-01-01', 'end_date' => '2024-01-31']))
        ->assertOk()->assertSee('history exists outside this range')->assertSee('Review the dates');
});

test('monitoring rejects invalid date academic and search filters', function ($changes, $field) {
    foreach (['admin.reports.students.index', 'admin.reports.students.show'] as $route) {
        $this->actingAs($this->admin)->get(route($route, ['student' => $this->alpha->id] + array_replace($this->filters, $changes)))
            ->assertRedirect()->assertSessionHasErrors($field);
    }
})->with([
    [['start_date' => 'invalid'], 'start_date'],
    [['end_date' => '2026-11-24'], 'end_date'],
    [['start_date' => '2020-01-01'], 'end_date'],
    [['programme' => 'Unknown'], 'programme'],
    [['search' => ['bad']], 'search'],
]);

test('monitoring defaults use Malaysia-local date and make no business-data writes', function () {
    $this->actingAs($this->admin);
    monitoringTestExportPermission($this->admin, $this->alpha);
    $sql = [];
    DB::listen(function ($query) use (&$sql) { $sql[] = $query->sql; });
    $list = $this->get(route('admin.reports.students.index'))->assertOk();
    expect($list->viewData('filters')['end_date'])->toBe('2026-11-27');
    foreach (['admin.reports.students.show', 'admin.reports.students.print', 'admin.reports.students.excel'] as $route) {
        $response = $this->get(route($route, ['student' => $this->alpha->id] + $this->filters))->assertOk();
        if ($route === 'admin.reports.students.excel') {
            $response->streamedContent();
        }
    }
    foreach ($sql as $query) {
        expect($query)->not->toMatch('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i');
        if (preg_match('/from\s+["\x60]?moods/i', $query)) {
            expect($query)->not->toMatch('/select\s+(?:["\x60]?moods["\x60]?\.)?\*\s+from/i')->not->toMatch('/["\x60]note["\x60]/i');
        }
    }
    foreach (['gamification_profiles', 'xp_transactions', 'gamification_streak_days', 'user_achievements', 'jobs'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});
