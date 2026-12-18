<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Run FBR notice fetching every hour
        $schedule->command('app:fetch-fbr-notices')
            ->hourly()
            ->withoutOverlapping()
            ->onFailure(function () {
                \Log::error('FBR notice fetching failed');
            });

        // Run service deadline reminders every hour
        $schedule->command('app:process-reminders')
            ->hourly()
            ->withoutOverlapping()
            ->onFailure(function () {
                \Log::error('Reminder processing failed');
            });

        // Run scheduled task rules every hour (command checks which rules are due)
        $schedule->command('app:run-scheduled-tasks')
            ->hourly()
            ->withoutOverlapping()
            ->onFailure(function () {
                \Log::error('Scheduled tasks execution failed');
            });

        // Record CPRs for paid PSIDs (FBR lookup; unpaid PSIDs are retried next hour)
        $schedule->command('wht:fetch-cprs')
            ->hourly()
            ->withoutOverlapping()
            ->onFailure(function () {
                \Log::error('WHT CPR fetch failed');
            });

        // Weekly ATL check of all active clients, Mondays 9 am Karachi time
        $schedule->command('clients:check-atl')
            ->weeklyOn(1, '9:00')
            ->withoutOverlapping()
            ->onFailure(function () {
                \Log::error('Weekly ATL check failed');
            });
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
