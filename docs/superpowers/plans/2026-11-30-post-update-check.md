# Check After Every Update (MS1 group 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** After every plugin, theme or core update started from the LSM app or the AI tools, LSM loads the site from outside, before and after the update, and stores a verdict: `ok`, `warning`, `broken` or `failed`.

**Architecture:** A new `App\Services\UpdateCheck` namespace in lsm-api:
- `PageProbe` fetches pages from outside, past the cache, with an SSRF guard on every hop.
- Pure rule classes compare before and after into findings and a verdict.
- `UpdateCheckService` runs before, update and after, and stores an `update_checks` record.

The web app runs the steps as three short requests and polls `finish` while the check waits for a slow update. The MCP tools use `around()` in one process. lsm-web gets a shared result card, a history, and a check-pages editor.

**Tech Stack:** Laravel 12, Pest 4, laravel/mcp 0.5, MySQL in production with SQLite in-memory in tests, React with TanStack Query and Ant Design (lsm-web), `@lsm/types` package.

**Spec:** `docs/superpowers/specs/2026-11-30-post-update-check-design.md` (same repo). Read it before any task.

## Setup (before Task 1)

- **API:**
  - Create worktree `/Users/bmarkovic/Documents/Projects/lsm-api-ms1` on new branch `feature/ms1-update-check`, based on `fix/w11-plugin-version`. That branch must be committed first; this needs the user's OK. W11 and MS1 both touch `ProjectResource` and `Project`, so basing on it avoids a conflict.
  - Copy this plan and the spec into the new worktree.
  - Run `composer install` in the worktree. Don't symlink `vendor`: a symlinked vendor autoloads `App\` from the main repo.
- **Web:** before Task 11, commit U5 on lsm-web `fix/w11-plugin-version-u5` (user OK), then branch `feature/ms1-update-check` from it.
- **Commands:**
  - API test: `php -d memory_limit=2G vendor/bin/pest <file>`. Full suite: `php -d memory_limit=2G vendor/bin/pest`. The baseline is 548 passed and 2 skipped on W11.
  - Web: `npm run typecheck && npm run lint && npm run build`. After editing `packages/types`, first run `cd packages/types && npm run build`.

## Global Constraints

- Every probe request:
  - adds `?lsm_check=<random>`;
  - sends `Cache-Control: no-cache` and `Pragma: no-cache`;
  - uses a 15 s timeout, follows at most 3 redirects, and sends no cookies.
- The retry runs after 10 s, with a 45 s timeout, only on targets that had a `broken` finding.
- Key pages: at most 6 paths, always including `/`. Fixed extras are `/wp-login.php` and logged-out `/wp-admin/`.
- Statuses: `running`, `ok`, `warning`, `broken`, `failed`. Triggers: `app`, `ai`, `auto`. Actions: `plugins_all`, `plugin`, `theme`, `core`.
- Finding levels: `broken`, `warning`, `known`, `blocked`. Only `broken` makes the verdict `broken`. `known` caps the verdict at `warning`. `blocked` never counts, except that all pages plus the login being `blocked` gives `failed`.
- "Blocked" means a 401, 403 or 429 answer, or a challenge page, before or after. Blocked is never `broken`.
- Waiting for an update that didn't report back:
  - `plugins_all` and `core`: look for a new `plugins_updated` / `core_updated` activity entry, every 10 s for up to 90 s;
  - `plugin` and `theme`: a fixed 30 s;
  - then check anyway, with the note `update_not_reported`.
- Records are pruned after 90 days by `model:prune`.
- No SSO login to client sites. No plugin release is needed.
- Finding texts are short English, for example `Homepage: WordPress error page (was a normal page before the update)`.

## Calls made in this plan (not in the spec)

- **The after step's wait is split across requests.** `finish()` returns the record still `running` with the note `waiting_for_update` while the wait budget isn't used up. The web app calls `finish` again every 10 s, and `around()` loops the same way. This keeps every web request well under 130 s.
- **Fast failures skip the wait.** An update call that comes back empty in under 100 s is a real failure, not a timeout, so the after step runs at once. It still gets the note `update_not_reported`.
- **A locked plugin ends the check.** If the plugin answers `locked` (another update is running), the check ends `failed` with the reason "another update was already running on the site; nothing was updated" and no after step.
- **Blocked targets are stored as findings** with level `blocked`, so the card can say "could not check this page".
- **PHP warnings are matched to the updated code.** A new warning counts for a `plugin` update when its `plugin_slug` equals the target, or its `file` contains `/plugins/<target>/`. For a `theme` update, its `file` contains `/themes/<target>/`. For `plugins_all`, any non-empty `plugin_slug` counts. For `core`, warnings never count. Fatal errors always count when new or when their count went up.
- **Local testing switch:** `UPDATE_CHECK_ALLOW_PRIVATE=true` (config `services.update_check.allow_private`, default false) lets `PageProbe` reach `127.0.0.1` for the local WordPress smoke test.

## Review Focus

1. **The project URL isn't a clean root.** It may end in `/wp-login.php` (dia-software.de in production), have a subdirectory (`https://x.de/blog`), or a trailing slash. The probe should use the site root, keep the subdirectory, and drop the file. Test in Task 3 (`CheckTargets::baseUrl`).
2. **www and https redirects that exist both before and after give no finding.** A redirect from `example.de` to `www.example.de` counts as the same host. A redirect to a different host that appears only after the update is `broken`. Test in Task 4.
3. **The check's own requests trip a rate limit.** The login is 200 before and 429 after. That is `blocked`, not `broken`. Test in Task 4.
4. **Another update is already running.** The plugin answers `{"locked": true}`. The check ends `failed` with the "already running" reason and no page requests. Test in Task 7.
5. **A check id from another project, or a finished check, is sent to an update endpoint.** Answer 422, and leave the other record unchanged. Test in Task 9.

---

### Task 1: Shared SSRF guard

**Files:**
- Create: `app/Support/UrlGuard.php`
- Modify: `app/Http/Controllers/Api/V1/SiteReviewProxyController.php`. Remove the private `isBlockedUrl()` (lines 32–70) and call the guard instead.
- Test: `tests/Unit/UrlGuardTest.php`. The existing `tests/Feature/SiteReviewProxySsrfTest.php` must stay green.

**Interfaces:**
- Produces:
  - `UrlGuard::isBlocked(string $url): bool`. The rules are those of the old `isBlockedUrl`: http/https only, resolves all A records, fails closed, blocks private and reserved ranges.
  - `UrlGuard::resolveUsing(?callable $resolver): void`. This is a test seam: `fn(string $host): array` returns IPs; `null` restores `gethostbynamel`.

- [ ] **Step 1: Write the failing tests**

```php
test('blocks private, loopback, metadata and non-http urls', function () {
    foreach (['http://127.0.0.1/', 'http://10.0.0.5/', 'http://169.254.169.254/', 'file:///etc/passwd', 'ftp://1.1.1.1/'] as $u) {
        expect(UrlGuard::isBlocked($u))->toBeTrue($u);
    }
});
test('uses the injected resolver for host names', function () {
    UrlGuard::resolveUsing(fn ($h) => $h === 'client.example.com' ? ['93.184.216.34'] : ['10.0.0.1']);
    expect(UrlGuard::isBlocked('https://client.example.com/'))->toBeFalse();
    expect(UrlGuard::isBlocked('https://intranet.example.com/'))->toBeTrue();
    UrlGuard::resolveUsing(null);
});
test('fails closed when the host does not resolve', function () {
    UrlGuard::resolveUsing(fn () => []);
    expect(UrlGuard::isBlocked('https://nowhere.example/'))->toBeTrue();
    UrlGuard::resolveUsing(null);
});
```

