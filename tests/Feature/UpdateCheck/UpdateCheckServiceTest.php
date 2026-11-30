<?php

use App\Models\UpdateCheck;
use App\Models\User;
use App\Services\UpdateCheck\PageProbe;
use App\Services\UpdateCheck\UpdateCheckService;
use App\Support\UrlGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const SVC_HOME = '<html><head><title>Start</title></head><body><header><nav><a href="/">Home</a><a href="/kontakt/">Kontakt</a></nav></header>'
    . '<main>Willkommen bei uns. Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt ut labore et dolore magna aliqua. '
    . 'Ut enim ad minim veniam, quis nostrud exercitation ullamco laboris nisi ut aliquip ex ea commodo consequat. Duis aute irure dolor in reprehenderit '
    . 'in voluptate velit esse cillum dolore eu fugiat nulla pariatur. Excepteur sint occaecat cupidatat non proident.</main></body></html>';
const SVC_ERROR = '<html><head><title>WordPress › Fehler</title></head><body id="error-page">Es gab einen kritischer Fehler auf dieser Website.</body></html>';
const SVC_LOGIN = '<html><head><title>Anmelden</title></head><body><form id="loginform"><input name="log"></form></body></html>';

/**
 * A fake client site. $state['pages'][path] is a list of [status, body]; each
 * request takes the next one and the last one repeats.
 */
function fakeWordPress(array &$state): void
{
    Http::fake(function (Request $r) use (&$state) {
        $path = parse_url($r->url(), PHP_URL_PATH) ?: '/';

        if ($path === '/wp-json/lsm/v1/updates') {
            return Http::response(['success' => true, 'data' => ['plugins' => $state['pending'] ?? [], 'themes' => [], 'core' => null]]);
        }
        if (str_contains($path, '/wp-json/lsm/v1/errors/list')) {
            $state['errors_calls'] = ($state['errors_calls'] ?? 0) + 1;

            return ($state['errors'] ?? []) === false ? Http::response('nope', 500) : Http::response(['success' => true, 'data' => $state['errors'] ?? []]);
        }
        if (str_contains($path, '/wp-json/lsm/v1/activity/list')) {
            $state['activity_calls'] = ($state['activity_calls'] ?? 0) + 1;

            return Http::response(['success' => true, 'activity' => $state['activity'] ?? [], 'total' => count($state['activity'] ?? [])]);
        }
        if (isset($state['everything'])) {
            return Http::response($state['everything'][1], $state['everything'][0]);
        }
        if ($path === '/wp-login.php') {
            return Http::response(SVC_LOGIN, 200);
        }
        if ($path === '/wp-admin/') {
            return Http::response('', 302, ['Location' => 'https://client.example.com/wp-login.php?redirect_to=x']);
        }

        if (isset($state['fatal_every_page_load'])) {
            $state['errors'][0]['count']++; // some code path still crashes on every page load
        }

        $queue = &$state['pages'][$path];
        if (! is_array($queue) || $queue === []) {
            return Http::response(SVC_HOME, 200);
        }
        $next = count($queue) > 1 ? array_shift($queue) : $queue[0];

        if ($next !== 'down' && $next[0] >= 500 && isset($state['fatal_per_broken_load'])) {
            $state['errors'][0]['count']++; // like the LSM plugin logging the fatal on every broken page load
        }

        return $next === 'down' ? Http::failedConnection('cURL error 28: Operation timed out') : Http::response($next[1], $next[0]);
    });
}

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    Http::preventStrayRequests();
    UrlGuard::resolveUsing(fn () => ['93.184.216.34']);
    $this->svc = app(UpdateCheckService::class);
    $this->user = User::factory()->create(['role' => 'admin']);
    $this->p = hardeningProject();
    $this->p->forceFill(['check_pages' => ['/']])->save();
});

afterEach(function () {
    UrlGuard::resolveUsing(null);
});

