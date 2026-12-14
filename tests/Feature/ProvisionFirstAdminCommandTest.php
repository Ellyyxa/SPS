<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    expect(Schema::hasTable('users'))->toBeTrue();
});

function runFirstAdminProvisioning(array $answers)
{
    $command = app(\Illuminate\Contracts\Console\Kernel::class)->all()['sps:provision-first-admin'];
    $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
    $tester->setInputs($answers);
    $tester->execute([], ['interactive' => true]);

    return $tester;
}

function validFirstAdminAnswers(
    string $password = 'Sps-TestPass!9842',
    bool $identityConfirmed = true,
    string $email = 'first.admin@sps.test',
): array {
    return [
        'Approved SPS Admin',
        $email,
        $identityConfirmed ? 'yes' : 'no',
        $password,
        $password,
    ];
}

it('provisions a verified active Admin with a hashed password and valid authentication', function () {
    $tester = runFirstAdminProvisioning(validFirstAdminAnswers());

    expect($tester->getStatusCode())->toBe(0)
        ->and(User::query()->where('role', 'admin')->count())->toBe(1);

    $admin = User::query()->where('role', 'admin')->sole();

    expect($admin->name)->toBe('Approved SPS Admin')
        ->and($admin->email)->toBe('first.admin@sps.test')
        ->and($admin->role)->toBe('admin')
        ->and($admin->account_status)->toBe(User::ACCOUNT_ACTIVE)
        ->and($admin->email_verified_at)->not->toBeNull()
        ->and($admin->password)->not->toBe('Sps-TestPass!9842')
        ->and(Hash::check('Sps-TestPass!9842', $admin->password))->toBeTrue();

    expect(Auth::attempt(['email' => $admin->email, 'password' => 'Sps-TestPass!9842']))->toBeTrue();
});

it('refuses to provision when an Admin already exists without changing that account', function () {
    $existing = User::factory()->create(['role' => 'admin', 'email' => 'existing.admin@sps.test']);

    $tester = runFirstAdminProvisioning(validFirstAdminAnswers());

    expect($tester->getStatusCode())->not->toBe(0)
        ->and(User::query()->where('role', 'admin')->count())->toBe(1)
        ->and($existing->fresh()->email)->toBe('existing.admin@sps.test');
});

it('rejects an email already assigned to a non-admin account', function () {
    User::factory()->create(['email' => 'used.address@sps.test']);

    $tester = runFirstAdminProvisioning(validFirstAdminAnswers(email: 'USED.ADDRESS@SPS.TEST'));

    expect($tester->getStatusCode())->not->toBe(0)
        ->and(User::query()->where('role', 'admin')->count())->toBe(0)
        ->and(User::query()->where('email', 'used.address@sps.test')->count())->toBe(1);
});

it('rejects an invalid email without creating an account', function () {
    $tester = runFirstAdminProvisioning(validFirstAdminAnswers(email: 'not-an-email'));

    expect($tester->getStatusCode())->not->toBe(0)
        ->and(User::query()->where('role', 'admin')->exists())->toBeFalse();
});

it('rejects a weak password without creating an account', function () {
    $tester = runFirstAdminProvisioning(validFirstAdminAnswers(password: 'short'));

    expect($tester->getStatusCode())->not->toBe(0)
        ->and(User::query()->where('role', 'admin')->exists())->toBeFalse();
});

it('rejects a mismatched password confirmation without creating an account', function () {
    $answers = validFirstAdminAnswers();
    $answers[4] = 'DifferentPass!9842';

    $tester = runFirstAdminProvisioning($answers);

    expect($tester->getStatusCode())->not->toBe(0)
        ->and(User::query()->where('role', 'admin')->exists())->toBeFalse();
});

it('does not create an account if identity confirmation is declined', function () {
    $tester = runFirstAdminProvisioning(validFirstAdminAnswers(identityConfirmed: false));

    expect($tester->getStatusCode())->not->toBe(0)
        ->and(User::query()->count())->toBe(0);
});

it('does not reveal the password or its hash in console output', function () {
    $password = 'NeverEchoThis!3851';
    $tester = runFirstAdminProvisioning(validFirstAdminAnswers(password: $password));
    $output = $tester->getDisplay();
    $storedHash = User::query()->where('role', 'admin')->sole()->password;

    expect($output)->not->toContain($password)
        ->and($output)->not->toContain($storedHash);
});

it('is discoverable under the expected Artisan command name', function () {
    expect(app(\Illuminate\Contracts\Console\Kernel::class)->all())
        ->toHaveKey('sps:provision-first-admin');
});