- [ ] **Step 2:** Run `php -d memory_limit=2G vendor/bin/pest tests/Unit/UrlGuardTest.php`. Expect it to fail with "Class App\Support\UrlGuard not found".
- [ ] **Step 3:** Implement `UrlGuard`. Move the body of the old controller method into it and swap `gethostbynamel` for the resolver. Make the controller call `UrlGuard::isBlocked()`.
- [ ] **Step 4:** Run `UrlGuardTest` and `SiteReviewProxySsrfTest`. Expect both to pass.
- [ ] **Step 5:** Commit: `refactor: share the SSRF url guard (UrlGuard) for the update check`.

### Task 2: Storage — `update_checks` table, `check_pages`, model, pruning

**Files:**
- Create: `database/migrations/2026_11_30_130000_create_update_checks_table.php`
- Create: `database/migrations/2026_11_30_130100_add_check_pages_to_projects.php`
- Create: `app/Models/UpdateCheck.php`
- Modify: `app/Models/Project.php`. Add the cast `'check_pages' => 'array'` and `updateChecks(): HasMany`. Do not add `check_pages` to `$fillable`: only Task 8's endpoint and the service write it.
- Modify: `routes/console.php`. Add a `model:prune` schedule for `UpdateCheck`, `dailyAt('02:40')`, named `update-checks-prune`, next to `uptime-checks-prune`.
- Test: `tests/Feature/UpdateCheck/UpdateCheckModelTest.php`

**Interfaces:**
- **Table `update_checks`:**
  - `id`;
  - `project_id` (foreign key, cascade on delete) and `user_id` (nullable foreign key, null on delete);
  - `trigger` string(10), `action` string(20), `target` string(191) nullable;
  - `status` string(10), default `running`;
  - json nullable: `before`, `after`, `findings`, `update_result`, `notes`;
  - `reason` string(255) nullable;
  - `started_at` and `finished_at` timestamps, both nullable;
  - `timestamps()`;
  - index on `[project_id, created_at]`.
- **Model `UpdateCheck`:**
  - constants `STATUS_RUNNING|OK|WARNING|BROKEN|FAILED`;
  - casts: the json columns as `array`, `started_at` and `finished_at` as `datetime`;
  - `project(): BelongsTo`, `user(): BelongsTo`;
  - `isRunning(): bool`;
  - `MassPrunable::prunable()`: `created_at` older than 90 days.
- **Column `projects.check_pages`:** json, nullable.

- [ ] **Step 1: Write the failing tests**

```php
test('an update check stores json columns as arrays', function () {
    $c = UpdateCheck::create(['project_id' => Project::factory()->create()->id, 'trigger' => 'app', 'action' => 'plugin',
        'target' => 'imagify', 'status' => 'running', 'before' => ['pages' => ['/' => ['status' => 200]]], 'notes' => ['no_baseline']]);
    expect($c->fresh()->before['pages']['/']['status'])->toBe(200)
        ->and($c->fresh()->notes)->toBe(['no_baseline'])
        ->and($c->fresh()->isRunning())->toBeTrue();
});
test('records older than 90 days are prunable, newer ones are not', function () {
    $p = Project::factory()->create();
    $min = ['project_id' => $p->id, 'trigger' => 'app', 'action' => 'plugins_all', 'status' => 'running'];
    $old = UpdateCheck::create($min); $old->forceFill(['created_at' => now()->subDays(91)])->save();
    UpdateCheck::create($min);
    expect((new UpdateCheck)->prunable()->pluck('id')->all())->toBe([$old->id]);
});
test('project check_pages is a nullable array', function () {
    $p = Project::factory()->create();
    expect($p->check_pages)->toBeNull();
    $p->forceFill(['check_pages' => ['/', '/kontakt/']])->save();
    expect($p->fresh()->check_pages)->toBe(['/', '/kontakt/']);
});
test('the prune schedule is registered', function () {
    $names = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map->description;
    expect($names)->toContain('update-checks-prune');
});
```

- [ ] **Step 2:** Run `pest tests/Feature/UpdateCheck/UpdateCheckModelTest.php`. Expect it to fail with no such table or class.
- [ ] **Step 3:** Write the two migrations, the model, and the Project cast and relation, and register the schedule.
- [ ] **Step 4:** Run the same test file. Expect it to pass.
- [ ] **Step 5:** Commit: `feat(update-check): update_checks table, model, check_pages column, 90-day pruning`.

### Task 3: `PageProbe` — fetching pages from outside

**Files:**
- Create: `app/Services/UpdateCheck/ProbeResult.php`, `app/Services/UpdateCheck/PageProbe.php`, `app/Services/UpdateCheck/CheckTargets.php`
- Modify: `config/services.php`. Add `'update_check' => ['allow_private' => env('UPDATE_CHECK_ALLOW_PRIVATE', false)]`.
- Test: `tests/Feature/UpdateCheck/PageProbeTest.php`

**Interfaces:**
- **`ProbeResult`** is a final readonly value object.
  - Fields:
    - `?int $status` (null when there was no answer);
    - `int $bytes`;
    - `?string $title`;
    - `array $flags` (list of strings);
    - `int $ms`;
    - `?string $finalHost` (host of the last hop);
    - `?string $location` (the `Location` of the first redirect, kept for admin);
    - `?string $error`;
    - `?string $body`, in memory only, never stored.
  - `toArray(): array` returns every field except `body`, with snake_case keys: `status, bytes, title, flags, ms, final_host, location, error`. `static fromArray(array $a): self` restores it. Every later task uses these snake_case keys.
- **Flags** come from `PageProbe::flags(string $body, ?int $status): array` (public static) and are any of:
  - `error_page`: `id="error-page"`;
  - `critical_error`: `There has been a critical error` or `kritischer Fehler`;
  - `fatal_text`: `Fatal error` or `Parse error`;
  - `db_error`: `Error establishing a database connection`;
  - `maintenance`: `Briefly unavailable for scheduled maintenance`;
  - `php_warning`: `Warning:` or `Notice:` followed by text and ` on line `;
  - `login_form`: status 200 and (`name="log"` or `id="loginform"`);
  - `challenge`: `Just a moment...` together with `cf-` / `challenge-platform`, or `<title>Attention Required`;
  - `no_html_end`: an HTML body without `</html>`;
  - `too_large`: the body was cut at 8 MB.
- **`PageProbe::title(string $body): ?string`** is the trimmed text of the first `<title>`, via DOMDocument with errors suppressed.
- **`PageProbe::fetch(array $urls, int $timeout = 15): array<string, ProbeResult>`**
  - `$urls` maps a key to an absolute URL, and the result uses the same keys.
  - The first hop of every URL goes out in one `Http::pool` with `allow_redirects => false`.
  - Each 3xx is then followed one at a time, up to 3 hops.
  - Every hop is checked with `UrlGuard::isBlocked` unless `services.update_check.allow_private` is set. A blocked hop gives `error = 'blocked_address'` and status null.
  - Each hop gets a fresh `lsm_check` value, the no-cache headers, the user agent `Mozilla/5.0 (compatible; LSM-UpdateCheck/1.0)`, and no cookies.
  - Exceptions (timeouts, DNS) give status null and `error = <short message>`.
  - **Admin exception:** for the key `admin`, redirects are not followed. The status is the first answer's status and `location` is set.
- **`CheckTargets::baseUrl(string $projectUrl): string`** drops a trailing file (`/[^/]+\.php$`), the query and the trailing slash, and keeps any subdirectory.
- **`CheckTargets::for(Project $project, array $paths): array<string,string>`** maps each path to `base + path`, plus `'login' => base.'/wp-login.php'` and `'admin' => base.'/wp-admin/'`.