test('before step stores a snapshot and picks pages when none are set', function () {
    $this->p->forceFill(['check_pages' => null])->save();
    $state = ['errors' => [['hash' => 'w1', 'type' => 'warning', 'count' => 4, 'plugin_slug' => 'yoast', 'file' => 'x']]];
    fakeWordPress($state);

    $c = $this->svc->start($this->p, $this->user, 'app', 'plugin', 'imagify');

    expect($c->status)->toBe('running')
        ->and(array_keys($c->before['pages']))->toBe(['/', '/kontakt/'])
        ->and($this->p->fresh()->check_pages)->toBe(['/', '/kontakt/'])
        ->and($c->before['complete'])->toBeTrue()
        ->and($c->before['login']['flags'])->toContain('login_form')
        ->and($c->before['admin']['status'])->toBe(302)
        ->and($c->before['php_errors'])->toHaveKey('w1')
        ->and($c->started_at)->not->toBeNull()
        ->and($c->user_id)->toBe($this->user->id)
        ->and($c->notes)->toBe([]);
});

test('the activity marker is the newest finished entry for update all', function () {
    $state = ['activity' => [
        ['action' => 'plugins_updated', 'timestamp' => '2026-11-29 10:00:00', 'context' => []],
        ['action' => 'plugins_updated', 'timestamp' => '2026-11-30 09:00:00', 'context' => []],
    ]];
    fakeWordPress($state);

    expect($this->svc->start($this->p, null, 'ai', 'plugins_all', null)->before['activity_marker'])->toBe('2026-11-30 09:00:00');
});

test('an unreachable site gives no_baseline and still returns a record', function () {
    $state = ['pages' => ['/' => ['down']]];
    fakeWordPress($state);

    $c = $this->svc->start($this->p, null, 'ai', 'plugins_all', null);

    expect($c->notes)->toContain('no_baseline')->and($c->status)->toBe('running')->and($c->before['complete'])->toBeFalse();
});

test('recordUpdateResult keeps the plugin answer summary', function () {
    $state = [];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugins_all', null);

    $this->svc->recordUpdateResult($c, ['updated' => ['imagify'], 'failed' => [], 'health_after' => 200, 'noise' => 'x'], 12.5);

    expect($c->fresh()->update_result)->toMatchArray(['answered' => true, 'seconds' => 12.5, 'updated' => ['imagify'], 'failed' => [], 'health_after' => 200])
        ->and($c->fresh()->update_result)->not->toHaveKey('noise');
});

test('after step: a page that turns into an error page is broken', function () {
    $state = ['pages' => ['/' => [[200, SVC_HOME], [500, SVC_ERROR]]]];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);

    $done = $this->svc->finish($c);

    expect($done->status)->toBe('broken')
        ->and($done->finished_at)->not->toBeNull()
        ->and(collect($done->findings)->firstWhere('target', '/')['rule'])->toBe('error_page')
        ->and($done->after['pages']['/']['status'])->toBe(500);
    Sleep::assertSleptTimes(1); // the one retry
});

test('the retry turns a one-off error into ok', function () {
    $state = ['pages' => ['/' => [[200, SVC_HOME], [500, SVC_ERROR], [200, SVC_HOME]]]];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);

    expect($this->svc->finish($c)->status)->toBe('ok');
    Sleep::assertSleptTimes(1);
});

test('a new fatal PHP error makes the result a warning', function () {
    $state = ['errors' => []];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);
    $state['errors'] = [['hash' => 'f1', 'type' => 'fatal', 'count' => 1, 'plugin_slug' => 'imagify', 'file' => '/wp-content/plugins/imagify/a.php']];

    $done = $this->svc->finish($c);

    expect($done->status)->toBe('warning')->and(collect($done->findings)->pluck('rule'))->toContain('new_fatal');
});

test('no baseline still gives a verdict from the broken rules alone', function () {
    $state = ['pages' => ['/' => ['down', [200, SVC_HOME]]]];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);

    $done = $this->svc->finish($c);

    expect($done->status)->toBe('ok')->and($done->notes)->toContain('no_baseline');
});

test('an update that did not report back waits for the activity entry', function () {
    $state = ['activity' => [['action' => 'plugins_updated', 'timestamp' => '2026-11-30 09:00:00', 'context' => []]]];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugins_all', null);

    $waiting = $this->svc->finish($c);
    expect($waiting->status)->toBe('running')->and($waiting->notes)->toContain('waiting_for_update')->and($waiting->after)->toBeNull();

    $state['activity'][] = ['action' => 'plugins_updated', 'timestamp' => '2026-11-30 09:04:10', 'context' => ['updated' => 3, 'failed' => 0]];
    $done = $this->svc->finish($c->fresh());

    expect($done->status)->toBe('ok')
        ->and($done->notes)->toContain('update_not_reported')->not->toContain('waiting_for_update')
        ->and($done->update_result['from_activity']['updated'])->toBe(3);
});

