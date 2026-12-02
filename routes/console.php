<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Support\ScheduleTrail;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
|
| Health data collection runs 3 times per day: 8:00, 14:00, and 20:00.
| Uses --deep flag to check WordPress plugin health data where available.
| Outage detection and notifications are owned by sites:check-uptime below.
|
*/

ScheduleTrail::track(Schedule::command('projects:health-check --deep')
    ->dailyAt('08:00')
    ->timezone('Europe/Berlin')
    ->withoutOverlapping(180), 'deep-health-check-08', 'deep-health-check');

ScheduleTrail::track(Schedule::command('projects:health-check --deep')
    ->dailyAt('14:00')
    ->timezone('Europe/Berlin')
    ->withoutOverlapping(180), 'deep-health-check-14', 'deep-health-check');

ScheduleTrail::track(Schedule::command('projects:health-check --deep')
    ->dailyAt('20:00')
    ->timezone('Europe/Berlin')
    ->withoutOverlapping(180), 'deep-health-check-20', 'deep-health-check');

/*
|--------------------------------------------------------------------------
| SSL Expiry Alerts
|--------------------------------------------------------------------------
|
| Checks all projects for SSL certificates expiring within 30 days and
| sends alerts. Runs daily at 09:00, after the morning health check has
| refreshed ssl_expires_at values.
|
*/

ScheduleTrail::track(Schedule::command('sites:check-ssl-expiry')
    ->dailyAt('09:00')
    ->timezone('Europe/Berlin')
    ->withoutOverlapping(120)
    ->name('ssl-expiry-check')
    ->onOneServer(), 'ssl-expiry-check');

/*
|--------------------------------------------------------------------------
| Live Uptime Monitoring
|--------------------------------------------------------------------------
|
| Checks all monitored sites at configurable intervals.
| Settings can be changed via Admin Settings panel or .env file.
|
| Detects: HTTP errors (4xx, 5xx), Redirects (3xx), Timeouts, SSL issues
|
*/

// Dynamic scheduling - checks database settings first, then falls back to config
$uptimeInterval = \App\Models\Setting::getOrConfig('uptime.interval', 'uptime.check_interval') ?? 5;
$uptimeEnabled = \App\Models\Setting::getOrConfig('uptime.enabled', 'uptime.enabled') ?? true;

if ($uptimeEnabled) {
    ScheduleTrail::track(Schedule::command('sites:check-uptime')
        ->cron("*/{$uptimeInterval} * * * *") // Every X minutes
        ->withoutOverlapping(max(1, (int) $uptimeInterval - 1))
        ->name('live-uptime-monitoring')
        ->onOneServer(), 'live-uptime-monitoring');
}

/*
|--------------------------------------------------------------------------
| Backup Tasks
|--------------------------------------------------------------------------
|
| Automatic backups are OPT-IN and disabled by default: backups must only be
| created when a human explicitly asks for one. Set BACKUP_SCHEDULE_ENABLED=true
| to register the nightly ScheduledBackupJob (frequency daily/weekly/monthly
| from config/backup.php). When disabled the task is not registered at all.
| Cleanup job runs daily to remove old backups based on retention policy.
|
| Both sit behind the backup feature master switch BACKUP_ENABLED
| (config('backup.enabled')): when the feature is off, no backup task at all
| is registered.
|
*/

if (config('backup.enabled', false) && config('backup.schedule.enabled', false)) {
    // Run scheduled backups at 3:00 AM (configurable time in config/backup.php)
    Schedule::job(new \App\Jobs\ScheduledBackupJob())
        ->daily()
        ->at(config('backup.schedule.time', '03:00'))
        ->timezone('Europe/Berlin')
        ->withoutOverlapping(180)
        ->name('scheduled-backups')
        ->onOneServer();
}

// Cleanup old backups daily at 4:00 AM (only while the backup feature is on)
if (config('backup.enabled', false)) {
    Schedule::job(new \App\Jobs\CleanupOldBackupsJob())
        ->dailyAt('04:00')
        ->timezone('Europe/Berlin')
        ->withoutOverlapping(60)
        ->name('cleanup-old-backups')
        ->onOneServer();
}