- [ ] **Step 1: Write the failing tests.** Use `Http::preventStrayRequests()` and `UrlGuard::resolveUsing(fn() => ['93.184.216.34'])` in `beforeEach`.

```php
test('every request busts the cache and sends no cookies', function () {
    Http::fake(['client.example.com/*' => Http::response('<html><title>Start</title></html>', 200)]);
    (new PageProbe)->fetch(['/' => 'https://client.example.com/']);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'lsm_check=') && $r->header('Cache-Control') === ['no-cache']
        && $r->header('Pragma') === ['no-cache'] && $r->header('Cookie') === []);
});
test('reads status, size, title and flags', function () {
    $body = '<html><head><title>Fehler</title></head><body id="error-page">Es gab einen kritischen Fehler … kritischer Fehler</body></html>';
    Http::fake(['*' => Http::response($body, 500)]);
    $r = (new PageProbe)->fetch(['/' => 'https://client.example.com/'])['/'];
    expect($r->status)->toBe(500)->and($r->title)->toBe('Fehler')->and($r->flags)->toContain('error_page', 'critical_error')
        ->and($r->bytes)->toBe(strlen($body));
});
test('flags maintenance, fatal text, db error, php warning, login form, challenge and cut-off html', function () {
    expect(PageProbe::flags('<html>Briefly unavailable for scheduled maintenance. Check back in a minute.</html>', 503))->toContain('maintenance');
    expect(PageProbe::flags('<b>Fatal error</b>: Uncaught', 500))->toContain('fatal_text', 'no_html_end');
    expect(PageProbe::flags('<h1>Error establishing a database connection</h1></html>', 500))->toContain('db_error');
    expect(PageProbe::flags('<b>Warning</b>: Undefined array key in /x.php on line 4</html>', 200))->toContain('php_warning');
    expect(PageProbe::flags('<form id="loginform"><input name="log"></form></html>', 200))->toContain('login_form');
    expect(PageProbe::flags('<title>Just a moment...</title><script src="/cdn-cgi/challenge-platform/x"></script></html>', 403))->toContain('challenge');
});
test('follows at most 3 redirects', function () {
    Http::fake(['client.example.com/a*' => Http::response('', 301, ['Location' => '/b']),
        'client.example.com/b*' => Http::response('', 301, ['Location' => '/c']),
        'client.example.com/c*' => Http::response('', 301, ['Location' => '/d']),
        'client.example.com/d*' => Http::response('', 301, ['Location' => '/e'])]);
    $r = (new PageProbe)->fetch(['x' => 'https://client.example.com/a'])['x'];
    expect($r->status)->toBe(301); // stopped after 3 hops
    Http::assertSentCount(4);
});
test('a redirect to an internal address is not followed', function () {
    UrlGuard::resolveUsing(fn ($h) => $h === 'client.example.com' ? ['93.184.216.34'] : ['10.0.0.9']);
    Http::fake(['client.example.com/*' => Http::response('', 302, ['Location' => 'http://intranet.local/'])]);
    $r = (new PageProbe)->fetch(['/' => 'https://client.example.com/'])['/'];
    expect($r->status)->toBeNull()->and($r->error)->toBe('blocked_address');
});
test('admin is not followed and keeps its redirect target', function () {
    Http::fake(['client.example.com/wp-admin/*' => Http::response('', 302, ['Location' => 'https://client.example.com/wp-login.php?redirect_to=x'])]);
    $r = (new PageProbe)->fetch(['admin' => 'https://client.example.com/wp-admin/'])['admin'];
    expect($r->status)->toBe(302)->and($r->location)->toContain('/wp-login.php');
});
test('a timeout gives no status and an error', function () {
    Http::fake(['*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out')]);
    $r = (new PageProbe)->fetch(['/' => 'https://client.example.com/'])['/'];
    expect($r->status)->toBeNull()->and($r->error)->toContain('timed out');
});
test('base url keeps subdirectories and drops files and trailing slashes', function () {
    expect(CheckTargets::baseUrl('https://dia-software.de/wp-login.php'))->toBe('https://dia-software.de');
    expect(CheckTargets::baseUrl('https://x.de/blog/'))->toBe('https://x.de/blog');
    expect(CheckTargets::baseUrl('https://x.de/?p=1'))->toBe('https://x.de');
});
test('targets are the pages plus login and admin', function () {
    $p = Project::factory()->create(['url' => 'https://x.de/']);
    expect(CheckTargets::for($p, ['/', '/kontakt/']))->toBe([
        '/' => 'https://x.de/', '/kontakt/' => 'https://x.de/kontakt/',
        'login' => 'https://x.de/wp-login.php', 'admin' => 'https://x.de/wp-admin/']);
});
```

- [ ] **Step 2:** Run `pest tests/Feature/UpdateCheck/PageProbeTest.php`. Expect it to fail with the classes missing.
- [ ] **Step 3:** Implement `ProbeResult`, `PageProbe` and `CheckTargets` with the signatures above. Cut bodies at 8 MB (8 388 608 bytes) and add `too_large` when cut.
- [ ] **Step 4:** Run the same test file. Expect it to pass.
- [ ] **Step 5:** Commit: `feat(update-check): PageProbe fetches pages past the cache with an SSRF guard`.

### Task 4: Page, login and admin rules, and the verdict

**Files:**
- Create: `app/Services/UpdateCheck/UpdateCheckRules.php`
- Test: `tests/Unit/UpdateCheck/UpdateCheckRulesTest.php`

**Interfaces:**
- **Consumes:** the `ProbeResult::toArray()` shape. Snapshots are `['pages' => [path => probe], 'login' => probe, 'admin' => probe, 'php_errors' => ?array, 'activity_marker' => ?string, 'complete' => bool]`.
- **Produces:**
  - **Findings** have the shape `['target' => string, 'level' => 'broken'|'warning'|'known'|'blocked', 'rule' => string, 'text' => string]`. `target` is a page path, `login`, `admin` or `php_errors`.
  - **`UpdateCheckRules::compare(?array $before, array $after): array`** returns findings for the pages, login and admin. With `$before` null or `complete === false`, only the broken rules run and the comparison rules are skipped.
  - **`UpdateCheckRules::verdict(array $findings, array $after): string`** returns `ok|warning|broken|failed`. It gives `failed` when every page plus the login has a `blocked` finding.
  - **`UpdateCheckRules::brokenTargets(array $findings): array`** returns the list of targets with a `broken` finding.
  - **`UpdateCheckRules::label(string $target): string`** gives the label used in texts (rules below); Task 8 uses it too.
  - **Which rules apply where:** page targets get the page rules. `login` gets only `login_broken`, `known` and `blocked`; `admin` gets only `admin_broken`, `known` and `blocked`.
  - **Rule names (exact):**
    - broken: `no_answer`, `server_error`, `error_page`, `critical_error`, `fatal_text`, `db_error`, `maintenance`, `now_4xx`, `other_host`, `too_small`, `shrank`, `cut_off`, `login_broken`, `admin_broken`;
    - warning: `title_changed`, `size_changed`, `php_warning_text`, `slow`;
    - the other two levels: `known` and `blocked`.
  - Labels in texts: `/` → `Homepage`, `login` → `Login page`, `admin` → `Admin area`, any other path → the path itself.
- The values are those of the spec:
  - `too_small`: under 512 bytes;
  - `shrank`: under 30 % of the size before;
  - `size_changed`: more than 50 % change;
  - `slow`: over 8000 ms and more than 3 times the time before.
- **Same host:** hosts are compared after stripping `www.`, case-insensitive.

- [ ] **Step 1: Write the failing tests.** Use a helper `probe(array $o = []): array` that returns a healthy 200 page in the `ProbeResult::toArray()` shape: 20 000 bytes, title `Start`, no flags, 900 ms, `final_host` `x.de`. Also a helper `snap(array $pages, ?array $login = null, ?array $admin = null): array`.

