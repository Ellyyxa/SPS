<?php

use App\Models\User;
use App\Services\AdminAggregateReport;
use App\Services\AdminReportWorkbook;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function () {
    Mail::fake();
    Notification::fake();
    $this->travelTo(Carbon::parse('2026-11-27 00:30:00', 'Asia/Kuala_Lumpur'));
    $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'PRIVATE_ADMIN_NAME']);
    $this->students = User::factory()->count(5)->create(['role' => 'student', 'programme' => 'SVM', 'course' => 'Synthetic Course A', 'semester' => '1']);
    foreach ($this->students as $index => $student) {
        $student->moods()->create(['date' => '2026-11-26', 'mood' => ['Happy', 'Neutral', 'Sad', 'Stress', 'Angry'][$index], 'note' => 'PRIVATE_MOOD_SENTINEL']);
        $student->tasks()->create(['title' => 'PRIVATE_TASK_TITLE', 'description' => 'PRIVATE_DESCRIPTION_SENTINEL', 'due_date' => '2026-11-26', 'priority' => 'High', 'difficulty' => 3, 'status' => $index < 3 ? 'Completed' : 'Pending']);
    }
    $this->students->first()->moods()->create(['date' => '2026-11-25', 'mood' => 'Happy', 'note' => 'PRIVATE_MOOD_SENTINEL']);
    $this->outside = User::factory()->create(['role' => 'student', 'programme' => 'DVM', 'course' => 'Synthetic Course B', 'semester' => '2']);
    foreach ([$this->admin, $this->outside] as $user) {
        $user->moods()->create(['date' => '2026-11-26', 'mood' => 'Angry', 'note' => 'PRIVATE_OTHER_MOOD']);
        $user->tasks()->create(['title' => 'PRIVATE_OTHER_TASK', 'due_date' => '2026-11-26', 'priority' => 'Low', 'difficulty' => 1, 'status' => 'Pending']);
    }
    $this->students->first()->moods()->create(['date' => '2025-11-26', 'mood' => 'Sad']);
    $this->students->first()->tasks()->create(['title' => 'Outside due range', 'due_date' => '2025-11-26', 'priority' => 'Low', 'difficulty' => 1, 'status' => 'Completed']);
    $this->filters = ['report_type' => 'cohort', 'start_date' => '2026-11-25', 'end_date' => '2026-11-26', 'programme' => 'SVM', 'course' => 'Synthetic Course A', 'semester' => '1'];
});

afterEach(function () {
    $this->travelBack();
});

test('aggregate reports combine cohort and represented-date filters across all metrics', function () {
    $response = $this->actingAs($this->admin)->get(route('admin.reports.index', $this->filters))->assertOk();
    $r = $response->viewData('report');
    expect($r['students'])->toBe(5)->and($r['participants'])->toBe(5)
        ->and($r['participation_percentage'])->toBe(100.0)->and($r['mood_entries'])->toBe(6)
        ->and($r['distribution'])->toBe(['Happy' => 2, 'Neutral' => 1, 'Sad' => 1, 'Stress' => 1, 'Angry' => 1])
        ->and($r['tasks'])->toBe(['total' => 5, 'completed' => 3, 'pending' => 2, 'completion_percentage' => 60.0]);
    $response->assertSee('not historical completion activity')->assertSee('not verified historical enrollment')
        ->assertSee('Asia/Kuala_Lumpur')->assertSee('Print / Save as PDF')->assertSee('Download Excel (.xlsx)');
});

test('overall reports count current students only and participants once across multiple dates', function () {
    $filters = ['report_type' => 'overall', 'start_date' => '2026-11-25', 'end_date' => '2026-11-26'];
    $r = $this->actingAs($this->admin)->get(route('admin.reports.index', $filters))->assertOk()->viewData('report');
    expect($r['students'])->toBe(6)->and($r['participants'])->toBe(6)->and($r['mood_entries'])->toBe(7)
        ->and($r['tasks']['total'])->toBe(6)->and($r['tasks']['completed'])->toBe(3)->and($r['tasks']['completion_percentage'])->toBe(50.0);
});

test('all cohort fields independently exclude nonmatching students', function ($field, $value) {
    $filters = $this->filters;
    $filters[$field] = $value;
    $r = $this->actingAs($this->admin)->get(route('admin.reports.index', $filters))->assertOk()->viewData('report');
    expect($r['students'])->toBe(0)->and($r['participants'])->toBe(0)->and($r['tasks']['total'])->toBe(0);
})->with([['programme', 'DVM'], ['course', 'Missing Course'], ['semester', '2']]);

