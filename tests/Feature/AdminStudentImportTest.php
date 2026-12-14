<?php

use App\Http\Controllers\AdminStudentImportController;
use App\Models\User;
use App\Services\StudentAccountImport;
use App\Services\StudentRoster;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

const IMPORT_TEST_HEADERS = ['student_id', 'name', 'email', 'programme', 'course', 'semester'];

const IMPORT_TEST_CSV = "student_id,name,email,programme,course,semester\n";

beforeEach(function () {
    $this->withoutVite();
    Storage::fake('local');
    Mail::fake();
    config([
        'student_onboarding.import_enabled' => true,
        'student_onboarding.activation_mailer' => 'array',
    ]);
    Notification::fake();
    $this->admin = User::factory()->create(['role' => 'admin']);
});

function uploadRoster($test, string $contents, string $name = 'roster.csv')
{
    return $test->post(route('admin.students.import.preview'), [
        'roster' => UploadedFile::fake()->createWithContent($name, $contents),
    ]);
}

function importTestXlsx(array $rows, ?string $formula = null): string
{
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    foreach ($rows as $index => $row) {
        $number = $index + 1;
        $sheet->fromArray($row, null, 'A'.$number);
        $sheet->setCellValueExplicit('A'.$number, $row[0], DataType::TYPE_STRING);
    }
    if ($formula !== null) {
        $sheet->setCellValue('B2', $formula);
    }
    $stream = fopen('php://memory', 'w+b');
    try {
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($stream);
        rewind($stream);

        return stream_get_contents($stream);
    } finally {
        fclose($stream);
        $book->disconnectWorksheets();
    }
}

function importTestMultiSheetXlsx(array $worksheets): string
{
    $book = new Spreadsheet;
    foreach ($worksheets as $index => $worksheet) {
        $sheet = $index === 0 ? $book->getActiveSheet() : $book->createSheet();
        $sheet->setTitle($worksheet['name']);
        foreach ($worksheet['rows'] as $rowIndex => $row) {
            $number = $rowIndex + 1;
            $sheet->fromArray($row, null, 'A'.$number);
            if (isset($row[0])) {
                $sheet->setCellValueExplicit('A'.$number, (string) $row[0], DataType::TYPE_STRING);
            }
        }
    }

    $stream = fopen('php://memory', 'w+b');
    try {
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($stream);
        rewind($stream);

        return stream_get_contents($stream);
    } finally {
        fclose($stream);
        $book->disconnectWorksheets();
    }
}

test('both templates contain precisely the supported fields', function () {
    $this->actingAs($this->admin);
    $this->get(route('admin.students.index'))->assertSee('Import Students');
    $this->get(route('admin.students.import.index'))
        ->assertSee('BAK, KPD, BPM, OPP, KMK, HBP, HSK')
        ->assertSee('Semester values must be 1, 2, 3, or 4');
    $this->get(route('admin.students.import.template'))->assertOk()->assertDownload('student-roster-template.csv')
        ->assertStreamedContent(IMPORT_TEST_CSV);
    $bytes = $this->get(route('admin.students.import.template.xlsx'))->assertOk()
        ->assertDownload('student-roster-template.xlsx')->streamedContent();
    Storage::disk('local')->put('template.xlsx', $bytes);
    $book = IOFactory::load(Storage::disk('local')->path('template.xlsx'));
    expect($book->getSheetNames())->toBe(['Instructions', 'Students'])
        ->and($book->getSheetByName('Instructions')->getCell('A1')->getValue())->toBe('SPS | Student Roster Import')
        ->and($book->getSheetByName('Instructions')->getCell('A10')->getValue())->toBe('course');
    $sheet = $book->getSheetByName('Students');
    expect($sheet->rangeToArray('A1:F1')[0])->toBe(IMPORT_TEST_HEADERS)
        ->and($sheet->getFreezePane())->toBe('A2')
        ->and($sheet->getAutoFilter()->getRange())->toBe('A1:F251')
        ->and($sheet->getStyle('A2')->getNumberFormat()->getFormatCode())->toBe('@')
        ->and($sheet->getComment('A1')->getText()->getPlainText())->toContain('required');
    foreach (['D' => '"SVM,DVM"', 'E' => '"BAK,KPD,BPM,OPP,KMK,HBP,HSK"', 'F' => '"1,2,3,4"'] as $column => $formula) {
        expect($sheet->getCell($column.'2')->getDataValidation()->getFormula1())->toBe($formula);
    }

    // Round-trip a synthetic row from the generated template through the production parser.
    $sheet->fromArray(['SYNTHETIC-IMPORT-TEST', 'Synthetic Example', 'synthetic@example.test', 'SVM', 'KPD', '1'], null, 'A2');
    $roundTrip = Storage::disk('local')->path('template-roundtrip.xlsx');
    (new Xlsx($book))->save($roundTrip);
    $book->disconnectWorksheets();
    $preview = app(StudentRoster::class)->inspect($roundTrip, 'xlsx');
    expect($preview['total'])->toBe(1)->and($preview['valid'])->toBe(1)
        ->and($preview['proposed'][2]['student_id'])->toBe('SYNTHETIC-IMPORT-TEST');
});