```php
test('the German critical-error page after a normal page is broken', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()]), snap(['/' => probe(['status' => 500, 'flags' => ['error_page', 'critical_error']])]));
    expect($f)->toContain(['target' => '/', 'level' => 'broken', 'rule' => 'error_page',
        'text' => 'Homepage: WordPress error page (was a normal page before the update)']);
});
test('maintenance text is broken', fn () => expect(rules(['flags' => ['maintenance'], 'status' => 503]))->toContain('maintenance'));
test('empty and cut-off pages are broken', function () {
    expect(rules(['bytes' => 300]))->toContain('too_small');
    expect(rules(['bytes' => 5000]))->toContain('shrank');            // 5 000 < 30 % of 20 000
    expect(rules(['flags' => ['no_html_end']]))->toContain('cut_off');
});
test('a page that was 2xx and is now 404 is broken', fn () => expect(rules(['status' => 404]))->toContain('now_4xx'));
test('a hidden login that stays 404 is fine', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()], probe(['status' => 404])), snap(['/' => probe()], probe(['status' => 404])));
    expect(collect($f)->where('target', 'login')->all())->toBe([]);
});
test('a login form that becomes an error page is broken', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()], probe(['flags' => ['login_form']])),
        snap(['/' => probe()], probe(['status' => 500, 'flags' => ['error_page']])));
    expect(collect($f)->pluck('rule'))->toContain('login_broken');
});
test('admin redirect that becomes 500 is broken', function () {
    $f = UpdateCheckRules::compare(snap(['/' => probe()], admin: probe(['status' => 302])), snap(['/' => probe()], admin: probe(['status' => 500])));
    expect(collect($f)->pluck('rule'))->toContain('admin_broken');
});
test('an error both before and after is known, and caps the verdict at warning', function () {
    $bad = probe(['status' => 500, 'flags' => ['error_page']]);
    $f = UpdateCheckRules::compare(snap(['/' => probe(), '/shop/' => $bad]), snap(['/' => probe(), '/shop/' => $bad]));
    expect(collect($f)->firstWhere('target', '/shop/')['level'])->toBe('known');
    expect(UpdateCheckRules::verdict($f, snap(['/' => probe(), '/shop/' => $bad])))->toBe('warning');
});
test('429, 403 and challenge pages after the update are blocked, never broken', function () {
    foreach ([['status' => 429], ['status' => 403], ['status' => 403, 'flags' => ['challenge']]] as $o) {
        $f = UpdateCheckRules::compare(snap(['/' => probe()], probe(['flags' => ['login_form']])), snap(['/' => probe()], probe($o)));
        expect(collect($f)->firstWhere('target', 'login')['level'])->toBe('blocked');
    }
});
test('blocked everywhere is failed', function () {
    $b = probe(['status' => 403, 'flags' => ['challenge']]);
    $after = snap(['/' => $b], $b);
    expect(UpdateCheckRules::verdict(UpdateCheckRules::compare(snap(['/' => $b], $b), $after), $after))->toBe('failed');
});
test('www and https redirects present before and after give no finding', function () {
    $w = probe(['final_host' => 'www.x.de']);
    expect(UpdateCheckRules::compare(snap(['/' => $w]), snap(['/' => $w])))->toBe([]);
    expect(rules(['final_host' => 'www.x.de']))->not->toContain('other_host');   // x.de → www.x.de is the same host
    expect(rules(['final_host' => 'parking.example.net']))->toContain('other_host');
});
test('warnings: title, size, php warning text, slow', function () {
    expect(rules(['title' => 'Other']))->toContain('title_changed');
    expect(rules(['bytes' => 32000]))->toContain('size_changed');
    expect(rules(['flags' => ['php_warning']]))->toContain('php_warning_text');
    expect(rules(['ms' => 9000]))->toContain('slow');
});
test('without a baseline only the broken rules run', function () {
    $f = UpdateCheckRules::compare(null, snap(['/' => probe(['title' => 'New', 'status' => 500])]));
    expect(collect($f)->pluck('rule')->all())->toContain('server_error')->not->toContain('title_changed');
});
test('the verdict is ok without findings and broken with one broken finding', function () {
    expect(UpdateCheckRules::verdict([], snap(['/' => probe()])))->toBe('ok');
    expect(UpdateCheckRules::verdict([['target' => '/', 'level' => 'broken', 'rule' => 'x', 'text' => 'x']], snap(['/' => probe()])))->toBe('broken');
});
```

Here `rules(array $after): array` is a test helper. It returns the rule names of `compare(snap(['/' => probe()]), snap(['/' => probe($after)]))`.

- [ ] **Step 2:** Run `pest tests/Unit/UpdateCheck/UpdateCheckRulesTest.php`. Expect it to fail with the class missing.
- [ ] **Step 3:** Implement `UpdateCheckRules` with the signatures and rule names above. A target with several broken rules gets one finding per rule.
- [ ] **Step 4:** Run the same test file. Expect it to pass.
- [ ] **Step 5:** Commit: `feat(update-check): before/after rules and verdict`.

### Task 5: PHP error comparison

**Files:**
- Create: `app/Services/UpdateCheck/PhpErrorDiff.php`
- Test: `tests/Unit/UpdateCheck/PhpErrorDiffTest.php`

**Interfaces:**
- **Consumes:** the plugin's error list from `LsmService::getPhpErrors()`. It is a list of `['hash','type' => fatal|warning|notice|deprecated,'count','plugin_slug','file', …]`.
- **Produces:**
  - **`PhpErrorDiff::snapshot(?array $list): ?array`** returns `hash => ['type','count','plugin','file']`, or null when `$list` is not an array.
  - **`PhpErrorDiff::findings(?array $before, ?array $after, string $action, ?string $target): array`** returns findings with `target = 'php_errors'`, level `warning`, and one of two rules:
    - `new_fatal`: a new hash, or a higher count, of type `fatal`;
    - `new_warning`: a new hash of type `warning` or `notice` that matches the updated code (see "Calls made").
  - It returns no findings when either snapshot is null.
  - **Text:** `PHP errors: 1 new fatal error in plugin "imagify"`. When no plugin is known, the text is `… new fatal error`.

- [ ] **Step 1: Write the failing tests**

```php
test('a new fatal hash and a higher fatal count both count', function () {
    $b = ['f1' => ['type' => 'fatal', 'count' => 2, 'plugin' => 'imagify', 'file' => '/wp-content/plugins/imagify/a.php']];
    $a = $b + ['f2' => ['type' => 'fatal', 'count' => 1, 'plugin' => null, 'file' => '/x.php']];
    $a['f1']['count'] = 3;
    expect(collect(PhpErrorDiff::findings($b, $a, 'core', null))->pluck('rule')->all())->toBe(['new_fatal', 'new_fatal']);
});
test('a new warning counts only from the plugin that was updated', function () {
    $a = ['w1' => ['type' => 'warning', 'count' => 1, 'plugin' => 'yoast', 'file' => '/wp-content/plugins/yoast/x.php'],
          'w2' => ['type' => 'warning', 'count' => 1, 'plugin' => 'imagify', 'file' => '/wp-content/plugins/imagify/x.php']];
    $f = PhpErrorDiff::findings([], $a, 'plugin', 'imagify');
    expect($f)->toHaveCount(1)->and($f[0]['text'])->toContain('imagify');
});
test('theme updates match warnings by theme folder; core ignores warnings', function () {
    $a = ['w1' => ['type' => 'warning', 'count' => 1, 'plugin' => null, 'file' => '/wp-content/themes/astra/functions.php']];
    expect(PhpErrorDiff::findings([], $a, 'theme', 'astra'))->toHaveCount(1);
    expect(PhpErrorDiff::findings([], $a, 'core', null))->toBe([]);
});
test('an old warning whose count rises gives nothing', function () {
    $b = ['w1' => ['type' => 'warning', 'count' => 5, 'plugin' => 'imagify', 'file' => 'x']];
    $a = ['w1' => ['type' => 'warning', 'count' => 9, 'plugin' => 'imagify', 'file' => 'x']];
    expect(PhpErrorDiff::findings($b, $a, 'plugin', 'imagify'))->toBe([]);
});
test('no snapshot on either side gives no findings', fn () => expect(PhpErrorDiff::findings(null, ['x' => []], 'core', null))->toBe([]));
```

