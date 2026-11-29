<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get('/profile');

    $response->assertOk();
});

test('student account information remains administrator managed', function () {
    $user = User::factory()->create();
    $original = $user->fresh()->getAttributes();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'student_id' => 'FORGED-ID',
            'programme' => 'DVM',
            'course' => 'Forged course',
            'semester' => '99',
            'role' => 'admin',
            'email_verified_at' => null,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    expect($user->fresh()->getAttributes())->toBe($original);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();
    $verifiedAt = $user->fresh()->getRawOriginal('email_verified_at');

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    expect($user->fresh()->getRawOriginal('email_verified_at'))->toBe($verifiedAt);
});

test('account deletion remains unavailable even with the correct password', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete('/profile', [
            'password' => 'password',
        ]);

    $response->assertStatus(405);
    $this->assertAuthenticatedAs($user);
    $this->assertNotNull($user->fresh());
    expect(Route::has('profile.destroy'))->toBeFalse();
});

test('an incorrect password cannot reach any removed account deletion action', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/profile')
        ->delete('/profile', [
            'password' => 'wrong-password',
        ]);

    $response->assertStatus(405)->assertSessionHasNoErrors();

    $this->assertNotNull($user->fresh());
    $this->assertAuthenticatedAs($user);
});

test('student can replace a profile photo without changing account or academic fields', function ($previous, $shouldDelete) {
    Storage::fake('public');
    Storage::disk('public')->put($previous, 'Previous image fixture');
    $user = User::factory()->unverified()->create([
        'role' => 'student', 'student_id' => 'PHOTO-STUDENT', 'programme' => 'SVM',
        'course' => 'Recorded course', 'semester' => '3', 'profile_photo_path' => $previous,
    ]);
    $user->moods()->create(['date' => today('Asia/Kuala_Lumpur'), 'mood' => 'Neutral']);
    $original = $user->only(['name', 'email', 'student_id', 'programme', 'course', 'semester', 'role', 'email_verified_at']);
    $this->actingAs($user)->patch(route('profile.update'), [
        'profile_photo' => UploadedFile::fake()->image('avatar.png'),
        'email' => 'forged@example.test', 'role' => 'admin',
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));
    $fresh = $user->fresh();
    expect($fresh->profile_photo_path)->toStartWith('profile-photos/')->not->toBe($previous)
        ->and($fresh->only(array_keys($original)))->toEqual($original);
    Storage::disk('public')->assertExists($fresh->profile_photo_path);
    if ($shouldDelete) Storage::disk('public')->assertMissing($previous);
    else Storage::disk('public')->assertExists($previous);
})->with([['profile-photos/old.png', true], ['defaults/avatar.png', false]]);

test('invalid profile uploads leave the existing photo and account untouched', function ($kind) {
    Storage::fake('public');
    $user = User::factory()->create(['profile_photo_path' => 'profile-photos/current.png']);
    Storage::disk('public')->put($user->profile_photo_path, 'Original image fixture');
    $original = $user->fresh()->getAttributes();
    $file = $kind === 'type' ? UploadedFile::fake()->create('document.txt', 1, 'text/plain')
        : UploadedFile::fake()->image('large.png')->size(2049);
    $this->actingAs($user)->patch(route('profile.update'), ['profile_photo' => $file])->assertSessionHasErrors('profile_photo');
    expect($user->fresh()->getAttributes())->toBe($original);
    Storage::disk('public')->assertExists('profile-photos/current.png');
    expect(Storage::disk('public')->allFiles())->toBe(['profile-photos/current.png']);
})->with(['type', 'size']);
