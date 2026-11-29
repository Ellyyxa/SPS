<?php

use App\Http\Controllers\AdminStudentImportController;
use App\Models\User;
use App\Services\StudentAccountImport;
use App\Services\StudentActivation;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withoutVite();
    config([
        'student_onboarding.import_enabled' => true,
        'student_onboarding.activation_mailer' => 'array',
    ]);
    Storage::fake('local');
});

function activationTestStudent(array $attributes = []): User
{
    return User::factory()->create($attributes + [
        'role' => 'student',
        'account_status' => User::ACCOUNT_PENDING,
        'email_verified_at' => null,
    ]);
}

function activationTestLink(User $student): array
{
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    $message = $messages->last()->getOriginalMessage();
    expect($message->getTo()[0]->getAddress())->toBe($student->email);
    expect(preg_match('~(/activate-student)#(\d+):([a-f0-9]{64})~', $message->getTextBody(), $match))->toBe(1);
    expect((int) $match[2])->toBe($student->getKey());

    return ['student' => $student->getKey(), 'activation_token' => $match[3]];
}

function activationTestPassword(): array
{
    return ['password' => 'Chosen-Password!23', 'password_confirmation' => 'Chosen-Password!23'];
}

function activationTestPreview($test, string $rows): string
{
    $csv = "student_id,name,email,programme,course,semester\n".$rows;

    return $test->post(route('admin.students.import.preview'), [
        'roster' => UploadedFile::fake()->createWithContent('roster.csv', $csv),
    ])->assertOk()->viewData('token');
}