test('CSV preview validates columns and counts and keeps errors safe to export', function () {
    $existing = User::factory()->create(['student_id' => 'Taken', 'email' => 'owner@example.test']);
    $original = $existing->fresh()->getAttributes();
    $this->actingAs($this->admin);
    $csv = "\xEF\xBB\xBF".IMPORT_TEST_CSV
        ."0001,\"Test, Student\",NEW@example.test,SVM,KPD,1\r\n"
        ."DUPE,First,d1@example.test,SVM,KPD,1\r\n"
        ."dupe,Second,d2@example.test,DVM,KPD,2\r\n"
        ."003,Third,D2@example.test,DVM,KPD,2\r\n"
        ."TAKEN,Fourth,owner@example.test,SVM,KPD,1\r\n"
        ."005,=SECRET(),bad,ABC,,1,student\r\n"
        .str_repeat('a', 256).",Long,long@example.test,SVM,KPD,1\n";

    $response = uploadRoster($this, $csv)->assertOk()->assertSee('Test, Student')->assertDontSee('SECRET');
    $response->assertHeader('Cache-Control', 'no-store, private');
    $preview = $response->viewData('preview');
    expect($preview)->toMatchArray(['total' => 7, 'valid' => 1, 'invalid' => 6, 'duplicates' => 4])
        ->and($preview['proposed'][2]['student_id'])->toBe('0001')
        ->and($preview['proposed'][2]['email'])->toBe('new@example.test')
        ->and($preview['rows'][7]['errors'])->toContain('Unexpected extra columns.', 'Formula-like values and control characters are forbidden.');
    $token = $response->viewData('token');
    $this->post(route('admin.students.import.errors'), ['preview_token' => $token])
        ->assertOk()->assertDownload('student-roster-errors.csv');
    $report = $this->post(route('admin.students.import.errors'), ['preview_token' => $token])->streamedContent();
    expect($report)->toContain("row,message", "'Duplicate student_id")->not->toContain('SECRET', 'owner@example.test');
    $this->post(route('admin.students.import.confirm'), ['preview_token' => $token])->assertSessionHasErrors('reviewed');
    $this->post(route('admin.students.import.confirm'), ['preview_token' => $token, 'reviewed' => '1', 'role' => 'admin'])
        ->assertOk()->assertSee('1 students created with Pending Activation');
    Storage::disk('local')->assertMissing(AdminStudentImportController::DIRECTORY.'/'.$token);
    $this->post(route('admin.students.import.confirm'), ['preview_token' => $token, 'reviewed' => '1'])->assertForbidden();
    expect($existing->fresh()->getAttributes())->toBe($original);
    $this->assertDatabaseCount('users', 3);
    $this->assertDatabaseHas('users', ['student_id' => '0001', 'account_status' => User::ACCOUNT_PENDING]);
    Mail::assertSent(\App\Mail\StudentActivationInvitation::class, 1);
    Notification::assertNothingSent();
});

test('XLSX preview preserves text IDs and rejects cells containing formulas', function () {
    $this->actingAs($this->admin);
    $rows = [IMPORT_TEST_HEADERS, ['0009', 'Student', 'new@example.test', 'DVM', 'KPD', '2']];
    $preview = uploadRoster($this, importTestXlsx($rows), 'roster.xlsx')->assertOk()->viewData('preview');
    expect($preview['proposed'][2]['student_id'])->toBe('0009');
    uploadRoster($this, importTestXlsx($rows, '=1+1'), 'roster.xlsx')->assertUnprocessable()->assertSee('contains a formula');
});

test('multi-sheet XLSX parses only the Students worksheet', function () {
    $this->actingAs($this->admin);
    $bytes = importTestMultiSheetXlsx([
        ['name' => 'Instructions', 'rows' => [
            ['Instructions only'],
            IMPORT_TEST_HEADERS,
            ['NOT-IMPORTABLE', 'Decoy row', 'decoy@example.test', 'SVM', 'BAK', '1'],
        ]],
        ['name' => 'Students', 'rows' => [
            IMPORT_TEST_HEADERS,
            ['REAL-ROSTER-ROW', 'Synthetic Student', 'student@example.test', 'DVM', 'OPP', '2'],
        ]],
    ]);
    Storage::disk('local')->put('two-sheet.xlsx', $bytes);
    $preview = app(StudentRoster::class)->inspect(Storage::disk('local')->path('two-sheet.xlsx'), 'xlsx');

    expect($preview['total'])->toBe(1)->and($preview['valid'])->toBe(1)
        ->and($preview['proposed'][2]['student_id'])->toBe('REAL-ROSTER-ROW')
        ->and($preview['proposed'])->not->toHaveKey(3);
});

