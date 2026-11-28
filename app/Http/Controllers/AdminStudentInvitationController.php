<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\StudentActivation;

class AdminStudentInvitationController extends Controller
{
    public function store(User $user, StudentActivation $activation)
    {
        abort_unless($user->isPendingStudent(), 404);

        $sent = $activation->invite($user->getKey());

        return redirect()->route('admin.students.show', $user)->with(
            $sent ? 'success' : 'error',
            $sent
                ? 'The mail transport accepted the activation invitation.'
                : 'The invitation could not be sent. Check the mail configuration and wait at least one minute before retrying.',
        );
    }
}
