<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {

    $middleware->alias([
        'active-account' => \App\Http\Middleware\EnsureActiveAccount::class,
        'public-registration' => \App\Http\Middleware\EnsurePublicRegistrationIsEnabled::class,
        'demo.onboarding' => \App\Http\Middleware\EnsureDemoModeAllowsOnboarding::class,
        'demo.safe' => \App\Http\Middleware\EnsureDemoModeDataIsSafe::class,
        'demo.student' => \App\Http\Middleware\EnsureReservedDemoStudentAccess::class,
        'role' => \App\Http\Middleware\RoleMiddleware::class,
        'student.mood.checked' => \App\Http\Middleware\EnsureStudentMoodCheckIn::class,
    ]);

})
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash('activation_token');
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