test('pending accounts cannot sign in or access authenticated student routes, even with known credentials or a session', function () {
    $pending = activationTestStudent(['password' => Hash::make('Known-Pending-Password')]);
    $this->post(route('login'), ['email' => $pending->email, 'password' => 'Known-Pending-Password', 'remember' => 'on'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->actingAs($pending);
    foreach (['dashboard', 'profile.edit', 'moods.create', 'password.confirm'] as $route) {
        $this->get(route($route))->assertForbidden();
    }
    $this->post(route('logout'))->assertRedirect('/');
    $this->assertGuest();
});

test('ordinary recovery cannot send links or consume either type of token for pending users', function () {
    Notification::fake();
    $student = activationTestStudent();
    $oldRecovery = Password::broker('users')->createToken($student);
    $activation = Password::broker(StudentActivation::BROKER)->createToken($student);
    $original = $student->password;
    $this->post(route('password.email'), ['email' => $student->email])->assertSessionHasErrors('email');
    foreach ([$oldRecovery, $activation] as $token) {
        $this->post(route('password.store'), activationTestPassword() + ['email' => $student->email, 'token' => $token])
            ->assertSessionHasErrors('email');
    }
    $this->postJson(route('student.activation.store'), activationTestPassword() + [
        'student' => $student->id, 'activation_token' => $oldRecovery,
    ])->assertUnprocessable()->assertDontSee($oldRecovery);
    Notification::assertNothingSent();
    expect($student->fresh()->password)->toBe($original)
        ->and($student->fresh()->isPendingStudent())->toBeTrue()
        ->and(Password::broker(StudentActivation::BROKER)->tokenExists($student, $activation))->toBeTrue();
});

test('confirmation creates only pending students and individual mailed links activate exactly once', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $existing = User::factory()->create(['student_id' => 'EXISTING', 'email' => 'existing@example.test']);
    $before = $existing->fresh()->getAttributes();
    $this->actingAs($admin);
    $token = activationTestPreview($this,
        "0001,Student One,one@example.test,SVM,Course,1\n".
        "0002,Student Two,two@example.test,DVM,Course,2\n".
        "EXISTING,Replacement,existing@example.test,SVM,Course,1\n");
    $confirm = ['preview_token' => $token, 'reviewed' => '1', 'account_status' => 'active'];
    $result = $this->post(route('admin.students.import.confirm'), $confirm)->assertOk()
        ->assertSee('2 students created with Pending Activation')->assertSee('accepted 2 invitations');
    expect($result->viewData('result'))->toBe(['created' => 2, 'accepted' => 2, 'failed' => []]);

    $one = User::where('student_id', '0001')->sole();
    $two = User::where('student_id', '0002')->sole();
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($one->isPendingStudent())->toBeTrue()
        ->and($two->isPendingStudent())->toBeTrue()
        ->and($one->password)->not->toBe($two->password)
        ->and($existing->fresh()->getAttributes())->toBe($before)
        ->and($messages)->toHaveCount(2)
        ->and($messages[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe($one->email);

    $link = activationTestLink($two);
    $secret = $link['activation_token'];
    Password::broker('users')->createToken($two);
    $result->assertDontSee($secret)->assertDontSee($two->password);
    $this->get(route('admin.students.index'))->assertSee('Pending Activation')->assertDontSee($secret);
    $this->get(route('admin.students.show', $two))->assertSee('Send activation invitation')->assertDontSee($secret);
    expect(DB::table('student_activation_tokens')->where('email', $two->email)->value('token'))->not->toBe($secret);
    $this->post(route('admin.students.import.confirm'), $confirm)->assertForbidden();
    Storage::disk('local')->assertMissing(AdminStudentImportController::DIRECTORY.'/'.$token);
    $this->assertDatabaseCount('users', 4);

    $this->post(route('logout'))->assertRedirect('/');
    $this->get(route('student.activation.show'))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee($secret);
    $this->postJson(route('student.activation.store'), ['student' => $one->id] + $link + activationTestPassword())->assertUnprocessable();
    $this->postJson(route('student.activation.store'), $link + ['password' => 'wrong'])
        ->assertUnprocessable()->assertDontSee($secret);
    $this->postJson(route('student.activation.store'), $link + activationTestPassword())
        ->assertOk()->assertJsonPath('message', 'Account activated. You can now sign in.')->assertDontSee($secret);
    $this->assertGuest();
    $this->assertDatabaseMissing('student_activation_tokens', ['email' => $two->email]);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $two->email]);
    expect($two->fresh()->hasActiveAccount())->toBeTrue()
        ->and($two->fresh()->email_verified_at)->toBeNull()
        ->and(Hash::check(activationTestPassword()['password'], $two->fresh()->password))->toBeTrue()
        ->and($one->fresh()->isPendingStudent())->toBeTrue();

    $this->postJson(route('student.activation.store'), $link + activationTestPassword())->assertUnprocessable()->assertDontSee($secret);
    $this->post(route('login'), ['email' => $two->email, 'password' => activationTestPassword()['password']])
        ->assertRedirect(route('moods.create'));
    $this->assertAuthenticatedAs($two);
});

test('activation expires, resend rotates its token, and correcting an email invalidates the old link', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = activationTestStudent(['student_id' => 'ACT-1']);
    $this->actingAs($admin);
    $send = route('admin.students.activation-invitation', $student);
    $this->post($send)->assertSessionHas('success');
    $original = activationTestLink($student);
    $this->post($send)->assertSessionHas('error');
    $this->travel(2)->minutes();
    $this->post($send)->assertSessionHas('success');
    $rotated = activationTestLink($student);
    expect($rotated['activation_token'])->not->toBe($original['activation_token']);
    $this->postJson(route('student.activation.store'), $original + activationTestPassword())->assertUnprocessable();

    $this->travel(61)->minutes();
    $this->postJson(route('student.activation.store'), $rotated + activationTestPassword())->assertUnprocessable();
    expect($student->fresh()->isPendingStudent())->toBeTrue();

    $this->post($send)->assertSessionHas('success');
    $oldEmail = $student->email;
    $oldLink = activationTestLink($student);
    $this->patch(route('admin.students.update', $student), [
        'student_id' => $student->student_id,
        'name' => $student->name,
        'email' => 'corrected@example.test',
    ])->assertSessionHas('success');
    $this->assertDatabaseMissing('student_activation_tokens', ['email' => $oldEmail]);
    $this->post($send)->assertSessionHas('success');
    $current = activationTestLink($student->fresh());
    $this->postJson(route('student.activation.store'), $oldLink + activationTestPassword())->assertUnprocessable();
    $this->postJson(route('student.activation.store'), $current + activationTestPassword())->assertOk();
});

