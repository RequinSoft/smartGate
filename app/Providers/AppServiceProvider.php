<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Permissions;
use App\Support\Settings;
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
        Settings::applyRuntimeConfig();
        Gate::before(function (User $user, string $ability): ?bool {
            $actions = Permissions::actionsForView($ability);

            return $actions !== [] && $user->getAllPermissions()->pluck('name')->intersect($actions)->isNotEmpty() ? true : null;
        });
    }
}
