<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDemoModeAllowsOnboarding
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(config('demo_mode.enabled'), 404);

        return $next($request);
    }
}
