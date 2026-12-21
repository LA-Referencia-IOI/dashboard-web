<?php

namespace App\Providers;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->registerPolicies();

        // Profile IDs are persisted values, not an ordered privilege scale.
        Gate::define('view-dashboard', function (User $user) {
            return $user->profile === UserType::Instituition || isset(UserType::choices()[$user->profile]);
        });
        Gate::define('operate-dashboard', function (User $user) {
            return in_array($user->profile, [UserType::Operator, UserType::Administrator], true);
        });
        Gate::define('administer-dashboard', function (User $user) {
            return $user->profile === UserType::Administrator;
        });
    }
}