test('selected dates consistently filter moods and tasks without inventing completion dates', function () {
    $filters = array_replace($this->filters, ['start_date' => '2026-11-25', 'end_date' => '2026-11-25']);
    $r = $this->actingAs($this->admin)->get(route('admin.reports.index', $filters))->assertOk()->viewData('report');
    expect($r['participants'])->toBe(1)->and($r['mood_entries'])->toBe(1)->and($r['tasks']['total'])->toBe(0)
        ->and($r['emotions_withheld'])->toBeTrue();
    foreach ($r['distribution'] as $value) {
        expect($value)->toBeNull();
    }
});

test('zero students and zero entries have safe consistent empty states', function () {
    $filters = array_replace($this->filters, ['course' => 'No Match']);
    $response = $this->actingAs($this->admin)->get(route('admin.reports.index', $filters))->assertOk()->assertSee('No current student accounts');
    $r = $response->viewData('report');
    expect($r['students'])->toBe(0)->and($r['participation_percentage'])->toBe(0)->and($r['tasks']['completion_percentage'])->toBe(0);
    expect(array_sum($r['distribution']))->toBe(0);
    $filters = array_replace($this->filters, ['start_date' => '2024-01-01', 'end_date' => '2024-01-31']);
    $this->get(route('admin.reports.index', $filters))->assertOk()->assertSee('No check-ins or tasks due');
});

test('small cohorts are suppressed consistently across preview print and workbook', function () {
    $filters = array_replace($this->filters, ['programme' => 'DVM', 'course' => 'Synthetic Course B', 'semester' => '2']);
    $r = $this->actingAs($this->admin)->get(route('admin.reports.index', $filters))->assertOk()->assertSee('Activity statistics are withheld')->viewData('report');
    expect($r['students'])->toBe(1)->and($r['participants'])->toBeNull()->and($r['mood_entries'])->toBeNull()
        ->and($r['participation_percentage'])->toBeNull()->and($r['tasks']['total'])->toBeNull();
    $this->get(route('admin.reports.print', $filters))->assertOk()->assertSee('Withheld');
    $book = app(AdminReportWorkbook::class)->build($r);
    expect($book->getSheet(0)->getCell('B3')->getValue())->toBe('Withheld');
    foreach (range(2, 6) as $row) {
        expect($book->getSheet(1)->getCell('B'.$row)->getValue())->toBe('Withheld');
    }
    $book->disconnectWorksheets();
});

test('preview and print share all report definitions with identity-free print layout', function () {
    $this->actingAs($this->admin);
    $preview = $this->get(route('admin.reports.index', $this->filters))->assertOk()->viewData('report');
    $printed = $this->get(route('admin.reports.print', $this->filters))->assertOk();
    expect($printed->viewData('report'))->toBe($preview);
    $printed->assertSee('js/admin-report-print.js')->assertDontSee('admin-sidebar')->assertDontSee('PRIVATE_ADMIN_NAME');
});

test('XLSX download is a real four-sheet workbook with preview values and no private data', function () {
    $this->actingAs($this->admin);
    $r = $this->get(route('admin.reports.index', $this->filters))->viewData('report');
    $response = $this->get(route('admin.reports.excel', $this->filters))->assertOk()
        ->assertDownload('sps-cohort-2026-11-25-to-2026-11-26.xlsx')
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $bytes = $response->streamedContent();
    expect(substr($bytes, 0, 2))->toBe('PK');
    $path = tempnam(sys_get_temp_dir(), 'sps-report-test-');
    try {
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        foreach (['[Content_Types].xml', 'xl/workbook.xml', 'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml', 'xl/worksheets/sheet4.xml'] as $part) {
            expect($zip->locateName($part))->not->toBeFalse();
        }
        $zip->close();
        $book = IOFactory::load($path);
        expect($book->getSheetNames())->toBe(['Report Summary', 'Emotion Distribution', 'Task Statistics', 'Filters and Report Metadata']);
        foreach (['B2' => $r['students'], 'B3' => $r['participants'], 'B4' => $r['participation_percentage'], 'B5' => $r['mood_entries']] as $cell => $value) {
            expect((float) $book->getSheet(0)->getCell($cell)->getValue())->toBe((float) $value);
        }
        expect($book->getSheet(1)->getCell('B2')->getValue())->toBe(2)
            ->and($book->getSheet(2)->getCell('B2')->getValue())->toBe(3);
        foreach ($book->getAllSheets() as $sheet) {
            $data = json_encode($sheet->toArray());
            foreach (['PRIVATE_MOOD_SENTINEL', 'PRIVATE_DESCRIPTION_SENTINEL', 'PRIVATE_TASK_TITLE', $this->students->first()->email, $this->students->first()->name] as $private) {
                expect($data)->not->toContain($private);
            }
        }
        $book->disconnectWorksheets();
    } finally {
        unlink($path);
    }
});