test('failed invitation delivery is visible, leaves a pending account, and can be retried', function () {
    Log::spy();
    Event::listen(MessageSending::class, function () {
        throw new RuntimeException('private transport diagnostic');
    });
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    $token = activationTestPreview($this, "001,Student,student@example.test,SVM,Course,1\n");
    $this->post(route('admin.students.import.confirm'), ['preview_token' => $token, 'reviewed' => '1'])
        ->assertOk()->assertSee('1 invitations could not be sent')->assertDontSee('private transport diagnostic');
    $student = User::where('student_id', '001')->sole();
    expect($student->isPendingStudent())->toBeTrue();
    $this->assertDatabaseMissing('student_activation_tokens', ['email' => $student->email]);
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');

    Event::forget(MessageSending::class);
    $this->post(route('admin.students.activation-invitation', $student))->assertSessionHas('success');
    activationTestLink($student);
});

test('deployment opt-in and a private mail transport are required and only Admin can resend', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = activationTestStudent();
    $send = route('admin.students.activation-invitation', $student);
    $this->post($send)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create(['role' => 'student']))->post($send)->assertForbidden();
    $this->actingAs($admin);
    $token = activationTestPreview($this, "001,Student,student@example.test,SVM,Course,1\n");
    $confirm = ['preview_token' => $token, 'reviewed' => '1'];
    config(['student_onboarding.import_enabled' => false]);
    $this->post(route('admin.students.import.confirm'), $confirm)->assertServiceUnavailable();
    config(['student_onboarding.import_enabled' => true, 'student_onboarding.activation_mailer' => 'log']);
    $this->post(route('admin.students.import.confirm'), $confirm)->assertServiceUnavailable();
    $this->post($send)->assertSessionHas('error');
    $this->assertDatabaseCount('student_activation_tokens', 0);
    $this->assertDatabaseCount('users', 3);
});

test('a unique conflict after revalidation rolls back the entire batch before any invitation', function () {
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    $token = activationTestPreview($this,
        "001,First,first@example.test,SVM,Course,1\n002,Second,second@example.test,SVM,Course,1\n");
    $this->mock(StudentAccountImport::class)->shouldReceive('create')->once()->andReturnUsing(function ($proposed) {
        User::factory()->create(['student_id' => '002', 'email' => 'competing@example.test']);
        return (new StudentAccountImport)->create($proposed);
    });
    $this->post(route('admin.students.import.confirm'), ['preview_token' => $token, 'reviewed' => '1'])->assertConflict();
    $this->assertDatabaseMissing('users', ['student_id' => '001']);
    $this->assertDatabaseHas('users', ['student_id' => '002', 'email' => 'competing@example.test']);
    $this->assertDatabaseCount('student_activation_tokens', 0);
    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(0);
});

test('manual student creation and the database default keep existing-style accounts active', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->post(route('admin.students.store'), [
        'student_id' => 'MANUAL',
        'name' => 'Manual Student',
        'email' => 'manual@example.test',
        'programme' => 'DVM',
        'course' => 'Course',
        'semester' => '1',
        'account_status' => 'pending_activation',
    ] + activationTestPassword())->assertSessionHasNoErrors();
    $manual = User::where('student_id', 'MANUAL')->sole();
    DB::table('users')->insert(['name' => 'Existing-style record', 'email' => 'existing@example.test', 'password' => $manual->password]);
    expect($manual->hasActiveAccount())->toBeTrue()
        ->and(User::where('email', 'existing@example.test')->sole()->hasActiveAccount())->toBeTrue();
    $this->assertDatabaseCount('student_activation_tokens', 0);
    $this->post(route('logout'));
    $this->post(route('login'), ['email' => $manual->email, 'password' => activationTestPassword()['password']])
        ->assertRedirect(route('moods.create'));
    $this->assertAuthenticatedAs($manual);
});

test('the migration gives a pre-existing account active access and protects pending accounts on rollback', function () {
    $migration = require database_path('migrations/2026_11_28_000000_add_student_account_activation.php');
    $migration->down();
    DB::table('users')->insert([
        'name' => 'Pre-migration student',
        'email' => 'legacy@example.test',
        'password' => Hash::make('Legacy-Password'),
    ]);
    $migration->up();

    $legacy = User::where('email', 'legacy@example.test')->sole();
    expect($legacy->hasActiveAccount())->toBeTrue();
    $this->post(route('login'), ['email' => $legacy->email, 'password' => 'Legacy-Password'])
        ->assertRedirect(route('moods.create'));
    $this->assertAuthenticatedAs($legacy);

    activationTestStudent();
    expect(fn () => $migration->down())->toThrow(LogicException::class);
    $this->assertDatabaseHas('users', ['account_status' => User::ACCOUNT_PENDING]);
});
