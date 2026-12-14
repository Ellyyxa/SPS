<?php

use App\Models\User;

test('public registration is disabled by default for both form and direct submission', function () {
    expect(config('student_onboarding.public_registration_enabled'))->toBeFalse();

    $this->get('/register')->assertNotFound();
    $this->post('/register', [
        'student_id' => 'PUBLIC-REGISTRATION-BLOCKED',
        'name' => 'Unapproved Account',
        'email' => 'unapproved@example.test',
        'programme' => 'SVM',
        'course' => 'KPD',
        'semester' => '1',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertDatabaseMissing('users', ['student_id' => 'PUBLIC-REGISTRATION-BLOCKED']);
});

test('Admin-managed active students receive verification and cannot use protected features first', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->post(route('admin.students.store'), [
        'student_id' => 'ADMIN-MANAGED-VERIFY',
        'name' => 'Synthetic Admin Managed Student',
        'email' => 'admin-managed@example.test',
        'programme' => 'SVM',
        'course' => 'KPD',
        'semester' => '1',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasNoErrors();

    $student = User::where('student_id', 'ADMIN-MANAGED-VERIFY')->sole();

    expect($student->role)->toBe('student')
        ->and($student->hasActiveAccount())->toBeTrue()
        ->and($student->hasVerifiedEmail())->toBeFalse();

    \Illuminate\Support\Facades\Notification::assertSentTo($student, \Illuminate\Auth\Notifications\VerifyEmail::class);

    $this->actingAs($student)->get(route('dashboard'))->assertRedirect(route('verification.notice'));
});