test('multi-sheet XLSX rejects a missing or ambiguous Students worksheet', function () {
    $this->actingAs($this->admin);
    $missing = importTestMultiSheetXlsx([
        ['name' => 'Instructions', 'rows' => [['Help']]],
        ['name' => 'Roster', 'rows' => [IMPORT_TEST_HEADERS]],
    ]);
    Storage::disk('local')->put('missing-students.xlsx', $missing);
    expect(fn () => app(StudentRoster::class)->inspect(Storage::disk('local')->path('missing-students.xlsx'), 'xlsx'))
        ->toThrow(\InvalidArgumentException::class, 'must contain exactly one Students worksheet');

    $ambiguous = importTestMultiSheetXlsx([
        ['name' => 'Students', 'rows' => [IMPORT_TEST_HEADERS]],
        ['name' => ' Students', 'rows' => [IMPORT_TEST_HEADERS]],
    ]);
    Storage::disk('local')->put('ambiguous-students.xlsx', $ambiguous);
    expect(fn () => app(StudentRoster::class)->inspect(Storage::disk('local')->path('ambiguous-students.xlsx'), 'xlsx'))
        ->toThrow(\InvalidArgumentException::class, 'ambiguous Students worksheet');
});

test('roster preview accepts only configured courses and semesters', function () {
    $this->actingAs($this->admin);
    $roster = app(StudentRoster::class);
    $path = 'option-validation.csv';
    foreach (array_keys(config('academic.courses')) as $index => $course) {
        $csv = IMPORT_TEST_CSV.($index + 1).",Student,course{$index}@example.test,SVM,{$course},1\n";
        Storage::disk('local')->put($path, $csv);
        expect($roster->inspect(Storage::disk('local')->path($path), 'csv')['valid'])->toBe(1);
    }
    foreach (array_keys(config('academic.semesters')) as $index => $semester) {
        $csv = IMPORT_TEST_CSV.($index + 20).",Student,semester{$index}@example.test,DVM,KPD,{$semester}\n";
        Storage::disk('local')->put($path, $csv);
        expect($roster->inspect(Storage::disk('local')->path($path), 'csv')['valid'])->toBe(1);
    }
    $invalid = IMPORT_TEST_CSV."99,Student,invalid@example.test,SVM,Other,5\n";
    Storage::disk('local')->put($path, $invalid);
    $preview = $roster->inspect(Storage::disk('local')->path($path), 'csv');
    expect($preview['valid'])->toBe(0)
        ->and($preview['rows'][2]['errors'])->toContain('The selected course is invalid.', 'The selected semester is invalid.');
});

test('invalid files are rejected and the uploaded bytes removed', function (string $csv, string $name, string $message) {
    $this->actingAs($this->admin);
    uploadRoster($this, $csv, $name)->assertUnprocessable()->assertSee($message);
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'empty' => ['', 'roster.csv', 'six template headers'],
    'header only' => [IMPORT_TEST_CSV, 'roster.csv', 'no student rows'],
    'bad quoting' => [IMPORT_TEST_CSV."1,\"Unterminated", 'roster.csv', 'Malformed CSV'],
    'encoding' => [IMPORT_TEST_CSV."\xff", 'roster.csv', 'UTF-8 CSV'],
    'wrong type' => [IMPORT_TEST_CSV, 'roster.txt', 'CSV or XLSX'],
    'false workbook' => ['fake', 'roster.xlsx', 'not a readable XLSX'],
    'missing field' => ["student_id,name,email,programme,course\n", 'roster.csv', 'six template headers'],
    'role injection' => [rtrim(IMPORT_TEST_CSV).",role\n1,Test,new@example.test,SVM,KPD,1,admin", 'roster.csv', 'Extra columns'],
    'password injection' => [rtrim(IMPORT_TEST_CSV).",password\n1,Test,new@example.test,SVM,KPD,1,secret", 'roster.csv', 'Extra columns'],
]);

