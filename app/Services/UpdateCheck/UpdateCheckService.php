<?php

namespace App\Services\UpdateCheck;

use App\Models\Project;
use App\Models\UpdateCheck;
use App\Models\User;
use App\Notifications\UpdateCheckBrokenNotification;
use App\Services\LsmService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/**
 * The site check around an update (MS1 group 1).
 *
 *  start()              before step: snapshot of the key pages, login, admin, PHP errors
 *  recordUpdateResult() the plugin's answer to the update, stored by the API itself
 *  finish()             after step: waits while the update hasn't reported back,
 *                       then snapshot, compare, one retry, verdict
 *  around()             all three in one process (AI tools, later automatic updates)
 *
 * The web app calls start / update / finish as separate short requests and calls
 * finish again every 10 s while the record says it is waiting.
 */
class UpdateCheckService
{
    public const FIRST_TIMEOUT = 15;
    public const RETRY_TIMEOUT = 45;
    public const RETRY_WAIT = 10;
    public const POLL_WAIT = 10;
    public const MAX_FINISH_CALLS = 12;

    /** Wait for the plugin's "finished" activity entry (update all, core). */
    public const ACTIVITY_WAIT = 90;
    /** Fixed wait for updates that log no "finished" entry (one plugin, a theme). */
    public const FIXED_WAIT = 30;
    /** An empty answer after this long may be a gateway timeout while the plugin keeps working; quicker ones are real failures. */
    public const SLOW_UPDATE_SECONDS = 20;
    /** Timeout for the check's own calls to the LSM plugin (errors, activity, pending updates). */
    public const PLUGIN_TIMEOUT = 10;
    /** When no update result was ever recorded: assume the update ran until started_at + this. */
    public const NO_REPORT_GRACE = 150;

    private const ACTIVITY_ACTIONS = ['plugins_all' => 'plugins_updated', 'core' => 'core_updated'];
    private const RESULT_KEYS = ['success', 'message', 'updated', 'failed', 'skipped', 'reactivated', 'locked', 'health_after', 'new_version', 'version'];
    private const ACTIVITY_KEYS = ['updated', 'failed', 'skipped', 'reactivated', 'health_after', 'version'];

    public function __construct(private readonly PageProbe $probe) {}

    public function start(Project $project, ?User $user, string $trigger, string $action, ?string $target): UpdateCheck
    {
        $check = UpdateCheck::create([
            'project_id' => $project->id,
            'user_id' => $user?->id,
            'trigger' => $trigger,
            'action' => $action,
            'target' => $target,
            'status' => UpdateCheck::STATUS_RUNNING,
            'notes' => [],
            'started_at' => now(),
        ]);

        try {
            $before = $this->snapshot($project, $action, $this->pathsFor($project), self::FIRST_TIMEOUT, true);
            $check->update([
                'before' => $before,
                'notes' => $before['complete'] ? [] : ['no_baseline'],
            ]);
        } catch (\Throwable $e) {
            report($e);
            $check->update(['before' => null, 'notes' => ['no_baseline']]);
        }

        return $check;
    }

    public function recordUpdateResult(UpdateCheck $check, ?array $result, float $seconds): void
    {
        $summary = [
            'answered' => $result !== null,
            'seconds' => round($seconds, 1),
            'recorded_at' => now()->toIso8601String(),
        ];
        foreach (self::RESULT_KEYS as $key) {
            if (is_array($result) && array_key_exists($key, $result)) {
                $summary[$key] = is_array($result[$key]) ? array_slice($result[$key], 0, 30) : $result[$key];
            }
        }

        $check->update(['update_result' => $summary]);
    }

