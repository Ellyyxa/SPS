<?php

namespace App\Providers;

use App\Models\SupportStaffAuthorization;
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

        // Preparation only: no support routes or grant actions are enabled.
        Gate::define('access-student-support', function (User $user): bool {
            // Query current database state, never a cached relation or session flag.
            // This also denies stale authenticated models after a role change.
            return SupportStaffAuthorization::query()
                ->where('user_id', $user->getKey())
                ->whereHas('user', fn ($query) => $query->where('role', 'admin'))
                ->whereNotNull('granted_by')
                ->where('granted_by', '<>', $user->getKey())
                ->whereHas('grantor', fn ($query) => $query->where('role', 'admin'))
                ->whereNotNull('granted_at')
                ->where('granted_at', '<=', now())
                ->whereNull('revoked_at')
                ->whereNull('revoked_by')
                ->exists();
        });
    }
}