test('the upload size and student row limits are enforced', function () {
    $this->actingAs($this->admin);
    $this->post(route('admin.students.import.preview'), [
        'roster' => UploadedFile::fake()->create('oversized.csv', 1025),
    ])->assertSessionHasErrors('roster');
    $csv = IMPORT_TEST_CSV.str_repeat("001,Student,new@example.test,SVM,KPD,1\n", 251);
    uploadRoster($this, $csv)->assertUnprocessable()->assertSee('exceeds 250 student rows');
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('every import action requires Admin authorization', function () {
    $routes = ['index' => 'GET', 'template' => 'GET', 'template.xlsx' => 'GET',
        'preview' => 'POST', 'errors' => 'POST', 'confirm' => 'POST'];
    foreach ($routes as $name => $method) {
        $this->call($method, route('admin.students.import.'.$name))->assertRedirect(route('login'));
    }
    $this->actingAs(User::factory()->create(['role' => 'student']));
    foreach ($routes as $name => $method) {
        $this->call($method, route('admin.students.import.'.$name))->assertForbidden();
    }
});

test('confirmation rejects token and admin tampering, changed bytes and expired previews', function () {
    $this->actingAs($this->admin);
    $csv = IMPORT_TEST_CSV."001,Student,new@example.test,SVM,KPD,1\n";
    $token = uploadRoster($this, $csv)->assertOk()->viewData('token');
    $confirm = route('admin.students.import.confirm');
    $this->post($confirm, ['preview_token' => 'forged', 'reviewed' => '1'])->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    $this->post($confirm, ['preview_token' => $token, 'reviewed' => '1'])->assertForbidden();
    $this->actingAs($this->admin);
    $path = AdminStudentImportController::DIRECTORY.'/'.$token;
    Storage::disk('local')->put($path, $csv."\n");
    $this->post($confirm, ['preview_token' => $token, 'reviewed' => '1'])->assertConflict();
    Storage::disk('local')->assertMissing($path);

    $token = uploadRoster($this, $csv)->assertOk()->viewData('token');
    $this->travel(10)->minutes();
    $this->post($confirm, ['preview_token' => $token, 'reviewed' => '1'])->assertGone();
    Storage::disk('local')->assertMissing(AdminStudentImportController::DIRECTORY.'/'.$token);
});

test('confirmation requires a new review if an account appeared after preview', function () {
    $this->actingAs($this->admin);
    $token = uploadRoster($this, IMPORT_TEST_CSV."001,Student,new@example.test,SVM,KPD,1\n")->assertOk()->viewData('token');
    User::factory()->create(['student_id' => '001']);
    $this->post(route('admin.students.import.confirm'), ['preview_token' => $token, 'reviewed' => '1'])->assertConflict();
    $this->assertDatabaseCount('users', 2);
});

test('scheduled cleanup removes abandoned uploads after the retention period', function () {
    $this->actingAs($this->admin);
    $token = uploadRoster($this, IMPORT_TEST_CSV."001,Student,new@example.test,SVM,KPD,1\n")->assertOk()->viewData('token');
    $path = AdminStudentImportController::DIRECTORY.'/'.$token;
    $this->artisan('sps:purge-student-roster-previews')->assertSuccessful();
    Storage::disk('local')->assertExists($path);
    $this->travel(11)->minutes();
    $this->artisan('sps:purge-student-roster-previews')->assertSuccessful();
    Storage::disk('local')->assertMissing($path);
});

test('the create-only writer reports creations, ignores privileged fields and rolls back duplicate batches', function () {
    $writer = app(StudentAccountImport::class);
    $first = array_combine(IMPORT_TEST_HEADERS, ['001', 'Test One', 'one@example.test', 'SVM', 'KPD', '1']);
    $second = array_replace($first, ['student_id' => '002', 'email' => 'two@example.test']);
    $injected = ['role' => 'admin', 'password' => 'injected-password', 'email_verified_at' => now()];
    expect($writer->create([$first + $injected, $second + $injected]))->toHaveCount(2);
    $one = User::where('student_id', '001')->sole();
    $two = User::where('student_id', '002')->sole();
    expect($one->role)->toBe('student')->and($two->role)->toBe('student')
        ->and($one->email_verified_at)->toBeNull()->and($two->email_verified_at)->toBeNull()
        ->and(Hash::check('injected-password', $one->password))->toBeFalse()
        ->and(password_get_info($one->password)['algoName'])->not->toBe('unknown')
        ->and($one->password)->not->toBe($two->password)
        ->and($one->toArray())->not->toHaveKey('password');
    $third = array_replace($first, ['student_id' => '003', 'email' => 'three@example.test']);
    foreach ([$first, array_replace($first, ['email' => 'another@example.test']),
        array_replace($first, ['student_id' => '004'])] as $collision) {
        expect(fn () => $writer->create([$third, $collision]))->toThrow(UniqueConstraintViolationException::class);
        $this->assertDatabaseMissing('users', ['student_id' => '003']);
    }
    expect($one->fresh()->getAttributes())->toBe($one->getAttributes());
    $this->assertDatabaseCount('users', 3);
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
});