- [ ] **Step 2:** Run `pest tests/Unit/UpdateCheck/PhpErrorDiffTest.php`. Expect it to fail.
- [ ] **Step 3:** Implement `PhpErrorDiff`.
- [ ] **Step 4:** Run the same test file. Expect it to pass.
- [ ] **Step 5:** Commit: `feat(update-check): PHP error before/after comparison`.

### Task 6: Picking the key pages automatically

**Files:**
- Create: `app/Services/UpdateCheck/PagePicker.php`
- Test: `tests/Unit/UpdateCheck/PagePickerTest.php`

**Interfaces:**
- **Produces:** `PagePicker::pick(string $homeHtml, string $baseUrl, int $max = 6): array`, a list of paths. It works like this:
  - `/` comes first.
  - Next comes the first same-host link whose path or text matches `/kontakt|contact|impressum/i`.
  - Then up to 3 more same-host links from `<nav>` or `<header>`, in document order.
  - Duplicates are removed, a trailing `/` is normalised as written, and the list stops at `$max`.
  - Skipped:
    - `#` anchors;
    - files matching `/\.(pdf|jpe?g|png|gif|webp|svg|zip|docx?|xlsx?|mp4)$/i`;
    - `wp-admin` and `wp-login`;
    - links that are only `?…`;
    - `tel:` and `mailto:` links;
    - other hosts.
  - "Same host" ignores `www.` and accepts relative links.

- [ ] **Step 1: Write the failing tests**

```php
$html = '<html><header><nav><a href="/">Home</a><a href="/leistungen/">Leistungen</a><a href="https://www.x.de/ueber-uns/">Über</a>
  <a href="#top">Top</a><a href="/flyer.pdf">Flyer</a><a href="https://facebook.com/x">FB</a><a href="tel:+49">Tel</a>
  <a href="/team/">Team</a><a href="/blog/">Blog</a></nav></header><footer><a href="/kontakt/">Kontakt</a><a href="/wp-login.php">Login</a></footer></html>';
test('picks home, the contact page, then up to 3 nav links', function () use ($html) {
    expect(PagePicker::pick($html, 'https://x.de'))->toBe(['/', '/kontakt/', '/leistungen/', '/ueber-uns/', '/team/']);
});
test('respects the maximum', fn () => expect(PagePicker::pick($html, 'https://x.de', 3))->toBe(['/', '/kontakt/', '/leistungen/']));
test('a page without links gives only the homepage', fn () => expect(PagePicker::pick('<html></html>', 'https://x.de'))->toBe(['/']));
test('finds impressum by link text', function () {
    expect(PagePicker::pick('<a href="/rechtliches/">Impressum</a>', 'https://x.de'))->toBe(['/', '/rechtliches/']);
});
```

- [ ] **Step 2:** Run `pest tests/Unit/UpdateCheck/PagePickerTest.php`. Expect it to fail.
- [ ] **Step 3:** Implement `PagePicker`, using DOMDocument with errors suppressed.
- [ ] **Step 4:** Run the same test file. Expect it to pass.
- [ ] **Step 5:** Commit: `feat(update-check): pick key pages from the homepage`.

### Task 7: `UpdateCheckService` — before, update, after

**Files:**
- Create: `app/Services/UpdateCheck/UpdateCheckService.php`
- Test: `tests/Feature/UpdateCheck/UpdateCheckServiceTest.php`

**Interfaces:**
- **Consumes:** `PageProbe::fetch`, `CheckTargets::for`, `PagePicker::pick`, `UpdateCheckRules::*`, `PhpErrorDiff::*`, `LsmService::for($p)->getPhpErrors()`, `LsmService::for($p)->getActivity(5, $actionName)`, and the `UpdateCheck` model.
- **Produces:**
  - **`start(Project $project, ?User $user, string $trigger, string $action, ?string $target): UpdateCheck`**
    - If `check_pages` is null, it picks the pages from the homepage body and saves them with `forceFill`.
    - It fetches all targets and stores `before`. `complete` is false when the homepage gave no answer; then the note is `no_baseline`.
    - `activity_marker` is the highest `timestamp` string among the entries of `plugins_updated` (for `plugins_all`) or `core_updated` (for `core`), or null.
    - It returns a `running` record with `started_at` set.
    - `start()` never throws: an internal error still returns a record with `before = null` and the note `no_baseline`.
  - **`recordUpdateResult(UpdateCheck $check, ?array $result, float $seconds): void`** stores `update_result`.
    - Shape: `['answered' => bool, 'seconds' => float, 'recorded_at' => ISO-8601]` merged with the plugin's `updated`, `failed`, `skipped`, `locked`, `health_after`, `message`, `new_version` and `version` where present.
    - Arrays are cut to 30 items.
  - **`finish(UpdateCheck $check, bool $again = false): UpdateCheck`**
    1. **Locked:** if `update_result.locked` is set, the status is `failed` with the "already running" reason. It returns without page requests.
    2. **Did the update report back?** `needsWait` is true when `update_result` is missing, or when `answered` is false and `seconds >= 100`. When `needsWait` is true and `$again` is false:
       - for `plugins_all` and `core`, it reads the activity log. If an entry newer than `activity_marker` is there, its `context` counts (`updated`, `failed`) are merged into `update_result.from_activity` and it continues;
       - otherwise it returns the record unchanged except for the note `waiting_for_update`, while `now < deadline`.
       - `deadline = (update_result.recorded_at ?? started_at + 150 s) + 90 s` for `plugins_all` and `core`, and `+ 30 s` for `plugin` and `theme`.
    3. **After step:** it fetches all targets with a 15 s timeout, takes a new PHP error snapshot, and runs `compare` plus `PhpErrorDiff::findings`.
    4. **Retry:** if there are broken targets, it waits 10 s (`Sleep::for(10)->seconds()`), refetches only those targets with a 45 s timeout, puts them into `after`, and compares again.
    5. **Result:** it stores `after`, `findings`, the status from `verdict()` and `finished_at`. It adds the note `update_not_reported` when `needsWait`, and removes `waiting_for_update`.
    6. **Errors:** any exception gives `failed` with the reason `Check could not run: <message>`.
    - With `$again = true`, it reruns steps 3–5 on a finished record.
  - **`around(Project $project, ?User $user, string $trigger, string $action, ?string $target, callable $update): array`** returns `['check' => UpdateCheck, 'result' => ?array]`.
    - It runs `start`, then times `$update()` (an exception counts as a null result), then `recordUpdateResult`.
    - It then calls `finish` until the check is no longer waiting, with `Sleep::for(10)->seconds()` between calls and at most 12 calls.

- [ ] **Step 1: Write the failing tests.** Use `Sleep::fake()`, `Http::preventStrayRequests()` and `UrlGuard::resolveUsing(fn() => ['93.184.216.34'])`. Use `hardeningProject(['url' => 'https://client.example.com', 'check_pages' => ['/']])`, which needs a `forceFill` for `check_pages`. Fake the WordPress pages with `client.example.com/` and `/wp-login.php` and `/wp-admin/`, and the plugin with `client.example.com/wp-json/lsm/v1/errors/list*` and `/activity/list*`.