    /**
     * @param  bool  $again        "Check again": rerun the after step on any record; PHP errors count
     *                             only when they happen during this pass
     * @param  bool  $stopWaiting  stop waiting for the update to report back and check now
     *                             (PHP errors still compared with the state before the update)
     */
    public function finish(UpdateCheck $check, bool $again = false, bool $stopWaiting = false): UpdateCheck
    {
        $check->refresh();
        if (! $again && ! $check->isRunning()) {
            return $check;
        }
        // "Check again" is for a finished check. On one still running (someone else's update,
        // seen from another browser) it must not end the check before the update is done.
        $again = $again && ! $check->isRunning();

        try {
            $result = $check->update_result;

            if (! $again && ! empty($result['locked'])) {
                return $this->close($check, UpdateCheck::STATUS_FAILED, null, [], $this->withoutNote($check->notes, 'waiting_for_update'),
                    'Another update was already running on the site; nothing was updated.');
            }

            // No answer from the update at all → note it. Only a missing result or a slow
            // empty one (a timeout: the plugin may still be working) is worth waiting for.
            $notReported = $result === null || ($result['answered'] ?? false) === false;
            $mayStillRun = $result === null || (float) ($result['seconds'] ?? 0) >= self::SLOW_UPDATE_SECONDS;

            if ($notReported && $mayStillRun && ! $again && ! $stopWaiting) {
                $finished = false;
                if (isset(self::ACTIVITY_ACTIONS[$check->action])) {
                    $entry = $this->newActivityEntry($check);
                    if ($entry !== null) {
                        $result = ($result ?? ['answered' => false]) + [];
                        $result['from_activity'] = array_intersect_key($entry['context'] ?? [], array_flip(self::ACTIVITY_KEYS));
                        $check->update_result = $result;
                        $finished = true;
                    }
                }

                if (! $finished && now()->lessThan($this->deadline($check))) {
                    $check->update(['notes' => $this->withNote($check->notes, 'waiting_for_update')]);

                    return $check;
                }
            }

            $project = $check->project;
            $paths = array_map('strval', array_keys($check->before['pages'] ?? [])) ?: $this->pathsFor($project, false);

            // "Check again" asks "does the site still crash now?": the PHP error list is read
            // right before this pass loads the pages, so only errors that happen during the
            // check count — not the ones logged while the site was broken (by the last check,
            // visitors or health checks). Pages are always compared with the state before the update.
            $phpBaseline = $again
                ? $this->phpErrors($project)
                : ($check->before['php_errors'] ?? null);

            $after = $this->snapshot($project, $check->action, $paths, self::FIRST_TIMEOUT, false);
            $findings = $this->judge($check, $after, $phpBaseline);

            $retry = UpdateCheckRules::brokenTargets($findings);
            if ($retry !== []) {
                Sleep::for(self::RETRY_WAIT)->seconds();
                $after = $this->refetch($project, $after, $retry);
                // The retry's own page loads can log errors again: read the list after them,
                // so a later "Check again" compares with what the site really had.
                if (($after['pages']['/']['status'] ?? null) !== null) {
                    $after['php_errors'] = $this->phpErrors($project);
                }
                $findings = $this->judge($check, $after, $phpBaseline);
            }

            $notes = $this->withoutNote($check->notes, 'waiting_for_update');
            if ($notReported) {
                $notes = $this->withNote($notes, 'update_not_reported');
            }

            $status = UpdateCheckRules::verdict($findings, $after);
            $reason = $status === 'failed' ? 'The site blocks the checker on every page, so nothing could be checked.' : null;

            return $this->close($check, $status, $after, $findings, $notes, $reason);
        } catch (\Throwable $e) {
            report($e);

            return $this->close($check, UpdateCheck::STATUS_FAILED, $check->after, $check->findings ?? [], $this->withoutNote($check->notes, 'waiting_for_update'),
                'Check could not run: ' . mb_substr($e->getMessage(), 0, 200));
        }
    }

    /**
     * @return array{check: UpdateCheck, result: ?array}
     */
    public function around(Project $project, ?User $user, string $trigger, string $action, ?string $target, callable $update): array
    {
        $check = $this->start($project, $user, $trigger, $action, $target);

        $t0 = now();
        try {
            $result = $update();
            $result = is_array($result) ? $result : null;
        } catch (\Throwable $e) {
            report($e);
            $result = null;
        }
        $this->recordUpdateResult($check, $result, self::secondsSince($t0));

        $check = $this->finish($check);
        for ($i = 1; $check->isRunning() && $i < self::MAX_FINISH_CALLS; $i++) {
            Sleep::for(self::POLL_WAIT)->seconds();
            $check = $this->finish($check);
        }
        if ($check->isRunning()) {
            $check = $this->finish($check, stopWaiting: true); // check what the site looks like now
        }

        return ['check' => $check, 'result' => $result];
    }

