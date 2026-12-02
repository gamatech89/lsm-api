<?php

namespace App\Support;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A trail for scheduled jobs (J1): "started" and "finished" lines in the
 * schedule log, and the job's own output (including PHP fatals) in a file.
 * A "started" line without a "finished" one means the job was killed.
 *
 * With runInBackground() the before callback runs in schedule:run and the
 * after callback in schedule:finish (another process), so the start time is
 * kept in the cache in between.
 */
final class ScheduleTrail
{
    public static function track(Event $event, string $name, ?string $outputName = null): Event
    {
        return $event
            ->sendOutputTo(storage_path('logs/schedule-' . ($outputName ?? $name) . '.log'))
            ->before(function () use ($name) {
                Cache::put(self::key($name), microtime(true), now()->addDay());
                Log::channel('schedule')->info("started {$name}"); // no getmypid(): disabled on the Hostinger server
            })
            ->after(function () use ($event, $name) {
                $startedAt = Cache::pull(self::key($name));
                Log::channel('schedule')->info("finished {$name}", [
                    'seconds' => is_numeric($startedAt) ? round(microtime(true) - (float) $startedAt, 1) : null,
                    'exit_code' => $event->exitCode,
                ]);
            });
    }

    private static function key(string $name): string
    {
        return "schedule-trail:{$name}";
    }
}
