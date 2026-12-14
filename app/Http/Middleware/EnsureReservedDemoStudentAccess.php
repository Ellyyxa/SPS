<?php

namespace App\Http\Middleware;

use App\Services\DemoModeSafetyGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Keep reserved synthetic accounts out of student-facing activity in official mode. */
class EnsureReservedDemoStudentAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $reservedIds = array_values((array) config('demo_mode.student_ids', []));

        if ($user && $user->role === 'student' && in_array($user->student_id, $reservedIds, true)) {
            if (! config('demo_mode.enabled')) {
                abort(403, 'This synthetic demonstration account is unavailable in official mode.');
            }

            try {
                app(DemoModeSafetyGuard::class)->assertSafe();
            } catch (Throwable $exception) {
                if (app()->environment('testing')) {
                    throw $exception;
                }

                abort(503, 'Synthetic data safety verification failed. Contact the environment administrator.');
            }
        }

        return $next($request);
    }
}