```php
test('before step stores a snapshot and picks pages when none are set', function () {
    // project without check_pages, homepage links /kontakt/
    $c = app(UpdateCheckService::class)->start($p, $user, 'app', 'plugin', 'imagify');
    expect($c->status)->toBe('running')->and($c->before['pages'])->toHaveKeys(['/', '/kontakt/'])
        ->and($p->fresh()->check_pages)->toBe(['/', '/kontakt/'])->and($c->before['complete'])->toBeTrue();
});
test('an unreachable site gives no_baseline and still returns a record', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);
    $c = app(UpdateCheckService::class)->start($p, null, 'ai', 'plugins_all', null);
    expect($c->notes)->toContain('no_baseline')->and($c->status)->toBe('running');
});
test('recordUpdateResult keeps the plugin answer summary', function () {
    app(UpdateCheckService::class)->recordUpdateResult($c, ['updated' => ['imagify'], 'failed' => [], 'health_after' => 200], 12.5);
    expect($c->fresh()->update_result)->toMatchArray(['answered' => true, 'seconds' => 12.5, 'updated' => ['imagify'], 'health_after' => 200]);
});
test('after step: a page that turns into an error page is broken', function () { /* before 200, after 500 error-page twice */
    expect($svc->finish($c)->status)->toBe('broken');
});
test('the retry turns a one-off error into ok', function () {
    // homepage fake answers 500 on the first after-request, then 200 on the retry;
    // every other target and the plugin endpoints always answer normally (before step already stored)
    expect($svc->finish($c)->status)->toBe('ok');
    Sleep::assertSleptTimes(1);
});
test('no baseline still gives a verdict from the broken rules alone', fn () => /* before null, after 200 */ expect($svc->finish($c)->status)->toBe('ok'));
test('an update that did not report back waits for the activity entry', function () {
    // update_result missing, activity has no newer entry, started 10 s ago
    expect($svc->finish($c)->notes)->toContain('waiting_for_update')->and($c->fresh()->status)->toBe('running');
    // now the activity log has a newer plugins_updated entry
    $done = $svc->finish($c->fresh());
    expect($done->status)->toBe('ok')->and($done->notes)->toContain('update_not_reported')
        ->and($done->update_result['from_activity']['updated'])->toBe(3);
});
test('a fast empty update result does not wait', function () {
    $svc->recordUpdateResult($c, null, 3.0);
    expect($svc->finish($c)->status)->not->toBe('running');
});
test('a locked plugin ends the check as failed without page requests', function () {
    $svc->recordUpdateResult($c, ['locked' => true], 1.0);
    Http::fake(); // record from here
    $done = $svc->finish($c);
    expect($done->status)->toBe('failed')->and($done->reason)->toContain('already running');
    Http::assertNothingSent();
});
test('an exception during the after step gives failed with the reason', fn () => /* errors/list throws */ expect($svc->finish($c)->status)->toBe('failed'));
test('around runs all three steps and returns check and result', function () {
    $out = app(UpdateCheckService::class)->around($p, $user, 'ai', 'plugins_all', null, fn () => ['updated' => ['a'], 'failed' => []]);
    expect($out['check']->status)->toBe('ok')->and($out['result'])->toBe(['updated' => ['a'], 'failed' => []])
        ->and($out['check']->trigger)->toBe('ai');
});
```

- [ ] **Step 2:** Run `pest tests/Feature/UpdateCheck/UpdateCheckServiceTest.php`. Expect it to fail.
- [ ] **Step 3:** Implement `UpdateCheckService` as specified in the Interfaces block. Use the `Sleep` facade so tests can fake it, and `now()` so tests can use `travelTo`.
- [ ] **Step 4:** Run the same test file. Expect it to pass.
- [ ] **Step 5:** Commit: `feat(update-check): UpdateCheckService with start, finish (wait + retry) and around`.

### Task 8: Endpoints — start, finish, history, check pages

**Files:**
- Create: `app/Http/Controllers/Api/V1/UpdateCheckController.php`, `app/Http/Resources/UpdateCheckResource.php`
- Modify: `routes/api.php`. Add the routes inside the `auth:sanctum` group, next to `/projects/{project}/check-health` (around line 189).
- Modify: `app/Http/Resources/ProjectResource.php`. Expose `check_pages`.
- Test: `tests/Feature/UpdateCheck/UpdateCheckEndpointsTest.php`

**Interfaces:**
- **Routes:**
  - `GET projects/{project}/update-checks` → `index`. Policy `view`. Returns the latest 20 records by `created_at desc`.
  - `POST projects/{project}/update-checks` → `store`. Policy `update`.
    - `action` is required and one of `plugins_all,plugin,theme,core`;
    - `target` is required when `action` is `plugin` or `theme`, as a string of at most 191 characters;
    - it calls `start(…, $request->user(), 'app', …)` and answers 201.
  - `POST projects/{project}/update-checks/{updateCheck}/finish` → `finish`. Policy `update`.
    - `again` is an optional boolean;
    - use `->scopeBindings()`, so a check from another project gives 404.
  - `PUT projects/{project}/check-pages` → `updateCheckPages`. Policy `update`.
    - `pages` is an array of at most 6 strings;
    - a full URL on the project's host becomes its path; another host gives 422;
    - every entry must start with `/` and must not contain `//` or `..`;
    - `/` is put first if missing;
    - an empty array saves `null`, which means "pick again automatically";
    - the answer is `{check_pages: […] | null}`.
- **`UpdateCheckResource`** fields:
  - `id, project_id, trigger, action, target, status, reason, notes, findings, update_result, started_at, finished_at`;
  - `user: {id, name} | null`;
  - `waiting: bool`, true when the status is `running` and `notes` contains `waiting_for_update`;
  - `targets`: a list of `{target, label, state}`. `state` is `ok|warning|broken|known|blocked|unchecked`, worked out from `after` (or `before` while running) and the findings, with the worst level per target. The label rules are those of Task 4.

- [ ] **Step 1: Write the failing tests.** Use `hardeningUser('manager')` attached as manager, `hardeningUser('viewer')`, and Http fakes as in Task 7.

```php
test('a viewer cannot start a check', fn () => $this->actingAs($viewer)->postJson("/api/v1/projects/{$p->id}/update-checks", ['action' => 'plugins_all'])->assertForbidden());
test('start returns a running record with targets', function () {
    $this->actingAs($manager)->postJson("/api/v1/projects/{$p->id}/update-checks", ['action' => 'plugin', 'target' => 'imagify'])
        ->assertCreated()->assertJsonPath('data.status', 'running')->assertJsonPath('data.trigger', 'app')
        ->assertJsonPath('data.waiting', false)->assertJsonStructure(['data' => ['id', 'targets' => [['target', 'label', 'state']]]]);
});
test('plugin and theme need a target', fn () => $this->actingAs($manager)->postJson($url, ['action' => 'theme'])->assertStatus(422));
test('finish returns the verdict', fn () => $this->actingAs($manager)->postJson("$url/{$c->id}/finish")->assertOk()->assertJsonPath('data.status', 'ok'));
test('a check from another project is not found', fn () => $this->actingAs($admin)->postJson("/api/v1/projects/{$other->id}/update-checks/{$c->id}/finish")->assertNotFound());
test('history lists the latest 20', function () { /* 25 records */ $this->actingAs($manager)->getJson($url)->assertOk()->assertJsonCount(20, 'data'); });
test('check pages: paths only, same host, at most 6, home first', function () {
    $this->actingAs($manager)->putJson("/api/v1/projects/{$p->id}/check-pages", ['pages' => ['/kontakt/', 'https://client.example.com/team/']])
        ->assertOk()->assertJsonPath('check_pages', ['/', '/kontakt/', '/team/']);
    $this->actingAs($manager)->putJson("/api/v1/projects/{$p->id}/check-pages", ['pages' => ['https://evil.example/x']])->assertStatus(422);
    $this->actingAs($manager)->putJson("/api/v1/projects/{$p->id}/check-pages", ['pages' => array_fill(0, 7, '/a/')])->assertStatus(422);
    $this->actingAs($manager)->putJson("/api/v1/projects/{$p->id}/check-pages", ['pages' => []])->assertOk()->assertJsonPath('check_pages', null);
});
```

