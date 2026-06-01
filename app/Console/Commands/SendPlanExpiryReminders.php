<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\SmtpServerSetting;
use App\Services\EmailService;
use Carbon\Carbon;

/**
 * SendPlanExpiryReminders
 *
 * Scheduled daily. Sends reminder emails to users whose plan expires in
 * exactly 5, 2, or 1 day(s) from today (based on plan_validity date).
 *
 * Registration: App\Console\Kernel → $schedule->command('plans:send-expiry-reminders')->dailyAt('09:00');
 */
class SendPlanExpiryReminders extends Command
{
    protected $signature   = 'plans:send-expiry-reminders';
    protected $description = 'Send subscription plan expiry reminder emails (5 days, 2 days, 1 day before expiry)';

    /** Days before expiry on which reminders are sent */
    private const REMINDER_DAYS = [5, 2, 1];

    public function handle(EmailService $emailService): int
    {
        $this->info('Starting plan expiry reminder job — ' . now()->toDateTimeString());
        Log::info('[PlanExpiryReminder] Job started', ['at' => now()->toDateTimeString()]);

        // Load a single global SMTP config (first row in smtp_server_settings)
        $smtpSetting = SmtpServerSetting::first();

        if (!$smtpSetting) {
            $this->warn('No SMTP configuration found in smtp_server_settings. Skipping email dispatch.');
            Log::warning('[PlanExpiryReminder] No SMTP config found — emails skipped.');
            return self::SUCCESS;
        }

        $smtpConfig = [
            'host'     => $smtpSetting->smtp_host,
            'port'     => $smtpSetting->smtp_port,
            'email'    => $smtpSetting->smtp_email,
            'username' => $smtpSetting->username,
            'pass'     => $smtpSetting->smtp_password,
            'security' => $smtpSetting->smtp_encryption,
            'from'     => $smtpSetting->smtp_email,
        ];

        $today      = Carbon::today();
        $sentCount  = 0;
        $errorCount = 0;

        foreach (self::REMINDER_DAYS as $days) {
            // Target date: plans expiring exactly $days from today (date-only comparison)
            $targetDate = $today->copy()->addDays($days);

            $users = User::with('plan')
                ->whereNotNull('plan_validity')
                ->whereNotNull('subscription_plan_id')
                ->whereDate('plan_validity', $targetDate->toDateString())
                ->get();

            $this->line("Day-{$days} reminder — {$users->count()} user(s) to notify.");
            Log::info("[PlanExpiryReminder] Day-{$days} reminder", [
                'target_date' => $targetDate->toDateString(),
                'users'       => $users->count(),
            ]);

            foreach ($users as $user) {
                try {
                    $result = $emailService->send(array_merge($smtpConfig, [
                        'to'      => $user->email,
                        'subject' => $this->buildSubject($days),
                        'html'    => $this->buildHtml($user, $days),
                    ]));

                    if ($result['success']) {
                        $sentCount++;
                        Log::info('[PlanExpiryReminder] Email sent', [
                            'user_id' => $user->id,
                            'email'   => $user->email,
                            'days'    => $days,
                        ]);
                    } else {
                        $errorCount++;
                        Log::warning('[PlanExpiryReminder] Email failed', [
                            'user_id' => $user->id,
                            'email'   => $user->email,
                            'days'    => $days,
                            'reason'  => $result['message'] ?? 'unknown',
                        ]);
                    }
                } catch (\Throwable $e) {
                    $errorCount++;
                    Log::error('[PlanExpiryReminder] Exception sending email', [
                        'user_id' => $user->id,
                        'email'   => $user->email,
                        'days'    => $days,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->info("Done — sent: {$sentCount}, errors: {$errorCount}");
        Log::info('[PlanExpiryReminder] Job completed', [
            'sent'   => $sentCount,
            'errors' => $errorCount,
        ]);

        return self::SUCCESS;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function buildSubject(int $days): string
    {
        $label = $days === 1 ? 'tomorrow' : "in {$days} days";
        return "⚠️ Your subscription plan expires {$label} — please renew";
    }

    private function buildHtml(User $user, int $days): string
    {
        $planName   = optional($user->plan)->title ?? 'your current plan';
        $expiryDate = Carbon::parse($user->plan_validity)->format('d M Y');
        $dayLabel   = $days === 1 ? '1 day' : "{$days} days";
        $urgency    = $days === 1 ? 'Tomorrow is the last day!' : '';

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
  body { font-family: Arial, sans-serif; background: #f4f4f4; margin: 0; padding: 20px; }
  .card { background: #ffffff; border-radius: 8px; padding: 32px; max-width: 560px; margin: 0 auto; box-shadow: 0 2px 8px rgba(0,0,0,0.08); }
  .header { color: #e53e3e; font-size: 22px; font-weight: bold; margin-bottom: 16px; }
  .body-text { color: #333333; font-size: 15px; line-height: 1.6; }
  .highlight { background: #fff5f5; border-left: 4px solid #e53e3e; padding: 12px 16px; margin: 20px 0; border-radius: 4px; color: #c53030; font-weight: bold; }
  .btn { display: inline-block; background: #3182ce; color: #ffffff; text-decoration: none; padding: 12px 28px; border-radius: 6px; font-size: 15px; margin-top: 24px; }
  .footer { color: #888; font-size: 12px; margin-top: 32px; border-top: 1px solid #eee; padding-top: 16px; }
</style>
</head>
<body>
<div class="card">
  <div class="header">⚠️ Subscription Expiry Reminder</div>
  <div class="body-text">
    <p>Hi <strong>{$user->name}</strong>,</p>
    <p>This is a reminder that your subscription plan <strong>{$planName}</strong> is expiring soon.</p>
    <div class="highlight">
      Your plan will expire in <strong>{$dayLabel}</strong> (on {$expiryDate}).
      {$urgency}
    </div>
    <p>To continue enjoying uninterrupted access to all features, please renew your plan before the expiry date.</p>
    <p>If you have already renewed, you can ignore this email.</p>
  </div>
  <div class="footer">
    <p>This is an automated reminder from VyaparBot. Please do not reply to this email.</p>
  </div>
</div>
</body>
</html>
HTML;
    }
}
