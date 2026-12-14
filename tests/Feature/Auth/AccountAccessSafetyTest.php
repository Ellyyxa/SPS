<?php

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

beforeEach(function () { Notification::fake(); });

function accountSafetyPayload(User $student, array $changes = []): array
{
    return array_replace($student->only(['student_id', 'name', 'email', 'programme', 'course', 'semester']), $changes);
}

test('admin student email changes clear verification atomically and affect only that student', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'student_id' => 'EMAIL-OWNER']);
    $other = User::factory()->create(['role' => 'student']);
    $originalOther = $other->fresh()->getAttributes();
    $this->actingAs($admin)->patch(route('admin.students.update', $student), accountSafetyPayload($student, [
        'name' => 'Updated name', 'email' => 'changed@example.test', 'email_verified_at' => now()->toDateTimeString(),
    ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.students.show', $student));
    expect($student->fresh()->email)->toBe('changed@example.test')->and($student->fresh()->name)->toBe('Updated name')
        ->and($student->fresh()->email_verified_at)->toBeNull()->and($other->fresh()->getAttributes())->toBe($originalOther);
    Notification::assertNothingSent();
});

test('unchanged email preserves the exact verification timestamp', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'student_id' => 'UNCHANGED-EMAIL']);
    $verifiedAt = $student->fresh()->getRawOriginal('email_verified_at');
    $this->actingAs($admin)->patch(route('admin.students.update', $student), accountSafetyPayload($student, ['name' => 'Changed name']))
        ->assertSessionHasNoErrors();
    expect($student->fresh()->getRawOriginal('email_verified_at'))->toBe($verifiedAt);
});

test('invalid account updates preserve all data and verification', function ($invalid) {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'student_id' => 'VALIDATION-EMAIL']);
    $other = User::factory()->create(['role' => 'student']);
    $original = $student->fresh()->getAttributes();
    $changes = match ($invalid) {
        'duplicate' => ['email' => $other->email],
        'invalid' => ['email' => 'not-email'],
        'invalid name' => ['email' => 'new@example.test', 'name' => ''],
    };
    $this->actingAs($admin)->patch(route('admin.students.update', $student), accountSafetyPayload($student, $changes))
        ->assertSessionHasErrors($invalid === 'invalid name' ? 'name' : 'email');
    expect($student->fresh()->getAttributes())->toBe($original);
})->with(['duplicate', 'invalid', 'invalid name']);

test('failure after account persistence rolls verification and other fields back', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'student_id' => 'ATOMIC-EMAIL']);
    $original = $student->fresh()->getAttributes();
    Event::listen('eloquent.updated: '.User::class, fn () => throw new RuntimeException('Simulated account write failure'));
    $this->withoutExceptionHandling()->actingAs($admin);
    expect(fn () => $this->patch(route('admin.students.update', $student), accountSafetyPayload($student, ['email' => 'new@example.test'])))
        ->toThrow(RuntimeException::class, 'Simulated account write failure');
    expect($student->fresh()->getAttributes())->toBe($original);
});

test('students cannot change another account or their administrator-managed email', function () {
    $student = User::factory()->create(['role' => 'student', 'student_id' => 'PROTECTED-EMAIL']);
    $other = User::factory()->create(['role' => 'student', 'student_id' => 'OTHER-EMAIL']);
    $original = $student->email;
    $this->actingAs($student)->patch(route('admin.students.update', $other), accountSafetyPayload($other, ['email' => 'new@example.test']))->assertForbidden();
    $this->patch(route('profile.update'), ['email' => 'new@example.test', 'user_id' => $other->id])->assertSessionHasNoErrors();
    expect($student->fresh()->email)->toBe($original)->and($other->fresh()->email)->toBe($other->email);
});

test('verification and already-verified redirects use the correct role dashboard', function ($role, $destination) {
    $user = User::factory()->unverified()->create(['role' => $role]);
    $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);
    Event::fake([Verified::class]);
    $this->actingAs($user)->withSession(['url.intended' => $role === 'admin' ? route('tasks.create') : route('admin.dashboard')])
        ->get($url)->assertRedirect(route($destination, ['verified' => 1]));
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    Event::assertDispatchedTimes(Verified::class, 1);
    $this->get($url)->assertRedirect(route($destination, ['verified' => 1]));
    Event::assertDispatchedTimes(Verified::class, 1);
    $this->get(route('verification.notice'))->assertRedirect(route($destination));
    $this->post(route('verification.send'))->assertRedirect(route($destination));
    Notification::assertNothingSent();
})->with([['student', 'dashboard'], ['admin', 'admin.dashboard']]);

