<?php

use App\Services\UpdateCheck\UpdateCheckRules;

function probe(array $o = []): array
{
    return array_merge([
        'status' => 200, 'bytes' => 20000, 'title' => 'Start', 'flags' => [], 'ms' => 900,
        'final_host' => 'x.de', 'location' => null, 'error' => null,
    ], $o);
}

function snap(array $pages, ?array $login = null, ?array $admin = null): array
{
    return [
        'pages' => $pages,
        'login' => $login ?? probe(['flags' => ['login_form'], 'bytes' => 5000, 'title' => 'Log In']),
        'admin' => $admin ?? probe(['status' => 302, 'bytes' => 0, 'title' => null, 'location' => 'https://x.de/wp-login.php']),
        'php_errors' => null,
        'activity_marker' => null,
        'complete' => true,
    ];
}

/** Rule names for a homepage that is a normal page before and $after after. */
function rules(array $after): array
{
    return array_column(UpdateCheckRules::compare(snap(['/' => probe()]), snap(['/' => probe($after)])), 'rule');
}

test('the German critical-error page after a normal page is broken', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()]), snap(['/' => probe(['status' => 500, 'flags' => ['error_page', 'critical_error']])]));

    expect($f)->toContain(['target' => '/', 'level' => 'broken', 'rule' => 'error_page',
        'text' => 'Homepage: WordPress error page (was a normal page before the update)']);
});

test('a page gets one broken finding, the most specific rule', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()]), snap(['/' => probe(['status' => 500, 'flags' => ['error_page', 'critical_error', 'no_html_end']])]));

    expect(collect($f)->where('target', '/')->where('level', 'broken')->pluck('rule')->all())->toBe(['error_page']);
});

test('each broken rule on its own', function () {
    expect(rules(['status' => null, 'error' => 'timed out', 'bytes' => 0]))->toContain('no_answer');
    expect(rules(['status' => 502]))->toContain('server_error');
    expect(rules(['flags' => ['critical_error']]))->toContain('critical_error');
    expect(rules(['flags' => ['fatal_text']]))->toContain('fatal_text');
    expect(rules(['status' => 500, 'flags' => ['db_error']]))->toContain('db_error');
    expect(rules(['flags' => ['maintenance'], 'status' => 503]))->toContain('maintenance');
});

test('empty and cut-off pages are broken', function () {
    expect(rules(['bytes' => 300]))->toContain('too_small');
    expect(rules(['bytes' => 5000]))->toContain('shrank');            // 5 000 < 30 % of 20 000
    expect(rules(['flags' => ['no_html_end']]))->toContain('cut_off');
});

test('a redirect loop after the update is broken, the same redirect before and after is not', function () {
    expect(rules(['status' => 301, 'bytes' => 0, 'title' => null]))->toContain('redirect_loop');

    $loop = probe(['status' => 302, 'bytes' => 0, 'title' => null]);
    expect(UpdateCheckRules::compare(snap(['/' => $loop]), snap(['/' => $loop])))->toBe([]);
    expect(collect(UpdateCheckRules::compare(null, snap(['/' => $loop])))->pluck('rule')->all())->toBe(['redirect_loop']);
});

test('a page that was already tiny before is not broken for being tiny', function () {
    $tiny = probe(['bytes' => 300]);

    expect(UpdateCheckRules::compare(snap(['/' => $tiny]), snap(['/' => $tiny])))->toBe([]);
    expect(collect(UpdateCheckRules::compare(null, snap(['/' => $tiny])))->pluck('rule')->all())->toBe(['too_small']);
});

test('a page that was 2xx and is now 404 is broken', fn () => expect(rules(['status' => 404]))->toContain('now_4xx'));

test('a hidden login that stays 404 is fine', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()], probe(['status' => 404])), snap(['/' => probe()], probe(['status' => 404])));

    expect(collect($f)->where('target', 'login')->all())->toBe([]);
});

test('a login form that becomes an error page is broken', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()], probe(['flags' => ['login_form']])),
        snap(['/' => probe()], probe(['status' => 500, 'flags' => ['error_page']])));

    expect(collect($f)->firstWhere('target', 'login'))->toMatchArray(['level' => 'broken', 'rule' => 'login_broken']);
});

test('a login form that becomes a 404 is not broken', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()], probe(['flags' => ['login_form']])), snap(['/' => probe()], probe(['status' => 404])));

    expect(collect($f)->where('target', 'login')->where('level', 'broken')->all())->toBe([]);
});

test('admin redirect that becomes 500 is broken', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()], admin: probe(['status' => 302])), snap(['/' => probe()], admin: probe(['status' => 500])));

    expect(collect($f)->firstWhere('target', 'admin'))->toMatchArray(['level' => 'broken', 'rule' => 'admin_broken']);
});

