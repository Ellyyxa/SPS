<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class VerifySyntheticDemoStudents extends Command
{
    private const STUDENT_IDS = [
        'BKV0425KA901',
        'BKV0425KA902',
        'BKV0425KA903',
        'BKV0425KA904',
        'BKV0425KA905',
    ];

    private const EMAIL_DOMAIN = 'example.com';

    private const CONFIRMATION_PHRASE = 'VERIFY FIVE SPS SYNTHETIC DEMO STUDENTS';

    protected $signature = 'sps:verify-demo-students
        {--apply : Set email_verified_at for the exact reviewed synthetic student allowlist}
        {--confirm : Require the interactive exact-phrase confirmation before writing}';

    protected $description = 'Preview or explicitly verify the five reserved synthetic SPS demo students';

    public function handle(): int
    {
        try {
            if (! $this->option('apply')) {
                return $this->report($this->preflight(false));
            }

            $preview = $this->preflight(false);
            if ($preview['students_to_verify'] === 0) {
                return $this->report([
                    'status' => 'already-verified',
                    'target_students' => count(self::STUDENT_IDS),
                    'newly_verified' => 0,
                    'already_verified' => count(self::STUDENT_IDS),
                    'tasks' => $preview['tasks'],
                    'moods' => $preview['moods'],
                    'writes' => false,
                ]);
            }

            if (! $this->input->isInteractive() || ! $this->option('confirm')) {
                $this->error('Interactive confirmation is required. No student accounts were changed.');

                return self::FAILURE;
            }

            $phrase = (string) $this->ask('Type the exact confirmation phrase: '.self::CONFIRMATION_PHRASE);
            if (! hash_equals(self::CONFIRMATION_PHRASE, trim($phrase))) {
                $this->error('Confirmation did not match. No student accounts were changed.');

                return self::FAILURE;
            }

            $newlyVerified = DB::transaction(function (): int {
                $state = $this->preflight(true);
                $unverifiedIds = $state['unverified_user_ids'];
                if ($unverifiedIds === []) {
                    return 0;
                }

                $timestamp = now();
                foreach ($unverifiedIds as $userId) {
                    $changed = DB::table('users')->where('id', $userId)
                        ->whereNull('email_verified_at')
                        ->update(['email_verified_at' => $timestamp]);
                    if ($changed !== 1) {
                        throw new RuntimeException('Synthetic student verification state changed during the transaction.');
                    }
                }

                return count($unverifiedIds);
            }, 3);

            return $this->report([
                'status' => $newlyVerified > 0 ? 'verified' : 'already-verified',
                'target_students' => count(self::STUDENT_IDS),
                'newly_verified' => $newlyVerified,
                'already_verified' => count(self::STUDENT_IDS) - $newlyVerified,
                'tasks' => 0,
                'moods' => 0,
                'writes' => $newlyVerified > 0,
            ]);
        } catch (Throwable) {
            // Do not expose account details, SQL errors, or submitted input.
            $this->error('Synthetic student verification preflight failed. No unsafe changes were made.');

            return self::FAILURE;
        }
    }

    /** @return array<string, mixed> */
    private function preflight(bool $lockForUpdate): array
    {
        $configuredIds = array_values((array) config('demo_mode.student_ids', []));
        $expectedIds = self::STUDENT_IDS;
        sort($configuredIds, SORT_STRING);
        sort($expectedIds, SORT_STRING);
        if ($configuredIds !== $expectedIds) {
            throw new RuntimeException('The reserved Demo Mode account allowlist differs from the reviewed list.');
        }

        $query = User::query()->orderBy('id');
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
        $users = $query->get();
        $admins = $users->where('role', 'admin')->values();
        $students = $users->where('role', 'student')->values();

        if ($users->count() !== 6 || $admins->count() !== 1 || $students->count() !== 5) {
            throw new RuntimeException('The database does not contain exactly the reviewed Admin and five students.');
        }

        $admin = $admins->first();
        if (! $admin->hasActiveAccount() || ! $admin->hasVerifiedEmail()) {
            throw new RuntimeException('The sole Admin is not active and verified.');
        }

        $studentsById = $students->keyBy('student_id');
        $actualIds = $studentsById->keys()->map(fn ($id) => (string) $id)->all();
        sort($actualIds, SORT_STRING);
        $expectedIds = self::STUDENT_IDS;
        sort($expectedIds, SORT_STRING);
        if ($actualIds !== $expectedIds) {
            throw new RuntimeException('The student accounts do not match the reviewed allowlist.');
        }

        $studentEmails = [];
        foreach (self::STUDENT_IDS as $studentId) {
            $student = $studentsById->get($studentId);
            $email = mb_strtolower(trim((string) $student?->email));
            $at = strrpos($email, '@');
            $domain = $at === false ? '' : substr($email, $at + 1);

            if (! $student || $student->role !== 'student' || ! $student->hasActiveAccount()
                || filter_var($email, FILTER_VALIDATE_EMAIL) === false || $domain !== self::EMAIL_DOMAIN) {
                throw new RuntimeException('A reserved student failed the synthetic identity checks.');
            }
            $studentEmails[] = $email;
        }

        if (count(array_unique($studentEmails)) !== count(self::STUDENT_IDS)) {
            throw new RuntimeException('The reserved students do not have unique synthetic email addresses.');
        }

        $unverified = $students->filter(fn (User $student) => ! $student->hasVerifiedEmail())->values();
        $taskCount = DB::table('tasks')->count();
        $moodCount = DB::table('moods')->count();
        if ($unverified->isNotEmpty() && ($taskCount > 0 || $moodCount > 0)) {
            throw new RuntimeException('Existing task or mood activity prevents initial synthetic verification.');
        }

        return [
            'status' => $unverified->isEmpty() ? 'already-verified' : 'dry-run',
            'target_students' => count(self::STUDENT_IDS),
            'already_verified' => count(self::STUDENT_IDS) - $unverified->count(),
            'students_to_verify' => $unverified->count(),
            'tasks' => $taskCount,
            'moods' => $moodCount,
            'writes' => false,
            'unverified_user_ids' => $unverified->pluck('id')->all(),
        ];
    }

    /** @param array<string, mixed> $summary */
    private function report(array $summary): int
    {
        $this->line('SYNTHETIC DEMO STUDENT VERIFICATION — READ ONLY UNLESS EXPLICITLY CONFIRMED');
        foreach ($summary as $key => $value) {
            if ($key === 'unverified_user_ids') {
                continue;
            }
            $formatted = is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value;
            $this->line($key.': '.$formatted);
        }

        return self::SUCCESS;
    }
}