    public static function secondsSince(Carbon $t0): float
    {
        return max(0.0, (now()->getPreciseTimestamp(3) - $t0->getPreciseTimestamp(3)) / 1000);
    }

    // ---------------------------------------------------------------------

    /**
     * Key page paths: the project's saved list, or (on a before step) null = pick them now.
     *
     * @return array<int, string>|null
     */
    private function pathsFor(Project $project, bool $mayPick = true): ?array
    {
        $paths = $project->check_pages;
        if (is_array($paths) && $paths !== []) {
            return array_values(array_map('strval', $paths));
        }

        return $mayPick ? null : ['/'];
    }

    /**
     * @param  array<int, string>|null  $paths  null = pick from the homepage and save
     */
    private function snapshot(Project $project, string $action, ?array $paths, int $timeout, bool $withActivity): array
    {
        $pick = $paths === null;
        $targets = CheckTargets::for($project, $pick ? ['/'] : $paths);
        $probes = $this->probe->fetch($targets, $timeout);

        if ($pick) {
            $home = $probes['/'];
            if ($home->status !== null && $home->status >= 200 && $home->status < 300 && ($home->body ?? '') !== '') {
                $picked = PagePicker::pick($home->body, CheckTargets::baseUrl((string) $project->url));
                $project->forceFill(['check_pages' => $picked])->save();
                $extra = array_diff($picked, ['/']);
                if ($extra !== []) {
                    $more = $this->probe->fetch(array_intersect_key(CheckTargets::for($project, array_values($extra)), array_flip($extra)), $timeout);
                    $probes = array_merge(['/' => $probes['/']], $more, ['login' => $probes['login'], 'admin' => $probes['admin']]);
                }
            }
        }

        $pages = [];
        foreach ($probes as $key => $probe) {
            if ($key !== 'login' && $key !== 'admin') {
                $pages[$key] = $probe->toArray();
            }
        }

        // When the homepage gives no answer the plugin's REST API won't either:
        // don't spend more time-outs on it.
        $answered = ($probes['/'] ?? null)?->status !== null;

        $snapshot = [
            'pages' => $pages,
            'login' => $probes['login']->toArray(),
            'admin' => $probes['admin']->toArray(),
            'php_errors' => $answered ? $this->phpErrors($project) : null,
            'activity_marker' => null,
            'complete' => $answered,
        ];

        if ($withActivity && $answered && isset(self::ACTIVITY_ACTIONS[$action])) {
            $snapshot['activity_marker'] = $this->activityMarker($project, self::ACTIVITY_ACTIONS[$action]);
        }
        if ($withActivity && $answered && $action === 'plugins_all') {
            $snapshot['updating_plugins'] = $this->updatingPlugins($project);
        }

        return $snapshot;
    }

    private function phpErrors(Project $project): ?array
    {
        $lsm = LsmService::for($project);
        $errors = $lsm->isConfigured() ? $lsm->getPhpErrors([], self::PLUGIN_TIMEOUT) : null;

        return PhpErrorDiff::snapshot(is_array($errors) && array_is_list($errors) ? $errors : null);
    }

    /**
     * Slugs of the plugins with a pending update, i.e. the ones "update all" is about to update.
     *
     * @return array<int, string>|null  null when the plugin didn't answer
     */
    private function updatingPlugins(Project $project): ?array
    {
        $lsm = LsmService::for($project);
        $updates = $lsm->isConfigured() ? $lsm->getAvailableUpdates(self::PLUGIN_TIMEOUT) : null;
        if (! is_array($updates) || ! isset($updates['plugins']) || ! is_array($updates['plugins'])) {
            return null;
        }

        return array_values(array_filter(array_map(fn ($p) => is_array($p) ? ($p['slug'] ?? null) : null, $updates['plugins'])));
    }