test('untrusted filter labels are literal Excel strings never formulas', function () {
    $course = '=HYPERLINK("https://invalid.test","example")';
    User::where('role', 'student')->update(['course' => $course]);
    $r = app(AdminAggregateReport::class)->build(array_replace($this->filters, ['course' => $course]));
    $book = app(AdminReportWorkbook::class)->build($r);
    $cell = $book->getSheet(3)->getCell('B6');
    expect($cell->getValue())->toBe($course)->and($cell->getDataType())->toBe(DataType::TYPE_STRING);
    $book->disconnectWorksheets();
});

test('all report routes reject guests students and individual report requests', function ($route) {
    $this->get(route($route, $this->filters))->assertRedirect(route('login'));
    $this->actingAs($this->students->first())->get(route($route, $this->filters))->assertForbidden();
    $this->actingAs($this->admin)->get(route($route, array_replace($this->filters, ['report_type' => 'individual'])))->assertRedirect()->assertSessionHasErrors('report_type');
})->with(['admin.reports.index', 'admin.reports.print', 'admin.reports.excel']);

test('invalid report filters cannot bypass shared validation on any output', function ($changes, $error) {
    $this->actingAs($this->admin);
    foreach (['admin.reports.index', 'admin.reports.print', 'admin.reports.excel'] as $route) {
        $this->get(route($route, array_replace($this->filters, $changes)))->assertRedirect()->assertSessionHasErrors($error);
    }
})->with([
    [['start_date' => 'invalid'], 'start_date'],
    [['start_date' => ['bad']], 'start_date'],
    [['end_date' => '2026-11-24'], 'end_date'],
    [['end_date' => '2026-11-28'], 'end_date'],
    [['start_date' => '2020-01-01'], 'end_date'],
    [['programme' => 'Unknown'], 'programme'],
    [['course' => ['bad']], 'course'],
    [['semester' => str_repeat('x', 256)], 'semester'],
    [['programme' => '', 'course' => '', 'semester' => ''], 'programme'],
]);

test('default dates and generation timestamp use Malaysia even when UTC date differs', function () {
    $r = $this->actingAs($this->admin)->get(route('admin.reports.index'))->assertOk()->viewData('report');
    expect($r['filters']['end_date'])->toBe('2026-11-27')->and($r['filters']['start_date'])->toBe('2026-10-29')
        ->and($r['generated_at'])->toContain('2026-11-27 00:30:00 +08:00');
});

test('report operations never write business data or select sensitive record columns', function () {
    $this->actingAs($this->admin);
    $queries = [];
    DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
    foreach (['admin.reports.index', 'admin.reports.print', 'admin.reports.excel'] as $route) {
        $response = $this->get(route($route, $this->filters))->assertOk();
        if ($route === 'admin.reports.excel') {
            $response->streamedContent();
        } else {
            $response->assertDontSee('PRIVATE_MOOD_SENTINEL')->assertDontSee('PRIVATE_DESCRIPTION_SENTINEL')->assertDontSee('PRIVATE_TASK_TITLE')
                ->assertDontSee($this->students->first()->name)->assertDontSee($this->students->first()->email);
        }
    }
    foreach ($queries as $sql) {
        expect($sql)->not->toMatch('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i');
        if (preg_match('/\bfrom\s+["\x60]?(moods|tasks)["\x60]?\b/i', $sql)) {
            expect($sql)->not->toMatch('/select\s+(?:["\x60]?(?:moods|tasks)["\x60]?\.)?\*\s+from/i')
                ->not->toMatch('/\b(note|description|title)\b/i');
        }
    }
    foreach (['gamification_profiles', 'xp_transactions', 'gamification_streak_days', 'user_achievements', 'jobs'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('invalid array inputs render a safe error page after redirect', function () {
    $this->followingRedirects()->actingAs($this->admin)->from(route('admin.reports.index'))
        ->get(route('admin.reports.index', array_replace($this->filters, ['start_date' => ['bad'], 'course' => ['bad']])))
        ->assertOk()->assertSee('must match the format')->assertSee('must be a string');
});

test('range is inclusive of both endpoints and excludes the next day', function () {
    $r = $this->actingAs($this->admin)->get(route('admin.reports.index', array_replace($this->filters, ['end_date' => '2026-11-25'])))->assertOk()->viewData('report');
    expect($r['mood_entries'])->toBe(1)->and($r['participants'])->toBe(1)->and($r['tasks']['total'])->toBe(0);
    $r = $this->get(route('admin.reports.index', array_replace($this->filters, ['start_date' => '2026-11-26'])))->assertOk()->viewData('report');
    expect($r['mood_entries'])->toBe(5)->and($r['participants'])->toBe(5)->and($r['tasks']['total'])->toBe(5);
});
