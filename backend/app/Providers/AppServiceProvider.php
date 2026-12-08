<?php

namespace App\Providers;

use App\Models\CandidateProfile;
use App\Models\Education;
use App\Models\Experience;
use App\Models\Job;
use App\Models\User;
use App\Observers\CandidateProfileObserver;
use App\Observers\CandidateRelationObserver;
use App\Observers\JobObserver;
use App\Observers\UserObserver;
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
        Job::observe(JobObserver::class);
        CandidateProfile::observe(CandidateProfileObserver::class);
        Education::observe(CandidateRelationObserver::class);
        Experience::observe(CandidateRelationObserver::class);
        User::observe(UserObserver::class);
    }
}