    private function refetch(Project $project, array $after, array $targets): array
    {
        $all = CheckTargets::for($project, array_map('strval', array_keys($after['pages'])));
        $again = $this->probe->fetch(array_intersect_key($all, array_flip($targets)), self::RETRY_TIMEOUT);

        foreach ($again as $key => $probe) {
            if ($key === 'login' || $key === 'admin') {
                $after[$key] = $probe->toArray();
            } else {
                $after['pages'][$key] = $probe->toArray();
            }
        }

        return $after;
    }

    private function judge(UpdateCheck $check, array $after, ?array $phpBaseline): array
    {
        return array_merge(
            UpdateCheckRules::compare($check->before, $after),
            PhpErrorDiff::findings($phpBaseline, $after['php_errors'] ?? null, $check->action, $check->target, $check->before['updating_plugins'] ?? null)
        );
    }

    /**
     * Newest timestamp of the plugin's "finished" entries; '' when there are none,
     * null when the log couldn't be read (then no entry can be trusted as new).
     */
    private function activityMarker(Project $project, string $activity): ?string
    {
        $entries = $this->activityEntries($project, $activity);
        if ($entries === null) {
            return null;
        }

        return (string) collect($entries)->pluck('timestamp')->filter()->max();
    }

    private function newActivityEntry(UpdateCheck $check): ?array
    {
        $marker = $check->before['activity_marker'] ?? null;
        if ($marker === null) {
            return null;
        }

        $entries = $this->activityEntries($check->project, self::ACTIVITY_ACTIONS[$check->action]) ?? [];

        return collect($entries)
            ->filter(fn ($e) => isset($e['timestamp']) && strcmp((string) $e['timestamp'], $marker) > 0)
            ->sortByDesc('timestamp')
            ->first();
    }

    private function activityEntries(Project $project, string $activity): ?array
    {
        $lsm = LsmService::for($project);
        $res = $lsm->isConfigured() ? $lsm->getActivity(5, $activity, self::PLUGIN_TIMEOUT) : null;
        if (! is_array($res) || ! isset($res['activity']) || ! is_array($res['activity'])) {
            return null;
        }

        return array_values(array_filter($res['activity'], fn ($e) => is_array($e) && ($e['action'] ?? $activity) === $activity));
    }

    private function deadline(UpdateCheck $check): Carbon
    {
        $recorded = $check->update_result['recorded_at'] ?? null;
        $base = $recorded !== null
            ? Carbon::parse($recorded)
            : Carbon::parse($check->started_at)->addSeconds(self::NO_REPORT_GRACE);

        return $base->addSeconds(isset(self::ACTIVITY_ACTIONS[$check->action]) ? self::ACTIVITY_WAIT : self::FIXED_WAIT);
    }

    private function close(UpdateCheck $check, string $status, ?array $after, array $findings, array $notes, ?string $reason): UpdateCheck
    {
        $wasBroken = $check->getOriginal('status') === UpdateCheck::STATUS_BROKEN;

        $check->fill([
            'status' => $status,
            'after' => $after,
            'findings' => $findings,
            'notes' => array_values($notes),
            'reason' => $reason,
            'finished_at' => now(),
        ])->save();

        if ($status === UpdateCheck::STATUS_BROKEN && ! $wasBroken) {
            $this->alertTeam($check);
        }

        return $check;
    }

    /**
     * Tell the rest of the project team in the app; the person who ran the update sees the card.
     * An alert must never break the check itself.
     */
    private function alertTeam(UpdateCheck $check): void
    {
        try {
            $project = $check->project;
            if (($project->notification_preferences['triggers']['update_broken']['enabled'] ?? true) === false) {
                return;
            }
            $team = $project->notifiableTeamMembers()->reject(fn (User $u) => $u->id === $check->user_id);
            Notification::send($team, new UpdateCheckBrokenNotification($check));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function withNote(?array $notes, string $note): array
    {
        $notes = $notes ?? [];

        return in_array($note, $notes, true) ? $notes : [...$notes, $note];
    }

    private function withoutNote(?array $notes, string $note): array
    {
        return array_values(array_filter($notes ?? [], fn ($n) => $n !== $note));
    }
}
