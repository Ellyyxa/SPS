<?php

namespace App\Services;

use App\Mail\StudentActivationInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

class StudentActivation
{
    public const BROKER = 'student_activation';

    public function invitationMailer(): ?string
    {
        if (config('demo_mode.enabled')) {
            return null;
        }

        $name = config('student_onboarding.activation_mailer');
        $mailers = config('mail.mailers', []);
        $mailer = is_string($name) ? ($mailers[$name] ?? null) : null;

        // Only a direct, explicitly selected transport may receive activation secrets.
        if (! $mailer || config('mail.driver') || isset($mailer['url'])) {
            return null;
        }

        $transport = $mailer['transport'] ?? null;
        if (app()->environment('testing')) {
            return $transport === 'array' ? $name : null;
        }

        return $transport === 'smtp' && ! config('app.debug') && parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https'
            ? $name : null;
    }

    public function invite(int $studentId): bool
    {
        $mailer = $this->invitationMailer();
        if ($mailer === null) {
            return false;
        }

        try {
            $broker = Password::broker(self::BROKER);
            $invitation = DB::transaction(function () use ($studentId, $broker) {
                $student = User::query()->lockForUpdate()->find($studentId);
                if (! $student?->isPendingStudent() || $broker->getRepository()->recentlyCreatedToken($student)) {
                    return null;
                }

                return [$student->email, $broker->createToken($student)];
            });
        } catch (Throwable) {
            return false;
        }

        if ($invitation === null) {
            return false;
        }

        [$email, $token] = $invitation;

        try {
            // Fragments stay out of HTTP request URLs and access logs.
            $url = rtrim((string) config('app.url'), '/').route('student.activation.show', absolute: false)
                .'#'.$studentId.':'.$token;
            $sent = Mail::mailer($mailer)->to($email)->send(new StudentActivationInvitation(
                $url, config('auth.passwords.'.self::BROKER.'.expire')
            ));
            if ($sent !== null) {
                return true;
            }
        } catch (Throwable) {
            // Transport diagnostics can include a copy of the invitation.
            // The caller receives a delivery failure without those diagnostics.
        }

        try {
            $this->revokeFailedInvitation($studentId, $token);
        } catch (Throwable) {
            // If persistence is unavailable, the token still expires normally.
        }

        return false;
    }

    public function activate(int $studentId, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): bool
    {
        return DB::transaction(function () use ($studentId, $token, $password) {
            $student = User::query()->lockForUpdate()->find($studentId);
            $broker = Password::broker(self::BROKER);
            if (! $student?->isPendingStudent() || ! $broker->tokenExists($student, $token)) {
                return false;
            }

            $student->password = Hash::make($password);
            $student->remember_token = Str::random(60);
            $student->email_verified_at ??= now();
            $student->account_status = User::ACCOUNT_ACTIVE;
            if (! $student->save()) {
                return false;
            }

            $broker->deleteToken($student);
            Password::broker()->deleteToken($student);

            return true;
        });
    }

    private function revokeFailedInvitation(int $studentId, #[\SensitiveParameter] string $token): void
    {
        DB::transaction(function () use ($studentId, $token) {
            $student = User::query()->lockForUpdate()->find($studentId);
            $broker = Password::broker(self::BROKER);
            if ($student?->isPendingStudent() && $broker->tokenExists($student, $token)) {
                $broker->deleteToken($student);
            }
        });
    }
}
