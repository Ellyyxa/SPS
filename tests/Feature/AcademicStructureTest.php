<?php

use App\Models\User;

beforeEach(function () {
    config(['student_onboarding.public_registration_enabled' => true]);
});

function academicRegistrationInput(array $changes = []): array
{
    return array_replace([
        'name' => 'Academic Fixture', 'email' => 'academic@example.test',
        'student_id' => 'ACADEMIC-NEW', 'programme' => 'DVM',
        'course' => 'KPD', 'semester' => '3',
        'password' => 'password', 'password_confirmation' => 'password',
    ], $changes);
}

test('registration explicitly saves programme and approved academic values as a student', function ($programme) {
    $this->post(route('register'), academicRegistrationInput(['programme' => $programme, 'role' => 'admin']))
        ->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    $user = User::where('student_id', 'ACADEMIC-NEW')->firstOrFail();
    $this->assertAuthenticatedAs($user);
    expect($user->programme)->toBe($programme)
        ->and($user->course)->toBe('KPD')
        ->and($user->semester)->toBe('3')
        ->and($user->role)->toBe('student');
})->with(['SVM', 'DVM']);

test('registration rejects missing or invalid academics without creating users', function ($changes, $field) {
    $this->post(route('register'), academicRegistrationInput($changes))->assertSessionHasErrors($field);
    expect(User::count())->toBe(0);
    $this->assertGuest();
})->with([
    [['programme' => null], 'programme'],
    [['programme' => 'UNKNOWN'], 'programme'],
    [['programme' => ['SVM']], 'programme'],
    [['course' => ''], 'course'],
    [['course' => 'Outside list'], 'course'],
    [['semester' => ''], 'semester'],
    [['semester' => ['2']], 'semester'],
    [['semester' => '5'], 'semester'],
    [['semester' => str_repeat('x', 256)], 'semester'],
    [['student_id' => ''], 'student_id'],
]);

test('registration still requires a unique student ID', function () {
    User::factory()->create(['student_id' => 'ACADEMIC-NEW']);
    $this->post(route('register'), academicRegistrationInput())->assertSessionHasErrors('student_id');
    expect(User::count())->toBe(1);
});

test('academic forms expose the configured programme, course and semester values', function () {
    config(['academic.programmes' => ['SVM' => 'SVM shared label', 'DVM' => 'DVM shared label']]);
    $this->get(route('register'))->assertOk()->assertSee('SVM shared label')->assertSee('DVM shared label')
        ->assertSee('<label for="course">Course</label>', false)
        ->assertSee('name="programme"', false)->assertDontSee('name="class_name"', false);
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'programme' => 'DVM', 'course' => 'Legacy', 'semester' => '8']);
    foreach ([route('admin.students.create'), route('admin.students.edit', $student), route('admin.students.index'), route('admin.emotions.index'), route('admin.productivity'), route('admin.reports.index'), route('admin.reports.students.index')] as $url) {
        $response = $this->actingAs($admin)->get($url)->assertOk()->assertSee('SVM shared label')->assertSee('DVM shared label');
        $dom = new DOMDocument();
        @$dom->loadHTML($response->getContent());
        $xpath = new DOMXPath($dom);
        $courseOptions = $xpath->query('//select[@name="course"]/option[@value!=""]');
        $allCourseValues = [];
        for ($i = 0; $i < $courseOptions->length; $i++) $allCourseValues[] = $courseOptions->item($i)->getAttribute('value');
        $courseValues = array_values(array_filter($allCourseValues, fn ($value) => in_array($value, ['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK'], true)));
        expect($courseValues)->toBe(['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK']);
        $semesterOptions = $xpath->query('//select[@name="semester"]/option[@value!=""]');
        $allSemesterValues = [];
        for ($i = 0; $i < $semesterOptions->length; $i++) $allSemesterValues[] = $semesterOptions->item($i)->getAttribute('value');
        $semesterValues = array_values(array_filter($allSemesterValues, fn ($value) => in_array($value, ['1', '2', '3', '4'], true)));
        expect($semesterValues)->toBe(['1', '2', '3', '4']);
        if (str_contains($url, '/create') || str_contains($url, '/edit')) {
            expect($xpath->query('//select[@name="course"]')->length)->toBe(1)
                ->and($xpath->query('//select[@name="semester"]')->length)->toBe(1);
        }
        if (str_contains($url, '/edit')) {
            expect($xpath->query('//select[@name="course"]/option[@value="Legacy"]')->length)->toBe(1)
                ->and($xpath->query('//select[@name="semester"]/option[@value="8"]')->length)->toBe(1)
                ->and($xpath->query('//select[@name="semester"]/option[@value="8"]')->item(0)->textContent)->toContain('Existing value');
        } else {
            expect(count($allCourseValues))->toBe(7)->and(count($allSemesterValues))->toBe(4);
        }
    }
});

