<?php

use App\Models\Project;
use App\Services\UpdateCheck\CheckTargets;
use App\Services\UpdateCheck\PageProbe;
use App\Support\UrlGuard;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    UrlGuard::resolveUsing(fn () => ['93.184.216.34']);
});

afterEach(function () {
    UrlGuard::resolveUsing(null);
});

test('every request busts the cache and sends no cookies', function () {
    Http::fake(['client.example.com/*' => Http::response('<html><title>Start</title></html>', 200)]);

    (new PageProbe)->fetch(['/' => 'https://client.example.com/']);

    Http::assertSent(fn ($r) => str_contains($r->url(), 'lsm_check=')
        && $r->header('Cache-Control') === ['no-cache']
        && $r->header('Pragma') === ['no-cache']
        && $r->header('Cookie') === []
        && str_contains($r->header('User-Agent')[0] ?? '', 'LSM-UpdateCheck/1.0'));
});

test('each request gets a fresh cache-busting value', function () {
    Http::fake(['client.example.com/*' => Http::response('<html></html>', 200)]);

    (new PageProbe)->fetch(['a' => 'https://client.example.com/a/', 'b' => 'https://client.example.com/b/']);

    $values = collect(Http::recorded())->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_QUERY))->unique();
    expect($values)->toHaveCount(2);
});

test('reads status, size, title and flags', function () {
    $body = '<html><head><title>Fehler</title></head><body id="error-page">Es gab einen kritischer Fehler auf dieser Website.</body></html>';
    Http::fake(['*' => Http::response($body, 500)]);

    $r = (new PageProbe)->fetch(['/' => 'https://client.example.com/'])['/'];

    expect($r->status)->toBe(500)
        ->and($r->title)->toBe('Fehler')
        ->and($r->flags)->toContain('error_page', 'critical_error')
        ->and($r->bytes)->toBe(strlen($body))
        ->and($r->finalHost)->toBe('client.example.com')
        ->and($r->body)->toBe($body);
});

test('flags maintenance, fatal text, db error, php warning, login form, challenge and cut-off html', function () {
    expect(PageProbe::flags('<html>Briefly unavailable for scheduled maintenance. Check back in a minute.</html>', 503))->toContain('maintenance');
    expect(PageProbe::flags('<b>Fatal error</b>: Uncaught Error', 500))->toContain('fatal_text', 'no_html_end');
    expect(PageProbe::flags('<b>Parse error</b>: syntax error</html>', 500))->toContain('fatal_text');
    expect(PageProbe::flags('<h1>Error establishing a database connection</h1></html>', 500))->toContain('db_error');
    expect(PageProbe::flags('<html><b>Warning</b>: Undefined array key "x" in /var/www/x.php on line 4</html>', 200))->toContain('php_warning');
    expect(PageProbe::flags('<html><form id="loginform"><input name="log"></form></html>', 200))->toContain('login_form');
    expect(PageProbe::flags('<html><title>Just a moment...</title><script src="/cdn-cgi/challenge-platform/x"></script></html>', 403))->toContain('challenge');
    expect(PageProbe::flags('<html><head><title>Attention Required! | Cloudflare</title></head></html>', 403))->toContain('challenge');
});

test('German critical error wording in every case is recognised', function () {
    expect(PageProbe::flags('<html>Es gab einen kritischen Fehler auf deiner Website.</html>', 500))->toContain('critical_error');
    expect(PageProbe::flags('<html>Auf der Website ist ein kritischer Fehler aufgetreten.</html>', 500))->toContain('critical_error');
});

test('fatal error text counts only in PHP\'s own format, not in page content', function () {
    expect(PageProbe::flags('<html><p>How to fix a Fatal error in WordPress</p></html>', 200))->not->toContain('fatal_text');
    expect(PageProbe::flags('<html><b>Fatal error</b>:  Uncaught Error: x in /a.php:3</html>', 200))->toContain('fatal_text');
    expect(PageProbe::flags('PHP Fatal error: Uncaught Error', 500))->toContain('fatal_text');
});

test('a Wordfence rate-limit page is a block, not an error', function () {
    $wf = '<html><head><title>Your access to this site has been limited by the site owner</title></head><body>Wordfence</body></html>';

    expect(PageProbe::flags($wf, 503))->toContain('challenge');
});

test('normal pages get no flags and a login form needs a 200', function () {
    expect(PageProbe::flags('<html><head><title>Start</title></head><body>Willkommen</body></html>', 200))->toBe([]);
    expect(PageProbe::flags('<html><form id="loginform"></form></html>', 500))->not->toContain('login_form');
    expect(PageProbe::flags('<html>Warning: be careful with the stove</html>', 200))->not->toContain('php_warning');
});

test('title is read from the first title tag', function () {
    expect(PageProbe::title('<html><head><title>  Über uns – Firma  </title></head></html>'))->toBe('Über uns – Firma');
    expect(PageProbe::title('<html><body>no title</body></html>'))->toBeNull();
});

