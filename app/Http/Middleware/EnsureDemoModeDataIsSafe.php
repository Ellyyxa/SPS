<?php

namespace App\Http\Middleware;

use App\Services\DemoModeSafetyGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class EnsureDemoModeDataIsSafe
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            if (config('demo_mode.enabled')) {
                app(DemoModeSafetyGuard::class)->assertSafe();
            } else {
                app(DemoModeSafetyGuard::class)->assertOfficialSafe();
            }
        } catch (Throwable $exception) {
            if (app()->environment('testing')) {
                throw $exception;
            }

            abort(503, 'Synthetic data safety verification failed. Contact the environment administrator.');
        }

        return $next($request);
    }
}