test('registration preserves selected programme and academic input after validation errors', function () {
    $response = $this->from(route('register'))->followingRedirects()->post(route('register'), academicRegistrationInput(['name' => '']))
        ->assertOk();
    $dom = new DOMDocument();
    @$dom->loadHTML($response->getContent());
    $xpath = new DOMXPath($dom);
    expect($xpath->query('//select[@name="programme"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('DVM')
        ->and($xpath->query('//select[@name="course"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('KPD')
        ->and($xpath->query('//select[@name="semester"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('3');
});

test('admin creation uses explicit programme and approved academic values', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->post(route('admin.students.store'), academicRegistrationInput())
        ->assertSessionHasNoErrors()->assertRedirect();
    $student = User::where('student_id', 'ACADEMIC-NEW')->firstOrFail();
    expect($student->only(['programme', 'course', 'semester', 'role']))->toBe([
        'programme' => 'DVM', 'course' => 'KPD', 'semester' => '3', 'role' => 'student',
    ]);
});

test('registration course selector contains exactly the seven approved values', function () {
    $response = $this->get(route('register'))->assertOk();
    $dom = new DOMDocument();
    @$dom->loadHTML($response->getContent());
    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query('//select[@name="course"]/option[@value!=""]');
    $values = [];
    for ($i = 0; $i < $nodes->length; $i++) $values[] = $nodes->item($i)->getAttribute('value');
    expect($values)->toBe(['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK']);
});

test('registration semester selector contains exactly values one through four', function () {
    $response = $this->get(route('register'))->assertOk();
    $dom = new DOMDocument();
    @$dom->loadHTML($response->getContent());
    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query('//select[@name="semester"]/option[@value!=""]');
    $values = [];
    for ($i = 0; $i < $nodes->length; $i++) $values[] = $nodes->item($i)->getAttribute('value');
    expect($values)->toBe(['1', '2', '3', '4']);
});

test('registration accepts each configured course', function (string $course) {
    $this->post(route('register'), academicRegistrationInput(['course' => $course]))->assertSessionHasNoErrors();
    expect(User::where('student_id', 'ACADEMIC-NEW')->value('course'))->toBe($course);
})->with(['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK']);

test('Admin creation accepts each configured course', function (string $course) {
    $admin = User::factory()->create(['role' => 'admin']);
    $payload = academicRegistrationInput(['course' => $course, 'student_id' => 'ADMIN-'.$course, 'email' => strtolower($course).'@example.test']);
    $this->actingAs($admin)->post(route('admin.students.store'), $payload)->assertSessionHasNoErrors();
    expect(User::where('student_id', 'ADMIN-'.$course)->value('course'))->toBe($course);
})->with(['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK']);

test('registration accepts each configured semester', function (string $semester) {
    $this->post(route('register'), academicRegistrationInput(['semester' => $semester]))->assertSessionHasNoErrors();
    expect(User::where('student_id', 'ACADEMIC-NEW')->value('semester'))->toBe($semester);
})->with(['1', '2', '3', '4']);

test('Admin creation accepts each configured semester', function (string $semester) {
    $admin = User::factory()->create(['role' => 'admin']);
    $payload = academicRegistrationInput(['semester' => $semester, 'student_id' => 'SEMESTER-'.$semester, 'email' => 'semester'.$semester.'@example.test']);
    $this->actingAs($admin)->post(route('admin.students.store'), $payload)->assertSessionHasNoErrors();
    expect(User::where('student_id', 'SEMESTER-'.$semester)->value('semester'))->toBe($semester);
})->with(['1', '2', '3', '4']);

test('Admin semester filters reject out-of-range values while legacy courses remain filterable', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    foreach ([
        route('admin.students.index', ['semester' => '5']),
        route('admin.emotions.index', ['semester' => '5']),
        route('admin.reports.index', ['semester' => '5']),
        route('admin.reports.students.index', ['semester' => '5']),
    ] as $url) {
        $this->actingAs($admin)->get($url)->assertSessionHasErrors();
    }
    $this->actingAs($admin)->get(route('admin.students.index', ['course' => 'Legacy']))->assertOk();
    $this->actingAs($admin)->get(route('admin.emotions.index', ['course' => 'Legacy']))->assertOk();
});

test('all programme validation consumes the shared values while legacy preservation still applies', function () {
    config(['academic.programmes' => ['SVM' => 'SVM']]);
    $this->post(route('register'), academicRegistrationInput())->assertSessionHasErrors('programme');
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'student_id' => 'EXISTING', 'programme' => 'Legacy', 'course' => 'Existing', 'semester' => '8']);
    $this->actingAs($admin)->post(route('admin.students.store'), academicRegistrationInput())->assertSessionHasErrors('programme');
    $this->get(route('admin.emotions.index', ['programme' => 'DVM']))->assertSessionHasErrors('programme');
    $payload = $student->only(['student_id', 'name', 'email', 'programme', 'course', 'semester']);
    $this->patch(route('admin.students.update', $student), [...$payload, 'programme' => 'DVM'])->assertSessionHasErrors('programme');
    $this->patch(route('admin.students.update', $student), $payload)->assertSessionHasNoErrors();
    expect($student->fresh()->programme)->toBe('Legacy');
});

test('student account filters remain scoped to current programme and role', function () {
    $admin = User::factory()->create(['role' => 'admin', 'programme' => 'DVM']);
    $svm = User::factory()->create(['role' => 'student', 'programme' => 'SVM']);
    $dvm = User::factory()->create(['role' => 'student', 'programme' => 'DVM']);
    User::factory()->create(['role' => 'student', 'programme' => null]);
    foreach (['SVM' => $svm, 'DVM' => $dvm] as $programme => $student) {
        $response = $this->actingAs($admin)->get(route('admin.students.index', ['programme' => $programme]))->assertOk();
        expect($response->viewData('students')->total())->toBe(1)
            ->and($response->viewData('students')->first()->id)->toBe($student->id);
    }
    $this->actingAs($svm)->get(route('admin.students.create'))->assertForbidden();
    $this->post(route('admin.students.store'), academicRegistrationInput())->assertForbidden();
    $this->get(route('admin.emotions.index'))->assertForbidden();
});
