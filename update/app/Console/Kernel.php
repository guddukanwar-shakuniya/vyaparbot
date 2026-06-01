<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Jobs\UpdateCampaignStatistics;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Existing: Update campaign statistics every 5 minutes
        $schedule->job(new UpdateCampaignStatistics)->everyFiveMinutes();

        // NEW: Send plan expiry reminder emails daily at 9:00 AM server time.
        // Notifies users whose plan expires in 5, 2, or 1 day(s).
        $schedule->command('plans:send-expiry-reminders')
            ->dailyAt('09:00')
            ->withoutOverlapping()       // prevent duplicate runs
            ->runInBackground()          // non-blocking
            ->appendOutputTo(storage_path('logs/plan-expiry-reminders.log'));
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
