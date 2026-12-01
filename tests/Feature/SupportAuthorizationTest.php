<?php

use App\Models\SupportStaffAuthorization;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    // Disposable authorization probe only; no application support endpoint exists.
    Route::get('/_test/support-authorization', fn () => response()->noContent())
        ->middleware(['web', 'can:access-student-support']);
});

function supportGrantFixture(User $staff, User $grantor, array $overrides = []): SupportStaffAuthorization
{
    // Explicit test-only fixtures in guarded SQLite, never real-user grants.
    $grant = new SupportStaffAuthorization;
    $grant->forceFill(array_merge([
        'user_id' => $staff->id, 'granted_by' => $grantor->id, 'granted_at' => now()->subMinute(),
    ], $overrides));
    $grant->save();

    return $grant;
}

test('guests are denied by the explicit support gate and middleware', function () {
    expect(Gate::allows('access-student-support'))->toBeFalse();
    $this->get('/_test/support-authorization')->assertForbidden();
});

test('existing accounts have no implicit support access', function ($role) {
    $user = User::factory()->create(['role' => $role]);
    expect(Gate::forUser($user)->allows('access-student-support'))->toBeFalse()
        ->and($user->supportStaffAuthorization)->toBeNull()
        ->and(SupportStaffAuthorization::count())->toBe(0);
    $this->actingAs($user)->get('/_test/support-authorization')->assertForbidden();
})->with(['student', 'admin']);

test('an explicit valid fixture can be checked without changing other administrators access', function () {
    $staff = User::factory()->create(['role' => 'admin']);
    $grantor = User::factory()->create(['role' => 'admin']);
    $grant = supportGrantFixture($staff, $grantor);
    expect(Gate::forUser($staff)->allows('access-student-support'))->toBeTrue()
        ->and(Gate::forUser($grantor)->allows('access-student-support'))->toBeFalse()
        ->and($grant->user->id)->toBe($staff->id)
        ->and($grant->grantor->id)->toBe($grantor->id);
    $this->actingAs($staff)->get('/_test/support-authorization')->assertNoContent();
});

test('students cannot gain access even with a grant fixture', function () {
    $student = User::factory()->create(['role' => 'student']);
    supportGrantFixture($student, User::factory()->create(['role' => 'admin']));
    expect(Gate::forUser($student)->allows('access-student-support'))->toBeFalse();
    $this->actingAs($student)->get('/_test/support-authorization')->assertForbidden();
});

test('incomplete future revoked and self-issued grants fail closed', function ($attributes) {
    $staff = User::factory()->create(['role' => 'admin']);
    $grantor = User::factory()->create(['role' => 'admin']);
    $overrides = match ($attributes) {
        'missing grantor' => ['granted_by' => null],
        'missing date' => ['granted_at' => null],
        'future' => ['granted_at' => now()->addDay()],
        'revoked date' => ['revoked_at' => now()],
        'revoked actor' => ['revoked_by' => $grantor->id],
        'self-issued' => ['granted_by' => $staff->id],
        'student grantor' => ['granted_by' => User::factory()->create(['role' => 'student'])->id],
    };
    supportGrantFixture($staff, $grantor, $overrides);
    expect(Gate::forUser($staff)->allows('access-student-support'))->toBeFalse();
    $this->actingAs($staff)->get('/_test/support-authorization')->assertForbidden();
})->with(['missing grantor', 'missing date', 'future', 'revoked date', 'revoked actor', 'self-issued', 'student grantor']);

test('revocation immediately denies subsequent requests despite a preloaded relation', function () {
    $staff = User::factory()->create(['role' => 'admin']);
    $grantor = User::factory()->create(['role' => 'admin']);
    $grant = supportGrantFixture($staff, $grantor);
    $staff->load('supportStaffAuthorization');
    $this->actingAs($staff)->get('/_test/support-authorization')->assertNoContent();
    $grant->revoked_at = now();
    $grant->revoked_by = $grantor->id;
    $grant->save();
    expect(Gate::forUser($staff)->allows('access-student-support'))->toBeFalse()
        ->and($grant->revoker->id)->toBe($grantor->id);
    $this->get('/_test/support-authorization')->assertForbidden();
});

test('database role changes override stale authenticated user instances', function () {
    $staff = User::factory()->create(['role' => 'admin']);
    supportGrantFixture($staff, User::factory()->create(['role' => 'admin']));
    expect(Gate::forUser($staff)->allows('access-student-support'))->toBeTrue();
    User::whereKey($staff->id)->update(['role' => 'student']);
    expect($staff->role)->toBe('admin')
        ->and(Gate::forUser($staff)->allows('access-student-support'))->toBeFalse();
});

test('authorization metadata cannot be mass assigned from request data', function () {
    expect(fn () => SupportStaffAuthorization::create(['user_id' => 1, 'granted_at' => now()]))
        ->toThrow(MassAssignmentException::class);
    expect(SupportStaffAuthorization::count())->toBe(0);
});

test('student and admin login redirects remain unchanged without support grants', function ($role, $destination) {
    $user = User::factory()->create(['role' => $role]);
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route($destination));
    $this->assertAuthenticatedAs($user);
    expect(SupportStaffAuthorization::count())->toBe(0);
})->with([['student', 'moods.create'], ['admin', 'admin.dashboard']]);
