<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProvisionFirstAdmin extends Command
{
    protected $signature = 'sps:provision-first-admin';

    protected $description = 'Interactively provision the first authorized SPS administrator';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('An interactive terminal is required. No account was created.');

            return self::FAILURE;
        }

        try {
            $lock = Cache::lock('sps:first-admin-provisioning', 900);

            if (! $lock->get()) {
                $this->error('First-Admin provisioning is already in progress. No account was created.');

                return self::FAILURE;
            }

            try {
                return $this->provisionFirstAdmin();
            } finally {
                $lock->release();
            }
        } catch (Throwable) {
            // Avoid exposing database details or any input in console output.
            $this->error('Provisioning failed. No account was created.');

            return self::FAILURE;
        }
    }

    private function provisionFirstAdmin(): int
    {
        if (User::query()->where('role', 'admin')->exists()) {
            $this->error('An administrator already exists. No account was changed.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Admin name'));
        $email = mb_strtolower(trim((string) $this->ask('Admin email')));

        $identityValidator = Validator::make([
            'name' => $name,
            'email' => $email,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
        ]);

        if ($identityValidator->fails()) {
            $this->error('The supplied details are invalid. No account was created.');

            return self::FAILURE;
        }

        if (! $this->confirm('Have you verified this person’s identity through an approved out-of-band process?', false)) {
            $this->error('Identity verification was not confirmed. No account was created.');

            return self::FAILURE;
        }

        $password = $this->secret('Admin password');
        $passwordConfirmation = $this->secret('Confirm admin password');

        $validator = Validator::make([
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        if ($validator->fails()) {
            $this->error('The supplied details are invalid. No account was created.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($name, $email, $password): void {
            // Recheck inside the transaction so a repeated invocation cannot add another Admin.
            if (User::query()->where('role', 'admin')->exists()) {
                throw ValidationException::withMessages([
                    'admin' => 'An administrator already exists.',
                ]);
            }

            $user = new User;
            $user->name = $name;
            $user->email = $email;
            $user->role = 'admin';
            $user->account_status = User::ACCOUNT_ACTIVE;
            $user->email_verified_at = now();
            $user->password = $password;
            $user->saveOrFail();
        });

        $this->info('The first administrator was provisioned successfully.');

        return self::SUCCESS;
    }
}
