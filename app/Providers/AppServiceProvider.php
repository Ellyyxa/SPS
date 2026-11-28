<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Existing category-only admin monitoring does not authorize identifiable exports.
        Gate::define('preview-student-monitoring', function (User $user): bool {
            return $user->role === 'admin' && User::whereKey($user->getKey())->where('role', 'admin')->exists();
        });
        // No approved institutional export scope/grant mechanism exists yet. No account is granted access.
        Gate::define('export-identifiable-student-reports', fn (User $user, mixed $student = null): bool => false);
    }
}
