<?php

use App\Models\User;

function academicRegistrationInput(array $changes = []): array
{
    return array_replace([
        'name' => 'Academic Fixture', 'email' => 'academic@example.test',
        'student_id' => 'ACADEMIC-NEW', 'programme' => 'DVM',
        'course' => 'Unlisted course <A>', 'semester' => 'Term 8',
        'password' => 'password', 'password_confirmation' => 'password',
    ], $changes);
}

test('registration explicitly saves programme and free-text academic values as a student', function ($programme) {
    $this->post(route('register'), academicRegistrationInput(['programme' => $programme, 'role' => 'admin']))
        ->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    $user = User::where('student_id', 'ACADEMIC-NEW')->firstOrFail();
    $this->assertAuthenticatedAs($user);
    expect($user->programme)->toBe($programme)
        ->and($user->course)->toBe('Unlisted course <A>')
        ->and($user->semester)->toBe('Term 8')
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
    [['semester' => ''], 'semester'],
    [['semester' => ['2']], 'semester'],
    [['semester' => str_repeat('x', 256)], 'semester'],
    [['student_id' => ''], 'student_id'],
]);

test('registration still requires a unique student ID', function () {
    User::factory()->create(['student_id' => 'ACADEMIC-NEW']);
    $this->post(route('register'), academicRegistrationInput())->assertSessionHasErrors('student_id');
    expect(User::count())->toBe(1);
});

test('academic form labels come from shared configuration and text inputs have no fixed ranges', function () {
    // Test labels only; these are not additions to the real academic catalogue.
    config(['academic.programmes' => ['SVM' => 'SVM shared label', 'DVM' => 'DVM shared label']]);
    $this->get(route('register'))->assertOk()->assertSee('SVM shared label')->assertSee('DVM shared label')
        ->assertSee('<label for="course">Course</label>', false)
        ->assertSee('name="programme"', false)->assertDontSee('name="class_name"', false);
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'programme' => 'DVM', 'course' => 'Legacy', 'semester' => '8']);
    foreach ([route('admin.students.create'), route('admin.students.edit', $student), route('admin.students.index'), route('admin.emotions.index')] as $url) {
        $response = $this->actingAs($admin)->get($url)->assertOk()->assertSee('SVM shared label')->assertSee('DVM shared label');
        if (str_contains($url, '/create') || str_contains($url, '/edit')) {
            $dom = new DOMDocument();
            @$dom->loadHTML($response->getContent());
            $xpath = new DOMXPath($dom);
            foreach (['course', 'semester'] as $field) {
                expect($xpath->query('//input[@name="'.$field.'" and @type="text"]')->length)->toBe(1)
                    ->and($xpath->query('//select[@name="'.$field.'"]')->length)->toBe(0);
            }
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
        ->and($xpath->query('//input[@name="course"]')->item(0)->getAttribute('value'))->toBe('Unlisted course <A>')
        ->and($xpath->query('//input[@name="semester"]')->item(0)->getAttribute('value'))->toBe('Term 8');
});

test('admin creation uses explicit programme and free text without inferred mappings', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->post(route('admin.students.store'), academicRegistrationInput())
        ->assertSessionHasNoErrors()->assertRedirect();
    $student = User::where('student_id', 'ACADEMIC-NEW')->firstOrFail();
    expect($student->only(['programme', 'course', 'semester', 'role']))->toBe([
        'programme' => 'DVM', 'course' => 'Unlisted course <A>', 'semester' => 'Term 8', 'role' => 'student',
    ]);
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
