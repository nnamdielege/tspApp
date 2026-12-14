<?php

namespace App\Providers;

use App\Models\DriverTimesheet;
use App\Policies\DriverTimesheetPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        DriverTimesheet::class => DriverTimesheetPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        Gate::define('manageTimesheets', [DriverTimesheetPolicy::class, 'manageTimesheets']);
    }
}