test('unverified accounts are sent to verification before protected features', function ($role, $destination) {
    $user = User::factory()->unverified()->create(['role' => $role]);
    if ($role === 'student') {
        $user->moods()->create(['date' => today('Asia/Kuala_Lumpur')->toDateString(), 'mood' => 'Neutral']);
    }
    expect($user instanceof MustVerifyEmail)->toBeTrue();
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route($destination));
    $this->get(route($destination))->assertRedirect(route('verification.notice'));
    $this->get(route($role === 'admin' ? 'admin.profile.edit' : 'profile.edit'))->assertRedirect(route('verification.notice'));
    if ($role === 'student') {
        foreach (['tasks.index', 'calendar', 'moods.index', 'penguin', 'notifications.index'] as $route) $this->get(route($route))->assertRedirect(route('verification.notice'));
        $verifiedStudent = User::factory()->create(['role' => 'student']);
        $this->actingAs($verifiedStudent)->get(route('admin.dashboard'))->assertForbidden();
    }
    expect($user->fresh()->email_verified_at)->toBeNull();
})->with([['student', 'dashboard'], ['admin', 'admin.dashboard']]);

test('verification notice is neutral and authenticated resend remains functional', function ($role) {
    $user = User::factory()->unverified()->create(['role' => $role]);
    $this->actingAs($user)->get(route('verification.notice'))->assertOk()->assertSee('You can request a link')
        ->assertDontSee('we just emailed')->assertSee(route('logout'));
    $this->from(route('verification.notice'))->post(route('verification.send'))->assertRedirect(route('verification.notice'))
        ->assertSessionHas('status', 'verification-link-sent');
    Notification::assertSentTo($user, VerifyEmail::class);
    expect($user->fresh()->email_verified_at)->toBeNull();
})->with(['student', 'admin']);

test('expired tampered foreign-account and outdated-email links never verify an account', function ($kind) {
    $user = User::factory()->unverified()->create(['role' => 'student']);
    $other = User::factory()->unverified()->create(['role' => 'student']);
    $url = URL::temporarySignedRoute('verification.verify', $kind === 'expired' ? now()->subMinute() : now()->addHour(), [
        'id' => $kind === 'foreign' ? $other->id : $user->id,
        'hash' => sha1($kind === 'foreign' ? $other->email : $user->email),
    ]);
    if ($kind === 'tampered') $url .= '&changed=1';
    if ($kind === 'old email') $user->update(['email' => 'new-address@example.test']);
    $this->actingAs($user)->get($url)->assertForbidden();
    expect($user->fresh()->email_verified_at)->toBeNull()->and($other->fresh()->email_verified_at)->toBeNull();
})->with(['expired', 'tampered', 'foreign', 'old email']);

test('verification endpoints require authentication', function () {
    $user = User::factory()->unverified()->create();
    $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);
    $this->get(route('verification.notice'))->assertRedirect(route('login'));
    $this->post(route('verification.send'))->assertRedirect(route('login'));
    $this->get($url)->assertRedirect(route('login'));
    Notification::assertNothingSent();
});

test('registration ignores requested admin role and verification timestamps', function () {
    config(['student_onboarding.public_registration_enabled' => true]);

    $this->post(route('register'), [
        'student_id' => 'SELF-REGISTRATION', 'name' => 'Registration fixture', 'email' => 'registration@example.test',
        'programme' => 'SVM', 'course' => 'KPD', 'semester' => '3',
        'password' => 'password', 'password_confirmation' => 'password', 'role' => 'admin', 'email_verified_at' => now()->toDateTimeString(),
    ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    $user = User::where('student_id', 'SELF-REGISTRATION')->sole();
    expect($user->role)->toBe('student')->and($user->hasActiveAccount())->toBeTrue()->and($user->email_verified_at)->toBeNull();
    Notification::assertSentTo($user, VerifyEmail::class);
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
});

test('password recovery stays available for unverified users without verifying or changing another account', function ($role) {
    $user = User::factory()->unverified()->create(['role' => $role]);
    $other = User::factory()->unverified()->create(['role' => 'student']);
    $originalOther = $other->fresh()->getAttributes();
    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user, $other, $originalOther, $role) {
        $input = ['token' => $notification->token, 'email' => $user->email, 'password' => 'changed-password', 'password_confirmation' => 'changed-password'];
        $this->post(route('password.store'), [...$input, 'email' => $other->email])->assertSessionHasErrors('email');
        expect($other->fresh()->getAttributes())->toBe($originalOther);
        $this->post(route('password.store'), $input)->assertSessionHasNoErrors()->assertRedirect(route('login'));
        expect(Hash::check('changed-password', $user->fresh()->password))->toBeTrue()
            ->and($user->fresh()->email_verified_at)->toBeNull()->and($user->fresh()->role)->toBe($role);
        return true;
    });
})->with(['student', 'admin']);
