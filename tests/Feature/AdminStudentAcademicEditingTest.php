<?php

use App\Models\User;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->student = User::factory()->create([
        'role' => 'student', 'student_id' => 'ACADEMIC-FIXTURE',
        'programme' => 'SVM', 'course' => 'KPD', 'semester' => '3',
    ]);
});

function academicEditValues(string $html): array
{
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $values = [];
    foreach (['programme', 'course', 'semester'] as $field) {
        if (in_array($field, ['programme', 'course', 'semester'], true)) {
            $options = $xpath->query('//select[@name="'.$field.'"]/option[@selected]');
            expect($options->length)->toBe(1);
            $values[$field] = $options->item(0)->getAttribute('value');
        } else {
            $inputs = $xpath->query('//input[@name="'.$field.'"]');
            expect($inputs->length)->toBe(1);
            $values[$field] = $inputs->item(0)->getAttribute('value');
        }
    }

    return $values;
}

function academicEditPayload(User $student, array $changes = []): array
{
    return array_merge($student->only(['student_id', 'name', 'email', 'programme', 'course', 'semester']), $changes);
}

test('rendered academic selections and unrelated edits preserve existing values exactly', function ($academic) {
    $this->student->forceFill($academic)->save();
    $response = $this->actingAs($this->admin)->get(route('admin.students.edit', $this->student))->assertOk();
    $values = academicEditValues($response->getContent());
    foreach ($academic as $field => $value) expect($values[$field])->toBe((string) $value);
    $this->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, [
        ...$values, 'name' => 'Updated account name',
    ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.students.show', $this->student));
    $fresh = $this->student->fresh();
    expect($fresh->name)->toBe('Updated account name');
    foreach ($academic as $field => $value) expect($fresh->getAttribute($field))->toBe($value);
})->with([
    'listed values' => [['programme' => 'DVM', 'course' => 'HSK', 'semester' => '4']],
    'legacy values' => [['programme' => 'Legacy qualification', 'course' => 'Existing course <A>', 'semester' => 'Term 8']],
    'null values' => [['programme' => null, 'course' => null, 'semester' => null]],
    'blank values' => [['programme' => '', 'course' => '', 'semester' => '']],
    'whitespace values' => [['programme' => '  SVM  ', 'course' => '  Legacy course  ', 'semester' => '   ']],
]);

test('unknown values are labeled and safely escaped in the form', function () {
    $this->student->update(['programme' => 'Legacy qualification', 'course' => '<script>private</script>', 'semester' => '8']);
    $response = $this->actingAs($this->admin)->get(route('admin.students.edit', $this->student))->assertOk()
        ->assertSee('Existing value — pending verification')
        ->assertDontSee('<script>private</script>', false);
    expect(academicEditValues($response->getContent())['course'])->toBe('<script>private</script>');
});

test('omitted academic fields are preserved on an unrelated update', function () {
    $this->student->update(['programme' => 'Legacy qualification', 'course' => null, 'semester' => '8']);
    $this->actingAs($this->admin)->patch(route('admin.students.update', $this->student), [
        ...$this->student->only(['student_id', 'name', 'email']), 'name' => 'Changed name',
    ])->assertSessionHasNoErrors();
    expect($this->student->fresh()->only(['programme', 'course', 'semester']))
        ->toBe(['programme' => 'Legacy qualification', 'course' => null, 'semester' => '8']);
});

test('explicit academic changes accept configured course and semester values', function () {
    $this->student->update(['programme' => null, 'course' => 'Legacy', 'semester' => null]);
    $changes = ['programme' => 'DVM', 'course' => 'HSK', 'semester' => '2'];
    $this->actingAs($this->admin)->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, $changes))
        ->assertSessionHasNoErrors();
    expect($this->student->fresh()->only(array_keys($changes)))->toBe($changes);
    $this->student->refresh();
    // New course values outside the approved list are rejected.
    $this->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, ['course' => 'Another course']))
        ->assertSessionHasErrors('course');
    expect($this->student->fresh()->course)->toBe('HSK');
});

test('Admin Edit accepts every configured course', function (string $course) {
    $this->actingAs($this->admin)->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, ['course' => $course]))
        ->assertSessionHasNoErrors();
    expect($this->student->fresh()->course)->toBe($course);
})->with(['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK']);

test('Admin Edit accepts every configured semester', function (string $semester) {
    $this->actingAs($this->admin)->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, ['semester' => $semester]))
        ->assertSessionHasNoErrors();
    expect($this->student->fresh()->semester)->toBe($semester);
})->with(['1', '2', '3', '4']);

test('invalid submissions never partially change account or academic fields', function ($changes, $error) {
    $original = $this->student->fresh()->getAttributes();
    $this->actingAs($this->admin)->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, [
        'name' => 'Must not save', ...$changes,
    ]))->assertSessionHasErrors($error);
    expect($this->student->fresh()->getAttributes())->toBe($original);
})->with([
    [['programme' => 'Unapproved new qualification'], 'programme'],
    [['programme' => ''], 'programme'],
    [['course' => ['KPD']], 'course'],
    [['course' => 'Unlisted course'], 'course'],
    [['course' => ''], 'course'],
    [['semester' => ['3']], 'semester'],
    [['semester' => '5'], 'semester'],
    [['semester' => str_repeat('x', 256)], 'semester'],
    [['email' => 'invalid-address', 'programme' => 'DVM'], 'email'],
]);

test('duplicate student IDs are rejected without changes', function () {
    $other = User::factory()->create(['role' => 'student', 'student_id' => 'ANOTHER-FIXTURE']);
    $this->actingAs($this->admin)->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, [
        'student_id' => $other->student_id, 'programme' => 'DVM',
    ]))->assertSessionHasErrors('student_id');
    expect($this->student->fresh()->student_id)->toBe('ACADEMIC-FIXTURE')
        ->and($this->student->fresh()->programme)->toBe('SVM');
});

test('validation failure preserves attempted selections without falling back to first options', function () {
    $this->student->update(['programme' => 'Legacy', 'course' => 'Outside options', 'semester' => '8']);
    $response = $this->actingAs($this->admin)->from(route('admin.students.edit', $this->student))
        ->followingRedirects()->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, [
            'name' => '', 'programme' => 'DVM',
        ]))->assertOk();
    expect(academicEditValues($response->getContent()))
        ->toBe(['programme' => 'DVM', 'course' => 'Outside options', 'semester' => '8'])
        ->and($this->student->fresh()->programme)->toBe('Legacy');
});

test('students cannot update student accounts and unvalidated fields cannot change role', function () {
    $this->actingAs($this->student)->patch(route('admin.students.update', $this->student), academicEditPayload($this->student))
        ->assertForbidden();
    $this->actingAs($this->admin)->patch(route('admin.students.update', $this->student), academicEditPayload($this->student, ['role' => 'admin']))
        ->assertSessionHasNoErrors();
    expect($this->student->fresh()->role)->toBe('student');
});