test('when the wait runs out the check runs anyway', function () {
    $state = [];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugins_all', null);
    $this->svc->recordUpdateResult($c, null, 120.0);

    expect($this->svc->finish($c)->status)->toBe('running');

    $this->travel(91)->seconds();
    $done = $this->svc->finish($c->fresh());

    expect($done->status)->toBe('ok')->and($done->notes)->toContain('update_not_reported');
});

test('single plugin updates wait a fixed 30 s without reading the activity log', function () {
    $state = [];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, null, 120.0);
    $calls = $state['activity_calls'] ?? 0;

    expect($this->svc->finish($c)->status)->toBe('running');
    $this->travel(31)->seconds();
    expect($this->svc->finish($c->fresh())->status)->toBe('ok')
        ->and($state['activity_calls'] ?? 0)->toBe($calls);
});

test('a fast empty update result does not wait', function () {
    $state = [];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugins_all', null);
    $this->svc->recordUpdateResult($c, null, 3.0);

    $done = $this->svc->finish($c);

    expect($done->status)->not->toBe('running')->and($done->notes)->toContain('update_not_reported');
});

test('a locked plugin ends the check as failed without page requests', function () {
    $state = [];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugins_all', null);
    $this->svc->recordUpdateResult($c, ['locked' => true], 1.0);
    $sent = count(Http::recorded());

    $done = $this->svc->finish($c);

    expect($done->status)->toBe('failed')
        ->and($done->reason)->toContain('already running')
        ->and(count(Http::recorded()))->toBe($sent);
});

test('blocked everywhere ends as failed with a reason', function () {
    $state = [];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 2.0);
    $state['everything'] = [403, '<html><title>Just a moment...</title><script src="/cdn-cgi/challenge-platform/x"></script></html>'];

    $done = $this->svc->finish($c);

    expect($done->status)->toBe('failed')->and($done->reason)->toContain('blocks the checker');
});

test('an exception during the check gives failed with the reason', function () {
    $this->mock(PageProbe::class, fn ($m) => $m->shouldReceive('fetch')->andThrow(new RuntimeException('boom')));
    $state = [];
    fakeWordPress($state);
    $svc = app(UpdateCheckService::class);
    $c = $svc->start($this->p, null, 'app', 'core', null);
    $svc->recordUpdateResult($c, ['version' => '7.1'], 4.0);

    $done = $svc->finish($c);

    expect($c->fresh()->notes)->toContain('no_baseline')
        ->and($done->status)->toBe('failed')
        ->and($done->reason)->toBe('Check could not run: boom');
});

test('finish on a finished record changes nothing; again reruns the after step', function () {
    $state = ['pages' => ['/' => [[200, SVC_HOME], [500, SVC_ERROR], [500, SVC_ERROR], [200, SVC_HOME]]]];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);
    expect($this->svc->finish($c)->status)->toBe('broken');

    expect($this->svc->finish($c->fresh())->status)->toBe('broken');
    expect($this->svc->finish($c->fresh(), again: true)->status)->toBe('ok');
});

test('check again only counts PHP errors that happen during the new check', function () {
    $state = ['errors' => []];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);
    $state['errors'] = [['hash' => 'f1', 'type' => 'fatal', 'count' => 1, 'plugin_slug' => 'imagify', 'file' => '/wp-content/plugins/imagify/a.php']];
    expect($this->svc->finish($c)->status)->toBe('warning');

    // visitors loaded the broken page before it was fixed: the count rose after the check
    $state['errors'][0]['count'] = 7;

    // fixed: the fatal stays in the plugin's list but doesn't happen during the new check
    expect($this->svc->finish($c->fresh(), again: true)->status)->toBe('ok');

    // still crashing: the count goes up while the check loads the pages
    $state['fatal_every_page_load'] = true;
    expect($this->svc->finish($c->fresh(), again: true)->status)->toBe('warning');
});

