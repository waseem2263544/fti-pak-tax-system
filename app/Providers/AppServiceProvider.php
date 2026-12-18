<?php

namespace App\Providers;

use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Paginator::useBootstrapFive();

        // Activity log: every change to these, from any screen or from Claude.
        foreach ([
            \App\Models\Client::class, \App\Models\Service::class, \App\Models\ClientService::class,
            \App\Models\Task::class, \App\Models\Process::class, \App\Models\Proceeding::class,
            \App\Models\ProceedingHearing::class, \App\Models\FbrNotice::class, \App\Models\Comment::class,
            \App\Models\ItReturnTracker::class, \App\Models\StReturnTracker::class, \App\Models\ClientFile::class,
            \App\Models\FileNumber::class, \App\Models\LetterNumber::class, \App\Models\Post::class,
            \App\Models\IncomeWorking::class, \App\Models\WealthReconciliation::class,
            \App\Models\WhtCompany::class, \App\Models\WhtParty::class,
            \App\Models\WhtPurchase::class, \App\Models\WhtSalary::class,
        ] as $model) {
            $model::observe(\App\Observers\ActivityObserver::class);
        }

        \App\Models\Task::observe(\App\Observers\RecurringTaskObserver::class);

        // Pending approvals for the nav badge; administrators only, since
        // only they can approve. Quiet until the approvals table exists.
        \Illuminate\Support\Facades\View::composer('layouts.app', function ($view) {
            $user = auth()->user();
            if (!$user || !$user->hasRole('admin')) {
                return;
            }
            try {
                $view->with('pendingApprovals', \App\Models\Approval::pending()->count());
            } catch (\Throwable $e) {
                // Table not created yet (migrate-approvals.php not run).
            }
        });
    }
}
