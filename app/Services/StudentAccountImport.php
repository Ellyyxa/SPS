<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class StudentAccountImport
{
    /** @return list<int> IDs of the newly created students. */
    public function create(array $proposed): array
    {
        return DB::transaction(function () use ($proposed) {
            $created = [];
            foreach ($proposed as $fields) {
                $student = new User(array_intersect_key($fields, array_flip(StudentRoster::HEADERS)));
                $student->role = 'student';
                $student->account_status = User::ACCOUNT_PENDING;
                $student->password = bin2hex(random_bytes(32));
                if (! $student->save()) {
                    throw new RuntimeException('An imported account could not be saved.');
                }
                $created[] = $student->getKey();
            }

            return $created;
        });
    }
}