test('follows at most 3 redirects', function () {
    Http::fake([
        'client.example.com/a*' => Http::response('', 301, ['Location' => '/b']),
        'client.example.com/b*' => Http::response('', 301, ['Location' => '/c']),
        'client.example.com/c*' => Http::response('', 301, ['Location' => '/d']),
        'client.example.com/d*' => Http::response('', 301, ['Location' => '/e']),
    ]);

    $r = (new PageProbe)->fetch(['x' => 'https://client.example.com/a'])['x'];

    expect($r->status)->toBe(301);
    Http::assertSentCount(4);
});

test('a followed redirect lands on the final page and keeps the first location', function () {
    Http::fake([
        'http://client.example.com/*' => Http::response('', 301, ['Location' => 'https://www.client.example.com/']),
        'https://www.client.example.com/*' => Http::response('<html><title>Home</title></html>', 200),
    ]);

    $r = (new PageProbe)->fetch(['/' => 'http://client.example.com/'])['/'];

    expect($r->status)->toBe(200)
        ->and($r->finalHost)->toBe('www.client.example.com')
        ->and($r->location)->toBe('https://www.client.example.com/')
        ->and($r->title)->toBe('Home');
});

test('a redirect to an internal address is not followed', function () {
    UrlGuard::resolveUsing(fn ($h) => $h === 'client.example.com' ? ['93.184.216.34'] : ['10.0.0.9']);
    Http::fake(['client.example.com/*' => Http::response('', 302, ['Location' => 'http://intranet.local/'])]);

    $r = (new PageProbe)->fetch(['/' => 'https://client.example.com/'])['/'];

    expect($r->status)->toBeNull()->and($r->error)->toBe('blocked_address');
    Http::assertSentCount(1);
});

test('a blocked first address is never requested', function () {
    UrlGuard::resolveUsing(fn () => ['127.0.0.1']);
    Http::fake();

    $r = (new PageProbe)->fetch(['/' => 'https://client.example.com/'])['/'];

    expect($r->error)->toBe('blocked_address');
    Http::assertNothingSent();
});

test('private addresses are allowed only with the local testing switch', function () {
    config(['services.update_check.allow_private' => true]);
    UrlGuard::resolveUsing(fn () => ['127.0.0.1']);
    Http::fake(['*' => Http::response('<html></html>', 200)]);

    expect((new PageProbe)->fetch(['/' => 'http://127.0.0.1:8899/'])['/']->status)->toBe(200);
});

test('admin is not followed and keeps its redirect target', function () {
    Http::fake(['client.example.com/wp-admin/*' => Http::response('', 302, ['Location' => 'https://client.example.com/wp-login.php?redirect_to=x'])]);

    $r = (new PageProbe)->fetch(['admin' => 'https://client.example.com/wp-admin/'])['admin'];

    expect($r->status)->toBe(302)->and($r->location)->toContain('/wp-login.php');
    Http::assertSentCount(1);
});

test('a timeout gives no status and an error', function () {
    Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out')]);

    $r = (new PageProbe)->fetch(['/' => 'https://client.example.com/'])['/'];

    expect($r->status)->toBeNull()->and($r->error)->toContain('timed out');
});

test('results keep the order and keys of the input', function () {
    Http::fake(['*' => Http::response('<html></html>', 200)]);

    $out = (new PageProbe)->fetch(['/' => 'https://client.example.com/', 'login' => 'https://client.example.com/wp-login.php', 'admin' => 'https://client.example.com/wp-admin/']);

    expect(array_keys($out))->toBe(['/', 'login', 'admin']);
});

test('toArray drops the body and uses snake_case keys, fromArray restores it', function () {
    Http::fake(['*' => Http::response('<html><title>T</title></html>', 200)]);
    $r = (new PageProbe)->fetch(['/' => 'https://client.example.com/'])['/'];

    $a = $r->toArray();
    expect(array_keys($a))->toBe(['status', 'bytes', 'title', 'flags', 'ms', 'final_host', 'location', 'error'])
        ->and(\App\Services\UpdateCheck\ProbeResult::fromArray($a)->toArray())->toBe($a);
});

test('base url keeps subdirectories and drops files, queries and trailing slashes', function () {
    expect(CheckTargets::baseUrl('https://dia-software.de/wp-login.php'))->toBe('https://dia-software.de');
    expect(CheckTargets::baseUrl('https://x.de/blog/'))->toBe('https://x.de/blog');
    expect(CheckTargets::baseUrl('https://x.de/?p=1'))->toBe('https://x.de');
    expect(CheckTargets::baseUrl(' https://x.de:8443/ '))->toBe('https://x.de:8443');
});

test('targets are the pages plus login and admin', function () {
    $p = Project::factory()->create(['url' => 'https://x.de/']);

    expect(CheckTargets::for($p, ['/', '/kontakt/']))->toBe([
        '/' => 'https://x.de/',
        '/kontakt/' => 'https://x.de/kontakt/',
        'login' => 'https://x.de/wp-login.php',
        'admin' => 'https://x.de/wp-admin/',
    ]);
});