- [ ] **Step 2:** Run `pest tests/Feature/UpdateCheck/UpdateCheckEndpointsTest.php`. Expect it to fail with 404 for the routes.
- [ ] **Step 3:** Implement the controller, the resource and the routes, and expose `check_pages` in `ProjectResource`.
- [ ] **Step 4:** Run the same test file. Expect it to pass.
- [ ] **Step 5:** Commit: `feat(update-check): start/finish/history/check-pages endpoints`.

### Task 9: The update endpoints store their result on the check

**Files:**
- Modify: `app/Http/Controllers/Api/V1/LsmController.php`. Change `updateAllPlugins` (line 198), `updatePlugin` (220), `updateCore` (320) and `updateTheme` (537).
- Test: `tests/Feature/UpdateCheck/UpdateEndpointsRecordResultTest.php`

**Interfaces:**
- **Consumes:** `UpdateCheckService::recordUpdateResult`.
- **Behaviour:**
  - Each of the 4 endpoints accepts an optional `update_check_id` with `Rule::exists('update_checks', 'id')->where('project_id', $project->id)->where('status', 'running')`. Anything else gives 422.
  - When it is present, the endpoint times the `LsmService` call and calls `recordUpdateResult($check, $result, $seconds)` before answering, whether the call succeeded or failed.
  - The response body and status codes stay exactly as today.

- [ ] **Step 1: Write the failing tests**

```php
test('update-all stores the plugin answer on the check', function () {
    Http::fake(['client.example.com/wp-json/lsm/v1/updates/plugins' => Http::response(['success' => true, 'data' => ['updated' => ['imagify'], 'failed' => []]])]);
    $this->actingAs($manager)->postJson("/api/v1/projects/{$p->id}/lsm/update-all-plugins", ['update_check_id' => $c->id])->assertOk();
    expect($c->fresh()->update_result)->toMatchArray(['answered' => true, 'updated' => ['imagify']]);
});
test('a failed update stores answered false', function () {
    Http::fake(['*/plugins/update' => Http::response('nope', 500)]);
    $this->actingAs($manager)->postJson("/api/v1/projects/{$p->id}/lsm/update-plugin", ['slug' => 'imagify', 'update_check_id' => $c->id])->assertStatus(500);
    expect($c->fresh()->update_result['answered'])->toBeFalse();
});
test('a check from another project is rejected and left alone', function () {
    $this->actingAs($admin)->postJson("/api/v1/projects/{$p->id}/lsm/update-core", ['update_check_id' => $otherCheck->id])->assertStatus(422);
    expect($otherCheck->fresh()->update_result)->toBeNull();
});
test('a finished check is rejected', function () { $c->update(['status' => 'ok']);
    $this->actingAs($manager)->postJson("/api/v1/projects/{$p->id}/lsm/update-theme", ['slug' => 'astra', 'update_check_id' => $c->id])->assertStatus(422); });
test('without a check id the endpoints work as before', fn () => /* existing call, no update_check_id */ $this->actingAs($manager)->postJson(".../update-all-plugins")->assertOk());
```

- [ ] **Step 2:** Run `pest tests/Feature/UpdateCheck/UpdateEndpointsRecordResultTest.php`. Expect it to fail.
- [ ] **Step 3:** Implement it with one private helper in `LsmController`: `runUpdate(Request $request, Project $project, callable $call): ?array`. The helper validates, times the call and records the result.
- [ ] **Step 4:** Run the test file, then the full suite. Expect it to pass.
- [ ] **Step 5:** Commit: `feat(update-check): update endpoints record their result on the check`.

### Task 10: MCP tools run the check and report it

**Files:**
- Create: `app/Services/UpdateCheck/UpdateCheckSummary.php`
- Modify: `app/Mcp/Tools/WpUpdatePluginsTool.php`, `app/Mcp/Tools/WpUpdateCoreTool.php`, `app/Mcp/Tools/BulkWpActionTool.php` (the `update-plugins` case, line 103)
- Test: `tests/Feature/Mcp/UpdateCheckToolsTest.php`

**Interfaces:**
- **Produces:** `UpdateCheckSummary::markdown(UpdateCheck $check): string`. The output looks like this:
  - first line `**Site check after the update: OK**`, with the verdict word `OK`, `Have a look`, `BROKEN` or `Could not check`;
  - then up to 8 findings as `- <text>`, `broken` first;
  - then `Reason: …` for `failed`.
- **Tool behaviour:**
  - The tools call `app(UpdateCheckService::class)->around($project, Auth::user(), 'ai', <action>, null, fn () => $lsm->updatePlugins() /* or updateCore() */)`.
  - The current success or error text comes first, followed by the summary. The summary is also added to the error message when the update returned null.
  - **Bulk:** each success line becomes `"{$project->name} (check: {$status})"`. A `broken` project is also listed under failed, as `"{$project->name}: site check BROKEN"`.

- [ ] **Step 1: Write the failing tests.** Use an admin with scopes `['mcp:wp']`; the bulk tool needs `['mcp:wp-destructive']`. The Http fakes are as in Task 7.

```php
test('wp-update-plugins answer contains the verdict', function () {
    LsmServer::actingAs($admin)->tool(WpUpdatePluginsTool::class, ['project_id' => $p->id])
        ->assertOk()->assertSee('Site check after the update: OK');
    expect(UpdateCheck::where('project_id', $p->id)->first()->trigger)->toBe('ai');
});
test('a broken site is reported as BROKEN', function () { /* after: 500 error page */
    LsmServer::actingAs($admin)->tool(WpUpdateCoreTool::class, ['project_id' => $p->id])->assertSee('BROKEN');
});
test('bulk update-plugins checks every project', function () {
    LsmServer::actingAs($destructiveAdmin)->tool(BulkWpActionTool::class, ['action' => 'update-plugins', 'mode' => 'specific', 'project_ids' => [$p->id, $q->id]])
        ->assertOk()->assertSee('(check: ok)');
    expect(UpdateCheck::count())->toBe(2);
});
```

- [ ] **Step 2:** Run `pest tests/Feature/Mcp/UpdateCheckToolsTest.php`. Expect it to fail.
- [ ] **Step 3:** Implement `UpdateCheckSummary` and change the three tools.
- [ ] **Step 4:** Run the test file, then the full suite: expect it to pass, with the baseline count plus the new tests.
- [ ] **Step 5:** Commit: `feat(update-check): AI update tools run the site check and report the verdict`.

### Task 11 (lsm-web): types, API client, and the checked-update hook

**Files:**
- Modify: `packages/types/src/index.ts`. Add the `UpdateCheck` types, and `check_pages?: string[] | null` on `Project`.
- Create: `src/lib/update-checks-api.ts`
- Modify: `src/lib/api.ts`. Register `updateChecks: createUpdateChecksApi(client)`.
- Modify: `src/lib/queryKeys.ts`. Add `projects.updateChecks(id) => ['projects', n(id), 'update-checks']`.
- Modify: `src/lib/lsm-api.ts`. `updatePlugin`, `updateAllPlugins`, `updateTheme` and `updateCore` take an optional last parameter `updateCheckId?: number` and send it as `update_check_id`.
- Create: `src/features/projects/hooks/useCheckedUpdate.ts`

