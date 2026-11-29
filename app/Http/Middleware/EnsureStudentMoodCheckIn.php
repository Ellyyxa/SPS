<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStudentMoodCheckIn
{
    /**
     * Send students without a mood entry for today to the daily check-in.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $this->requiredFor($user)) {
            return redirect()->route('moods.create');
        }

        return $next($request);
    }

    public function requiredFor(User $user): bool
    {
        return $user->role === 'student'
            && ! $user->moods()->whereDate('date', today('Asia/Kuala_Lumpur')->toDateString())->exists();
    }
}
