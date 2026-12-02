<?php

use App\Support\ScheduleTrail;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

/**
 * J1: the scheduler wrote nothing, so a job killed halfway left no trace.
 * Each long job now logs "started" and "finished" (with its duration) to the
 * schedule log; a "started" line without a "finished" one means it was killed.
 */
function trailEvents(): \Illuminate\Support\Collection
{
    $schedule = new Schedule;
    \Illuminate\Support\Facades\Schedule::swap($schedule);
    require base_path('routes/console.php');

    return collect($schedule->events());
}

test('the long jobs write their output to their own log file', function () {
    foreach (['live-uptime-monitoring', 'ssl-expiry-check', 'domain-expiry-check', 'security-scan-weekly'] as $name) {
        $event = trailEvents()->first(fn ($e) => $e->description === $name);
        expect($event)->not->toBeNull()
            ->and($event->output)->toBe(storage_path("logs/schedule-{$name}.log"), "{$name} output is not kept");
    }
    $deep = trailEvents()->filter(fn ($e) => str_contains((string) $e->command, 'projects:health-check --deep'));
    expect($deep)->toHaveCount(3);
    $deep->each(fn ($e) => expect($e->output)->toBe(storage_path('logs/schedule-deep-health-check.log')));
});

test('a tracked job logs started and finished with its duration', function () {
    $lines = [];
    Log::shouldReceive('channel')->with('schedule')->andReturnSelf();
    Log::shouldReceive('info')->andReturnUsing(function ($message, $context = []) use (&$lines) {
        $lines[] = [$message, $context];
    });

    $event = trailEvents()->first(fn ($e) => $e->description === 'ssl-expiry-check');
    $event->callBeforeCallbacks(app());
    $event->callAfterCallbacks(app());

    expect($lines)->toHaveCount(2)
        ->and($lines[0][0])->toBe('started ssl-expiry-check')
        ->and($lines[1][0])->toBe('finished ssl-expiry-check')
        ->and($lines[1][1])->toHaveKey('seconds')
        ->and($lines[1][1])->toHaveKey('exit_code');
});

test('the schedule log is its own daily file kept 14 days', function () {
    expect(config('logging.channels.schedule.driver'))->toBe('daily')
        ->and(config('logging.channels.schedule.path'))->toBe(storage_path('logs/schedule.log'))
        ->and(config('logging.channels.schedule.days'))->toBe(14)
        ->and(class_exists(ScheduleTrail::class))->toBeTrue();
});