test('the after step reads PHP errors again after its retry, so check again is clean once fixed', function () {
    $state = ['errors' => [], 'pages' => ['/' => [[200, SVC_HOME], [500, SVC_ERROR], [500, SVC_ERROR], [200, SVC_HOME]]]];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);
    $state['errors'] = [['hash' => 'f1', 'type' => 'fatal', 'count' => 1, 'plugin_slug' => 'imagify', 'file' => '/wp-content/plugins/imagify/a.php']];
    $state['fatal_per_broken_load'] = true;

    $broken = $this->svc->finish($c);
    expect($broken->status)->toBe('broken')
        ->and($broken->after['php_errors']['f1']['count'])->toBe($state['errors'][0]['count']); // includes the retry's page load

    unset($state['fatal_per_broken_load']); // fixed
    expect($this->svc->finish($c->fresh(), again: true)->status)->toBe('ok');
});

test('an empty update answer after 60 s still waits (a gateway timeout, the plugin may still run)', function () {
    $state = [];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugins_all', null);
    $this->svc->recordUpdateResult($c, null, 60.0);

    expect($this->svc->finish($c)->notes)->toContain('waiting_for_update');
});

test('update all counts new warnings only from plugins that had an update', function () {
    $state = ['errors' => [], 'pending' => [['slug' => 'yoast', 'name' => 'Yoast SEO']]];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugins_all', null);
    $this->svc->recordUpdateResult($c, ['updated' => ['Yoast SEO'], 'failed' => []], 20.0);
    $state['errors'] = [
        ['hash' => 'w1', 'type' => 'warning', 'count' => 1, 'plugin_slug' => 'yoast', 'file' => '/wp-content/plugins/yoast/a.php'],
        ['hash' => 'w2', 'type' => 'warning', 'count' => 1, 'plugin_slug' => 'other', 'file' => '/wp-content/plugins/other/a.php'],
    ];

    $done = $this->svc->finish($c);

    expect($c->fresh()->before['updating_plugins'])->toBe(['yoast'])
        ->and(collect($done->findings)->pluck('text')->all())->toBe(['PHP errors: 1 new warning in plugin "yoast"']);
});

test('stop waiting keeps the before baseline, so fatals logged during the update count', function () {
    $state = ['errors' => []];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugins_all', null);
    $this->svc->recordUpdateResult($c, null, 120.0);
    $state['errors'] = [['hash' => 'f1', 'type' => 'fatal', 'count' => 1, 'plugin_slug' => 'imagify', 'file' => 'x']];

    $done = $this->svc->finish($c, stopWaiting: true);

    expect($done->status)->toBe('warning')->and(collect($done->findings)->pluck('rule'))->toContain('new_fatal');
});

test('PHP errors are not read when the homepage gives no answer', function () {
    $state = ['pages' => ['/' => [[200, SVC_HOME], 'down']]];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, null, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);
    $calls = $state['errors_calls'];

    $done = $this->svc->finish($c);

    expect($done->status)->toBe('broken')->and($state['errors_calls'])->toBe($calls);
});

test('around answers in time for an unreachable site: no plugin calls after the homepage times out', function () {
    $state = ['pages' => ['/' => ['down']]];
    fakeWordPress($state);

    $out = $this->svc->around($this->p, null, 'ai', 'plugin', 'imagify', fn () => null);

    expect($out['check']->status)->toBe('broken')->and($state['errors_calls'] ?? 0)->toBe(0);
});

test('around runs all three steps and returns check and result', function () {
    $state = [];
    fakeWordPress($state);

    $out = $this->svc->around($this->p, $this->user, 'ai', 'plugins_all', null, fn () => ['updated' => ['a'], 'failed' => []]);

    expect($out['check']->status)->toBe('ok')
        ->and($out['result'])->toBe(['updated' => ['a'], 'failed' => []])
        ->and($out['check']->trigger)->toBe('ai')
        ->and($out['check']->update_result['answered'])->toBeTrue();
});

test('around polls finish while the update has not reported back', function () {
    $state = [];
    fakeWordPress($state);

    $out = $this->svc->around($this->p, null, 'ai', 'plugins_all', null, function () {
        $this->travel(110)->seconds(); // the update call took 110 s and came back empty

        return null;
    });

    expect($out['result'])->toBeNull()
        ->and($out['check']->isRunning())->toBeFalse()
        ->and($out['check']->notes)->toContain('update_not_reported');
});