test('an error both before and after is known, and caps the verdict at warning', function () {
    $bad = probe(['status' => 500, 'flags' => ['error_page']]);
    $after = snap(['/' => probe(), '/shop/' => $bad]);
    $f = UpdateCheckRules::compare(snap(['/' => probe(), '/shop/' => $bad]), $after);

    expect(collect($f)->where('target', '/shop/')->pluck('level')->all())->toBe(['known'])
        ->and(UpdateCheckRules::verdict($f, $after))->toBe('warning');
});

test('429, 403 and challenge pages after the update are blocked, never broken', function () {
    foreach ([['status' => 429], ['status' => 403], ['status' => 403, 'flags' => ['challenge']], ['status' => 401]] as $o) {
        $f = UpdateCheckRules::compare(snap(['/' => probe()], probe(['flags' => ['login_form']])), snap(['/' => probe()], probe($o)));

        expect(collect($f)->where('target', 'login')->pluck('level')->all())->toBe(['blocked']);
    }
    expect(rules(['status' => 429]))->toBe(['blocked']);
});

test('blocked everywhere is failed', function () {
    $b = probe(['status' => 403, 'flags' => ['challenge']]);
    $after = snap(['/' => $b], $b);

    expect(UpdateCheckRules::verdict(UpdateCheckRules::compare(snap(['/' => $b], $b), $after), $after))->toBe('failed');
});

test('some blocked pages alone keep the verdict ok', function () {
    $after = snap(['/' => probe(), '/shop/' => probe(['status' => 403])]);

    expect(UpdateCheckRules::verdict(UpdateCheckRules::compare(snap(['/' => probe(), '/shop/' => probe()]), $after), $after))->toBe('ok');
});

test('www and https redirects present before and after give no finding', function () {
    $w = probe(['final_host' => 'www.x.de']);

    expect(UpdateCheckRules::compare(snap(['/' => $w]), snap(['/' => $w])))->toBe([]);
    expect(rules(['final_host' => 'www.x.de']))->not->toContain('other_host');   // x.de → www.x.de is the same host
    expect(rules(['final_host' => 'parking.example.net']))->toContain('other_host');
});

test('oddities that were the same before and after give no finding', function () {
    $odd = probe(['flags' => ['no_html_end', 'php_warning']]);

    expect(UpdateCheckRules::compare(snap(['/' => $odd]), snap(['/' => $odd])))->toBe([]);
});

test('warnings: title, size, php warning text, slow', function () {
    expect(rules(['title' => 'Other']))->toContain('title_changed');
    expect(rules(['bytes' => 32000]))->toContain('size_changed');
    expect(rules(['flags' => ['php_warning']]))->toContain('php_warning_text');
    expect(rules(['ms' => 9000]))->toContain('slow');
    expect(rules(['ms' => 2500]))->not->toContain('slow');
});

test('without a baseline only the broken rules run', function () {
    $f = UpdateCheckRules::compare(null, snap(['/' => probe(['title' => 'New', 'status' => 500])]));

    expect(collect($f)->pluck('rule')->all())->toContain('server_error')->not->toContain('title_changed');
});

test('an incomplete baseline counts as no baseline', function () {
    $before = snap(['/' => probe(['status' => null, 'error' => 'timed out'])]);
    $before['complete'] = false;

    expect(UpdateCheckRules::compare($before, snap(['/' => probe()])))->toBe([]);
});

test('the verdict is ok without findings and broken with one broken finding', function () {
    expect(UpdateCheckRules::verdict([], snap(['/' => probe()])))->toBe('ok');
    expect(UpdateCheckRules::verdict([['target' => '/', 'level' => 'broken', 'rule' => 'x', 'text' => 'x']], snap(['/' => probe()])))->toBe('broken');
    expect(UpdateCheckRules::verdict([['target' => '/', 'level' => 'warning', 'rule' => 'x', 'text' => 'x']], snap(['/' => probe()])))->toBe('warning');
});

test('broken targets and labels', function () {
    $f = [
        ['target' => '/', 'level' => 'broken', 'rule' => 'a', 'text' => ''],
        ['target' => '/', 'level' => 'warning', 'rule' => 'b', 'text' => ''],
        ['target' => 'login', 'level' => 'broken', 'rule' => 'c', 'text' => ''],
        ['target' => '/team/', 'level' => 'warning', 'rule' => 'd', 'text' => ''],
    ];

    expect(UpdateCheckRules::brokenTargets($f))->toBe(['/', 'login'])
        ->and(UpdateCheckRules::label('/'))->toBe('Homepage')
        ->and(UpdateCheckRules::label('login'))->toBe('Login page')
        ->and(UpdateCheckRules::label('admin'))->toBe('Admin area')
        ->and(UpdateCheckRules::label('php_errors'))->toBe('PHP errors')
        ->and(UpdateCheckRules::label('/kontakt/'))->toBe('/kontakt/');
});
