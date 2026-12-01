<?php

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

/**
 * J2: a job that dies keeps its withoutOverlapping lock until the lock expires.
 * With Laravel's 1440-minute default, one killed run of the uptime check (every
 * 30 minutes) blocked it for a whole day, every day since 24 Sep 2026.
 */
function scheduledEvents(): array
{
    // routes/console.php registers tasks at boot; re-evaluate it against a fresh Schedule.
    $schedule = new Schedule;
    \Illuminate\Support\Facades\Schedule::swap($schedule);
    require base_path('routes/console.php');

    return $schedule->events();
}

/** Shortest gap in minutes between two runs of a cron expression, over the next week. */
function shortestGapMinutes(string $expression, string $timezone): int
{
    $cron = new CronExpression($expression);
    $at = Carbon::parse('2026-12-07 00:00', $timezone); // a Monday
    $prev = Carbon::instance($cron->getNextRunDate($at, 0, true, $timezone));
    $gap = PHP_INT_MAX;
    for ($i = 0; $i < 400; $i++) {
        $next = Carbon::instance($cron->getNextRunDate($prev, 1, false, $timezone));
        $gap = min($gap, (int) $prev->diffInMinutes($next));
        $prev = $next;
        if ($next->greaterThan($at->copy()->addWeeks(2))) {
            break;
        }
    }

    return $gap;
}

test('a dead lock blocks at most one following run of a job', function () {
    foreach (scheduledEvents() as $event) {
        if (! $event->withoutOverlapping) {
            continue;
        }
        $name = $event->description ?: $event->command;
        $gap = shortestGapMinutes($event->expression, $event->timezone ?? config('app.timezone'));

        expect($event->expiresAt)
            ->toBeLessThan(1440, "{$name} keeps the 24-hour default lock")
            ->toBeLessThan(2 * $gap, "{$name}: a dead lock ({$event->expiresAt} min) blocks more than one following run (every {$gap} min)");
    }
});

test('the frequent checks keep a lock short enough to run again after a crash', function () {
    $events = collect(scheduledEvents());
    $uptime = $events->first(fn ($e) => $e->description === 'live-uptime-monitoring');

    expect($uptime)->not->toBeNull()
        ->and($uptime->expiresAt)->toBeLessThanOrEqual(30);
});

test('the long checks run inside the cron run, not as background processes', function () {
    // J1 (1 Dec 2026): on the Hostinger server every runInBackground() job longer than a few
    // seconds died silently right after schedule:run exited, before saving anything, and kept
    // its lock. Jobs that run inside schedule:run were not affected.
    $long = collect(scheduledEvents())->filter(fn ($e) => preg_match(
        '/projects:health-check|sites:check-ssl-expiry|sites:check-uptime|projects:check-domains|security:scan/',
        (string) $e->command
    ));

    expect($long)->toHaveCount(7);
    $long->each(fn ($e) => expect($e->runInBackground)->toBeFalse("{$e->command} still runs in the background"));
});
