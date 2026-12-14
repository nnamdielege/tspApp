<?php

namespace App\Providers;

use App\Models\DriverTimesheet;
use App\Models\OptimalPath;
use App\Observers\DriverTimesheetObserver;
use Illuminate\Database\Eloquent\Relations\Relation;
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
        // Not enforceMorphMap(): Sanctum's personal_access_tokens.tokenable_type
        // already stores full class names (App\Models\User).
        Relation::morphMap([
            'run' => OptimalPath::class,
        ]);

        DriverTimesheet::observe(DriverTimesheetObserver::class);
    }
}