test('around treats an exception from the update as no result', function () {
    $state = [];
    fakeWordPress($state);

    $out = $this->svc->around($this->p, null, 'ai', 'core', null, fn () => throw new RuntimeException('plugin gone'));

    expect($out['result'])->toBeNull()->and($out['check']->update_result['answered'])->toBeFalse();
});

test('a broken check alerts the project team in the app, except the person who ran the update', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $manager = User::factory()->create(['role' => 'manager']);
    $developer = User::factory()->create(['role' => 'developer']);
    $this->p->managers()->attach($manager->id);
    $this->p->developers()->attach($developer->id);
    $state = ['pages' => ['/' => [[200, SVC_HOME], [500, SVC_ERROR]]]];
    fakeWordPress($state);

    $c = $this->svc->start($this->p, $this->user, 'app', 'plugins_all', null);
    $this->svc->recordUpdateResult($c, ['success' => true, 'updated' => ['imagify']], 5.0);
    expect($this->svc->finish($c)->status)->toBe('broken');

    \Illuminate\Support\Facades\Notification::assertSentTo([$manager, $developer], \App\Notifications\UpdateCheckBrokenNotification::class,
        function ($n, $channels, $notifiable) use ($c) {
            $data = $n->toArray($notifiable);

            return $channels === ['database']
                && $data['type'] === 'update_check_broken'
                && $data['project_id'] === $this->p->id
                && $data['check_id'] === $c->id
                && $data['url'] === "/projects/{$this->p->id}?section=plugins"
                && str_contains($data['message'], $this->p->name)
                && str_contains($data['message'], 'Update all plugins');
        });
    \Illuminate\Support\Facades\Notification::assertNotSentTo($this->user, \App\Notifications\UpdateCheckBrokenNotification::class);
});

test('an OK check alerts nobody', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $manager = User::factory()->create(['role' => 'manager']);
    $this->p->managers()->attach($manager->id);
    $state = [];
    fakeWordPress($state);

    $c = $this->svc->start($this->p, $this->user, 'app', 'plugin', 'imagify');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);
    expect($this->svc->finish($c)->status)->toBe('ok');

    \Illuminate\Support\Facades\Notification::assertNothingSent();
});

test('check again on a site that is still broken does not alert the team a second time', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $manager = User::factory()->create(['role' => 'manager']);
    $this->p->managers()->attach($manager->id);
    $state = ['pages' => ['/' => [[200, SVC_HOME], [500, SVC_ERROR]]]];
    fakeWordPress($state);

    $c = $this->svc->start($this->p, $this->user, 'app', 'theme', 'astra');
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);
    expect($this->svc->finish($c)->status)->toBe('broken');
    expect($this->svc->finish($c->fresh(), again: true)->status)->toBe('broken');

    \Illuminate\Support\Facades\Notification::assertSentToTimes($manager, \App\Notifications\UpdateCheckBrokenNotification::class, 1);
});

test('the team alert can be switched off per project', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $manager = User::factory()->create(['role' => 'manager']);
    $this->p->managers()->attach($manager->id);
    $this->p->forceFill(['notification_preferences' => ['triggers' => ['update_broken' => ['enabled' => false]]]])->save();
    $state = ['pages' => ['/' => [[200, SVC_HOME], [500, SVC_ERROR]]]];
    fakeWordPress($state);

    $c = $this->svc->start($this->p, $this->user, 'app', 'core', null);
    $this->svc->recordUpdateResult($c, ['success' => true], 5.0);
    expect($this->svc->finish($c)->status)->toBe('broken');

    \Illuminate\Support\Facades\Notification::assertNothingSent();
});

test('check again on a check that is still running acts like a normal finish and keeps waiting for the update', function () {
    $state = [];
    fakeWordPress($state);
    $c = $this->svc->start($this->p, $this->user, 'app', 'plugins_all', null); // the update has not reported back yet

    $done = $this->svc->finish($c, again: true);

    expect($done->status)->toBe('running')
        ->and($done->notes)->toContain('waiting_for_update');
});