/*
|--------------------------------------------------------------------------
| Error Sync Tasks
|--------------------------------------------------------------------------
|
| Sync PHP errors from WordPress sites to the local database
|
*/

// Sync PHP errors every hour
Schedule::job(new \App\Jobs\SyncPhpErrorsJob())
    ->hourly()
    ->timezone('Europe/Berlin')
    ->withoutOverlapping(50)
    ->name('sync-php-errors')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Queue Worker
|--------------------------------------------------------------------------
|
| Queue is set to 'sync' driver on Hostinger shared hosting because
| pcntl_signal() is not available. Jobs execute immediately inline.
| No separate queue worker is needed.
|
*/

/*
|--------------------------------------------------------------------------
| Domain Expiry Checks (WHOIS)
|--------------------------------------------------------------------------
|
| Checks domain registration expiry dates via WHOIS lookup.
| Runs weekly on Mondays at 5:00 AM.
|
*/

ScheduleTrail::track(Schedule::command('projects:check-domains')
    ->weeklyOn(1, '05:00') // Monday at 5:00 AM
    ->timezone('Europe/Berlin')
    ->withoutOverlapping(180)
    ->name('domain-expiry-check')
    ->onOneServer(), 'domain-expiry-check');

/*
|--------------------------------------------------------------------------
| Security Scanning
|--------------------------------------------------------------------------
|
| Automated malware and security scanning of WordPress sites.
| Full scan runs weekly on Sundays at 3:00 AM.
|
*/

ScheduleTrail::track(Schedule::command('security:scan --notify')
    ->weeklyOn(0, '03:00') // Sunday at 3:00 AM
    ->timezone('Europe/Berlin')
    ->withoutOverlapping(720)
    ->name('security-scan-weekly')
    ->onOneServer(), 'security-scan-weekly');

/*
|--------------------------------------------------------------------------
| Todo Due Date Reminders
|--------------------------------------------------------------------------
|
| Sends reminder notifications to assigned users when their todos are
| due within the next 24 hours. Runs hourly with dedup logic.
|
*/

Schedule::command('todos:send-due-reminders')
    ->hourly()
    ->timezone('Europe/Berlin')
    ->withoutOverlapping(50)
    ->name('todo-due-reminders')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Ephemeral Secret Purge
|--------------------------------------------------------------------------
|
| Deletes expired and already-viewed ephemeral-secret tombstones once they
| are past the 7-day retention window.
|
*/

Schedule::command('ephemeral-secrets:purge')
    ->daily()
    ->onOneServer()
    ->name('ephemeral-secrets-purge');

/*
|--------------------------------------------------------------------------
| Uptime History Retention
|--------------------------------------------------------------------------
|
| Prunes uptime_checks rows older than uptime.retention_days (default 90).
| Without this the table grows by hundreds of rows per project per day.
|
*/

Schedule::command('model:prune', ['--model' => \App\Models\UptimeCheck::class])
    ->dailyAt('02:30')
    ->timezone('Europe/Berlin')
    ->onOneServer()
    ->name('uptime-checks-prune');

// Site checks around updates (MS1): kept 90 days, see UpdateCheck::prunable().
Schedule::command('model:prune', ['--model' => \App\Models\UpdateCheck::class])
    ->dailyAt('02:40')
    ->timezone('Europe/Berlin')
    ->onOneServer()
    ->name('update-checks-prune');

/*
|--------------------------------------------------------------------------
| Hardening Pause Backstop
|--------------------------------------------------------------------------
|
| Re-enables the .htaccess archive rule on sites whose "pause for download"
| has expired and that did not resume on their own. The mutex expires after
| 15 minutes instead of the 24 h default: a stuck default mutex kept
| sites:check-uptime from running for three days in August 2026.
|
*/

Schedule::command('hardening:resume-expired')
    ->everyTenMinutes()
    ->withoutOverlapping(15)
    ->runInBackground()
    ->name('hardening-resume-expired')
    ->onOneServer();