**Interfaces:**
- **Types:**
  - `UpdateCheckStatus = 'running'|'ok'|'warning'|'broken'|'failed'`;
  - `UpdateCheckAction = 'plugins_all'|'plugin'|'theme'|'core'`;
  - `UpdateCheckFinding = {target: string; level: 'broken'|'warning'|'known'|'blocked'; rule: string; text: string}`;
  - `UpdateCheckTarget = {target: string; label: string; state: 'ok'|'warning'|'broken'|'known'|'blocked'|'unchecked'}`;
  - `UpdateCheck = {id; project_id; trigger; action; target: string|null; status; waiting: boolean; reason: string|null; notes: string[]|null; findings: UpdateCheckFinding[]|null; targets: UpdateCheckTarget[]; update_result: Record<string, unknown>|null; started_at; finished_at: string|null; user: {id: number; name: string}|null}`.
- **API module:**
  - `createUpdateChecksApi(client)` with `list(projectId)`, `start(projectId, {action, target?})` (timeout 60 000), `finish(projectId, checkId, {again?})` (timeout 90 000) and `setCheckPages(projectId, pages: string[])`.
  - Each returns axios `{data: {data: UpdateCheck}}` (for `list`, `UpdateCheck[]`), except `setCheckPages`, which returns `{check_pages}`.
- **`useCheckedUpdate(projectId: number)`** returns `{ run, checkAgain, phase, lastCheck }`:
  - `run<T>(action, target, update: (checkId?: number) => Promise<T>): Promise<{result: T | null; error: unknown; check: UpdateCheck | null}>`;
  - `checkAgain(checkId: number): Promise<UpdateCheck | null>`;
  - `phase: 'idle'|'before'|'updating'|'after'`;
  - `lastCheck: UpdateCheck | null`.
- **How `run` works:**
  - `start` runs first. If it fails, the update still runs without a check id, and `check` stays null.
  - Then `update(checkId)`. An error is kept and does not stop the check.
  - Then `finish`, called again every 10 s while `data.waiting`, at most 12 times.
  - Phase text: `before` = "Checking the site before the update…", `updating` = "Updating…", `after` = "Checking the site after the update…".
  - At the end it invalidates `queryKeys.projects.updateChecks(projectId)`.

- [ ] **Step 1:** Add the types, then run `cd packages/types && npm run build`. Expect no errors.
- [ ] **Step 2:** Add the API module, the registration, the query key, the `lsm-api.ts` parameters and the hook.
- [ ] **Step 3:** Run `npm run typecheck && npm run lint`. Expect both to pass with 0 warnings.
- [ ] **Step 4:** Commit: `feat(update-check): web types, API client and useCheckedUpdate hook`.

### Task 12 (lsm-web): result card in Plugins, Themes and Core

**Files:**
- Create: `src/features/projects/components/UpdateCheckCard.tsx`, `src/features/projects/components/UpdateCheckHistory.tsx`
- Modify: `src/features/projects/components/sections/PluginsSection.tsx`. Change `updatePluginMutation` (line 175) and `updateAllPluginsMutation` (line 225).
- Modify: `src/features/projects/components/sections/ThemesSection.tsx`. Change `updateThemeMutation` (line 101).
- Modify: `src/features/projects/components/sections/CoreSection.tsx`. Change `updateCoreMutation` (line 71).

**Interfaces:**
- **Consumes:** `useCheckedUpdate`, and `api.updateChecks.list`, used by the history.
- **`<UpdateCheckCard check={UpdateCheck} onCheckAgain={() => void} checking={boolean} projectUrl={string} />`**
  - Colours: green for `ok` (one line, expandable), yellow for `warning`, red for `broken`, grey for `failed` ("Could not check" plus the reason) and for `running` with waiting ("Waiting for the update to finish…").
  - Header: `Site check after "<action label>" · <date time> · by <user name or "AI" / "automatic">`.
  - Then one row per `targets` entry, with an icon by `state` (`known` → grey "already like this before the update", `blocked` → grey "could not check this page (the site blocks the checker)").
  - Then the `php_errors` findings.
  - Then the line `Updated: …` from `update_result.updated` / `from_activity`.
  - Buttons: [Open site], [Check again], [History].
  - Action labels: `plugins_all` → "Update all plugins", `plugin` → `Update <target>`, `theme` → `Update theme <target>`, `core` → "Update WordPress".
- **`<UpdateCheckHistory projectId={number} open={boolean} onClose={() => void} />`** is a Drawer with the last 20 checks (date, action, status tag, user). Clicking one shows its card.
- **Sections:**
  - Each mutation's `mutationFn` becomes `run(action, target, (id) => api.lsm.updateX(project.id, …, id))`.
  - The existing success and warning messages stay, driven by `result`.
  - The button's `loading` stays on until `phase === 'idle'`, and the phase text shows next to the button.
  - The card renders in the section that started the update, below its header, for that section's `lastCheck`.

- [ ] **Step 1:** Build `UpdateCheckCard` and `UpdateCheckHistory`.
- [ ] **Step 2:** Wire them into the three sections.
- [ ] **Step 3:** Run `npm run typecheck && npm run lint && npm run build`. Expect all to pass.
- [ ] **Step 4:** Commit: `feat(update-check): result card and history in Plugins, Themes and Core`.

### Task 13 (lsm-web): check-pages editor in project settings

**Files:**
- Modify: `src/features/projects/components/sections/SettingsSection.tsx`. Add a new `Card` after the notification preferences card.

**Interfaces:**
- **Consumes:** `api.updateChecks.setCheckPages` and `project.check_pages`.
- **The card:**
  - Title: "Pages checked after updates".
  - The list shows `/` as fixed (not removable) plus the editable paths. There is an input to add a path or a full URL on the same host, and a remove button per row.
  - "Pick again automatically" sends `[]`. "Save" sends the list.
  - The add input is disabled at 6 entries.
  - With `check_pages` null, the card shows the hint "Picked automatically on the next update".
  - A 422 shows the API's message.
  - On success, it invalidates `queryKeys.projects.detail(project.id)`.

- [ ] **Step 1:** Build the card.
- [ ] **Step 2:** Run `npm run typecheck && npm run lint && npm run build`. Expect all to pass.
- [ ] **Step 3:** Commit: `feat(update-check): editable key pages in project settings`.

### Task 14: End-to-end check on the local WordPress

**Files:**
- Test helper (scratchpad, not committed): a plugin that breaks on purpose, `wp-smoke/wordpress/wp-content/plugins/break-me/break-me.php`. It is version 1.0 and fine, with an update package 1.1 that throws a fatal error on `init`.

- [ ] **Step 1:** Start the local WordPress from scratchpad `wp-smoke` with `php -S 127.0.0.1:8899 -t wordpress router.php`. Install the local plugin build. Point a local LSM project at `http://127.0.0.1:8899` and set `UPDATE_CHECK_ALLOW_PRIVATE=true` in the local `.env`.
- [ ] **Step 2:** Run "Update all plugins" in the local web app (skill `lsm-web:verify`) with no plugin updates pending. Expect the card to show OK and the targets to include `/`, the login page and the admin area.
- [ ] **Step 3:** Offer the `break-me` 1.1 update and run it. Expect the card to show Broken, with "Homepage: WordPress error page (was a normal page before the update)" and a new fatal PHP error in plugin "break-me".
- [ ] **Step 4:** Click "Check again" after removing `break-me`. Expect the card to show OK.
- [ ] **Step 5:** Run the full API suite with `php -d memory_limit=2G vendor/bin/pest`, and on the web run typecheck, lint and build. Expect all to pass. Report the counts.
