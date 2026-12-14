<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePublicRegistrationIsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(config('demo_mode.enabled'), 404);
        abort_unless(config('student_onboarding.public_registration_enabled', false), 404);

        return $next($request);
    }
}
