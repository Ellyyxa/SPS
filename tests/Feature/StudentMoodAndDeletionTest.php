<?php

use App\Models\User;
use App\Services\StudentActivation;
use Carbon\Carbon;
use Illuminate\Support\Facades\Password;

test('fresh student must record the Malaysian day before using protected features', function () {
    $this->travelTo(Carbon::parse('2026-11-28 15:59:59', 'UTC'));
    $student = User::factory()->create(['role' => 'student']);
    $this->post(route('login'), ['email' => $student->email, 'password' => 'password'])
        ->assertRedirect(route('moods.create'));
    foreach (['dashboard', 'tasks.index', 'tasks.create', 'calendar', 'study-planner.index', 'penguin', 'profile.edit', 'moods.index', 'notifications.index'] as $route) {
        $this->get(route($route))->assertRedirect(route('moods.create'));
    }
    $this->post(route('tasks.store'))->assertRedirect(route('moods.create'));
    $this->post(route('study-planner.preview'))->assertRedirect(route('moods.create'));
    $this->get(route('moods.create'))->assertOk()->assertDontSee('Back to dashboard');
    $this->post(route('moods.store'), ['date' => '2026-11-27', 'mood' => 'Neutral'])->assertRedirect();
    $this->get(route('dashboard'))->assertRedirect(route('moods.create'));
    $this->post(route('moods.store'), ['mood' => 'Happy'])->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertOk();
    $this->get(route('tasks.index'))->assertOk();
    $this->travelTo(Carbon::parse('2026-11-28 16:00:00', 'UTC'));
    $this->get(route('dashboard'))->assertRedirect(route('moods.create'));
    $this->post(route('moods.store'), ['mood' => 'Happy'])->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertOk();
    expect($student->moods()->count())->toBe(3);
});

test('unchecked students can log out and Admin login is exempt', function () {
    $this->actingAs(User::factory()->create(['role' => 'student']))->post(route('logout'))->assertRedirect('/');
    $this->assertGuest();

    $admin = User::factory()->create(['role' => 'admin']);
    $this->post(route('login'), ['email' => $admin->email, 'password' => 'password'])->assertRedirect(route('admin.dashboard'));
    $this->get(route('admin.dashboard'))->assertOk();
});

test('Admin confirms permanent deletion of a student and only student-owned rows and tokens are removed', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'account_status' => User::ACCOUNT_PENDING, 'student_id' => 'DELETE-TEST']);
    $other = User::factory()->create(['role' => 'student']);
    $task = $student->tasks()->create(['title' => 'Synthetic', 'due_date' => today(), 'priority' => 'High', 'difficulty' => 1, 'status' => 'Pending']);
    $student->moods()->create(['date' => today(), 'mood' => 'Happy']);
    $payload = ['admin_id' => $admin->id, 'title' => 'Synthetic', 'message' => 'Test'];
    $alert = $student->notifications()->create($payload);
    $otherAlert = $other->notifications()->create($payload);
    $activation = Password::broker(StudentActivation::BROKER);
    $recovery = Password::broker();
    $token = $activation->createToken($student);
    $reset = $recovery->createToken($student);

    $this->actingAs($admin)->get(route('admin.students.index'))->assertOk()
        ->assertSee($student->name)->assertSee('DELETE-TEST')->assertSee('Deletion is permanent')
        ->assertSee('method="dialog"', false)->assertSee('Cancel');
    // Opening or cancelling confirmation submits no DELETE request.
    $this->assertDatabaseHas('users', ['id' => $student->id]);
    $this->delete(route('admin.students.destroy', $student))->assertRedirect(route('admin.students.index'))
        ->assertSessionHas('success');
    $this->get(route('admin.students.index'))->assertOk()->assertDontSee('DELETE-TEST');
    $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
    $this->assertDatabaseMissing('moods', ['user_id' => $student->id]);
    $this->assertDatabaseMissing('notifications', ['id' => $alert->id]);
    $this->assertDatabaseHas('notifications', ['id' => $otherAlert->id]);
    $this->assertDatabaseHas('users', ['id' => $other->id]);
    expect($activation->tokenExists($student, $token))->toBeFalse()
        ->and($recovery->tokenExists($student, $reset))->toBeFalse();
    $this->delete(route('admin.students.destroy', $student))->assertNotFound();
});

test('student callers are denied and Admin targets are protected', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student']);
    $this->actingAs($student)->delete(route('admin.students.destroy', $student))->assertForbidden();
    $this->actingAs($admin)->delete(route('admin.students.destroy', $admin))->assertNotFound();
    $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => 'admin']);
    $this->assertDatabaseHas('users', ['id' => $student->id]);
});

test('deleting a student cannot cascade into another user notification', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student']);
    $other = User::factory()->create(['role' => 'student']);
    $task = $student->tasks()->create(['title' => 'Synthetic', 'due_date' => today(), 'priority' => 'High', 'difficulty' => 1, 'status' => 'Pending']);
    $alert = $other->notifications()->create(['admin_id' => $admin->id, 'task_id' => $task->id, 'title' => 'Synthetic', 'message' => 'Test']);
    $token = Password::broker(StudentActivation::BROKER)->createToken($student);
    $this->actingAs($admin)->delete(route('admin.students.destroy', $student))->assertConflict();
    $this->assertDatabaseHas('notifications', ['id' => $alert->id]);
    expect(Password::broker(StudentActivation::BROKER)->tokenExists($student, $token))->toBeTrue();
});
