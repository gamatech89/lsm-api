# Check after every update: does the site still work? (MS1, group 1)

Date: 30 Nov 2026. Roadmap: MS1 "Automatic plugin updates with a check after every update", group 1 (19 h).
Repos: lsm-api (most of it), lsm-web (result view), lsm-wp (nothing in this group; see "Later").

## Intent

MS1 makes plugins update by themselves. That is only safe if LSM can tell, right after an
update, whether the site still works, so a broken site is caught by us and not by the client.
In September a client site was down for 3 days after an "Update all plugins" run: a plugin was
left half-installed, the cached homepage still looked fine, and LSM showed "online".

This group builds the technical check: it loads the site the way a visitor does, past every cache,
and decides "OK", "have a look" or "broken". Later groups build on it: screenshots (group 2),
undo (group 3), schedules (group 4) and alerts (group 5).

## Goals (the four roadmap tasks)

1. After an update, load the homepage and the key pages fresh, past the cache. Look for error pages,
   the WordPress "critical error" page, PHP error text and empty or cut-off pages, not just the status code.
2. Key pages are picked by themselves (homepage, contact, a few menu pages) and can be changed per project.
3. Also check the WordPress login page, that the admin area still starts, and new PHP errors since the update.
4. The same check runs after every update. Today that means from the app (one plugin, all plugins,
   a theme, WordPress core) and from the AI assistant. Automatic updates (group 4) will call the same code.

## Non-goals (later groups)

- Screenshots and visual comparison (group 2).
- Undo, and updating plugins one by one (group 3). This group does keep the check callable for a single update.
- Schedules and automatic updates (group 4).
- Alert emails and reports (group 5). Here everyone on the project sees the latest result on the Plugins, Themes or Core tab (it updates live while a check runs), and a "broken" result sends an in-app alert to the project team (admins, managers, developers), except the person who ran the update. Added 30 Nov at the user's request: "we need to see all other persons". A project can switch the alert off (`notification_preferences.triggers.update_broken.enabled = false`).

## Anti-goals (a failure even if it "works")

- **False alarms.** If "broken" shows up for sites that are fine, people learn to ignore it.
  A page that was already broken before the update is not blamed on the update.
- **Logging in to client sites.** Some security plugins email the client on every admin login, so no SSO login is used for checking.
- **Needing a fleet-wide plugin release** for the first version. Everything here works with the plugin the sites already run (2.10.x).
- **Making updates much slower.** The check adds well under a minute in the normal case.

## Constraints found in the code

- **No queue worker.** Background work runs from the cron scheduler, and scheduled jobs have been
  killed since 23 Sep (MS0 J1). So for manual updates the check runs inside the user's requests, not in a background job.
- **Time limits.** The web app waits 130 s for an update (U5) and the API waits 120 s for the plugin.
  The API's PHP limit is 600 s; the web server's proxy limit is unknown but at least 120 s.
  So no single request should go far beyond today's update length.
- **Caches.** The client sites use page caches (e.g. WP Rocket) and sometimes a CDN.
  A random query parameter plus `Cache-Control: no-cache` gets past them.
- **German sites.** The check can't rely on English error text.
  WordPress error pages carry `<body id="error-page">` in every language, so that is the main marker.
- **Hidden logins.** Some sites hide `wp-login.php` (e.g. WPS Hide Login). That is why every page is compared with its state before the update.
- **PHP errors.** The plugin keeps them in a list with a hash, a count and a last-seen time in the site's local time.
  Comparing the list before and after (new hashes, higher counts) avoids time-zone problems.

## Approaches considered

| | How | Good | Bad |
|---|---|---|---|
| **A. LSM checks from outside** (picked) | The API fetches the pages before and after the update itself | Sees what visitors see (CDN, SSL, cache); works even when the site's PHP is completely broken; changes need no plugin release; one place for every caller | Can't undo by itself when the site's PHP is completely dead; can't see the logged-in admin |
| B. The plugin checks itself | After updating, the plugin requests its own pages from the server it runs on ("loopback") | Can react inside the same request, even if the next request would crash | Loopback is blocked or broken on many shared hosts; it doesn't see the CDN or SSL; every change is a fleet-wide release |
| C. Both | A as the judge, plus a quick plugin self-check after each plugin for the undo safety net | Best coverage | More work, needs a plugin release |

**Picked: A now.** The plugin half of C comes with undo in group 3, where it is needed. A works with
today's plugin, sees the site as visitors do, and gives AI and automatic updates the same check.

## Design

### Flow

Each check is one stored record with three steps:

1. **Before (baseline):** take a snapshot of the key pages, login, admin and the PHP error list. This takes about 5–15 s, with pages fetched in parallel.
2. **Update:** the existing update call, unchanged (plugin, all plugins, theme or core). Its result is attached to the record.
3. **After:** fetch the same things fresh and compare. If anything looks broken, wait 10 s and check once more
   with a 45 s timeout, so a short hiccup isn't reported. Examples: WordPress still in its own maintenance mode, or a
   cache plugin rebuilding its cache, where the first load took over 20 s on fittagspause.de during the 30 Nov WP Rocket run.
   This step takes about 5–30 s, and up to about 75 s with the retry.

- **Web app:** runs the three steps as three requests, so no request runs much longer than today
  and the screen can say "Checking the site…".
- **AI assistant and later automatic updates:** call one method that runs all three steps in the same PHP process.

If the before step fails completely (site unreachable), the update still runs and the after step is
judged on its own. The record notes "no baseline".

**When the update doesn't report back** (the API gives up after 120 s, or the request fails), the
plugin may still be working: "Update all" keeps running in the background and holds its 15-minute lock.
Checking at once would report false "broken" results on exactly the big batches. So the after step:

1. **Waits for the plugin's own "finished" entry.** The plugin's activity log gets a `plugins_updated`
   entry when "Update all" finishes, and `core_updated` for core. The after step looks for an entry newer
   than the before step, every 10 s for up to 90 s. Single plugin and theme updates log no such entry, so it waits 30 s for those.
2. **Then checks anyway.** A crashed update is the most dangerous case, so it must not go unchecked.
   - If the pages look broken, the verdict is `broken`, with the note "the update did not report back".
   - If they look fine, the verdict is the normal one, with the same note.
   - The card offers "Check again".
3. **Takes the update result from the activity entry** when one appeared (counts of updated and failed plugins).

### Which pages

- **Per project setting `check_pages`:** a list of up to 6 paths, always including `/`.
- **When empty, they are picked automatically on the first check and saved:**
  - homepage;
  - the first same-host link whose path or text matches `kontakt|contact|impressum`;
  - up to 3 more same-host links from the page's `<nav>` or `<header>`;
  - skipping anchors, files (pdf, jpg …), `wp-admin`, `wp-login`, `?`-only links and `tel:` / `mailto:` links.
- **The list can be changed** in the project's settings in the app.
- **Fixed extra checks** (not editable):
  - `/wp-login.php`;
  - `/wp-admin/`, requested logged out: a working admin area answers with a redirect to the login page, and a plugin that crashes on load answers 500.

### What a page check looks at

Every request:
- adds `?lsm_check=<random>` and sends `Cache-Control: no-cache` and `Pragma: no-cache`;
- uses a 15 s timeout, follows at most 3 redirects, and sends no cookies.

**Broken** (any one is enough):
- the server answers 500 or more, doesn't answer, or times out;
- the body contains `id="error-page"` (any WordPress error page, in every language);
- the body contains the critical-error text in English or German, `Fatal error`, `Parse error` or `Error establishing a database connection`;
- the body contains "Briefly unavailable for scheduled maintenance", i.e. an update left the site stuck in maintenance mode;
- the page was a normal page before (2xx) and is now 4xx, or now redirects to another host;
- the body is under 512 bytes, or under 30 % of its size before, or HTML without `</html>`.

**Have a look** (warning):
- `<title>` changed;
- size changed by more than 50 %;
- PHP `Warning:` or `Notice:` text appears in the page;
- the answer took over 8 s, and more than three times as long as before;
- new PHP errors in the plugin's error list, counted this way:
  - **a fatal or parse error:** counts when its hash is new, or when its count went up;
  - **a warning or notice:** counts only when its hash is new *and* it comes from a plugin (or the theme) that was just updated (`plugin_slug`).

    Old warnings that recur on every page, and the check's own page loads raising their counts,
    would otherwise make almost every check yellow. The plugin keeps only the newest 100 errors,
    so an old warning can drop out and come back looking new; the second condition stops that too.

**Login:**
- a "login form" is a 200 answer containing `name="log"` or `id="loginform"`;
- broken if there was a login form before and now there is an error page or 500;
- if the login page was hidden (404) before, the same 404 after counts as OK.

**Admin, logged out:**
- broken if it was a redirect or 200 before and is now 500 or an error page.

**Comparison rules:**
- **A page with a real error both before and after** (500 or an error page, failing the same way) is a
  finding of its own level, `known`, shown in grey as "already like this before the update". It makes
  the verdict at most `warning`, because someone should look at it, but never `broken`. It wasn't
  caused by the update, and undo and alerts (groups 3 and 5) react only to `broken`.
- **A page that blocks our checker** (401, 403, 429, or a firewall or CDN challenge page,
  e.g. Cloudflare "Just a moment…") is marked "could not check this page (the site blocks the checker)"
  and gives no finding. This holds both when it blocks before and after, and when it starts blocking only after the
  update: our own before-requests can trip a rate limit. On 30 Nov, `wp-login.php` answered 200 and then 429 a few seconds later.
  Blocked is never `broken`. If *every* page and the login are blocked like that, the verdict is `failed`
  ("could not check") with that reason, not green and not red.
- **Other one-off oddities** that were the same before and after (a missing `</html>` from a minifier, `Warning:` text in the theme) give no finding.
- **When there is no baseline,** the "broken" rules apply on their own and the comparison rules are skipped.

### Verdict

- `ok`: no findings.
- `warning`: only "have a look" and `known` findings.
- `broken`: at least one "broken" finding after the retry.
- `failed`: the check itself could not run (for example the API lost its connection), or the site
  blocks the checker everywhere. Shown as "could not check", with the reason.

Every finding names the page, the rule and a short German-safe English text, for example
"Homepage: WordPress error page (was a normal page before the update)".

### Storage

New table `update_checks`:

| Column | Contents |
|---|---|
| `id` | |
| `project_id` | |
| `user_id` | nullable; empty for automatic updates |
| `trigger` | `app`, `ai` or `auto` |
| `action` | `plugins_all`, `plugin`, `theme` or `core` |
| `target` | slug or null |
| `status` | `running`, `ok`, `warning`, `broken` or `failed` |
| `before` | json: per page status, size, title, flags; login; admin; PHP error counts |
| `after` | json, same shape |
| `findings` | json list |
| `update_result` | json, a summary of what the plugin returned |
| `started_at`, `finished_at`, timestamps | |

Records are kept for 90 days and pruned by `model:prune`, like `uptime_checks`.

Also new: `projects.check_pages`, a json list of paths, nullable.

### API

- `POST /api/v1/projects/{project}/update-checks` with `{action, target?}` runs the before step and returns the record. Policy: `update` on the project.
- The existing update endpoints accept an optional `update_check_id` and store the plugin's answer on
  that record themselves. There is no separate endpoint for handing over the result, so the web app
  can't forge it. If the update request fails, the record keeps "no result", and the after step handles that (see Flow).
- `POST /api/v1/projects/{project}/update-checks/{check}/finish` runs the after step and returns the record with its verdict.
- `GET /api/v1/projects/{project}/update-checks` returns the latest 20 records.
- `PUT /api/v1/projects/{project}/check-pages` sets the page list (paths only, same host, at most 6).

**Service:**
- `App\Services\UpdateCheck\UpdateCheckService` with `start()`, `finish()` and `around(callable $update)`.
- Page fetching and rules live in a separate class (`PageProbe`), so group 3 can run a quick homepage-only check after each single plugin.

**Callers:**
- **App, via `LsmController`:**
  - `updateAllPlugins`, `updatePlugin`, `updateTheme` and `updateCore` accept `update_check_id`;
  - the web app always sends one.
- **AI, MCP tools:**
  - `WpUpdatePluginsTool` and `WpUpdateCoreTool` use `around()`;
  - `BulkWpActionTool` with `update-plugins` does the same per project;
  - the tool's answer includes the verdict and findings;
  - the in-app AI assistant goes through the same tools.
- **Automatic (group 4):** uses `around()`.

### What the user sees (web)

After clicking "Update all plugins" (or updating one plugin, a theme or core), the existing button
spinner stays on, with the steps shown as text: "Checking the site before the update… Updating…
Checking the site after the update…". Then a result card appears in the section that started the update.
That is the Plugins section for plugins, `ThemesSection` for themes and `CoreSection` for core; all three use one shared card component:

```
 Site check after "Update all plugins" · 30 Nov 14:32 · by Kübra
 ● Broken: the site has a problem since the update
   ✗ Homepage          WordPress error page (normal page before the update)
   ✗ /kontakt/         WordPress error page (normal page before the update)
   ✓ /leistungen/      OK
   ✓ Login page        OK
   ! PHP errors        1 new fatal error in plugin "imagify"
   Updated: Imagify 2.3.2 → 2.3.3, Yoast SEO 25.0 → 25.1
   [Open site]  [Check again]  [History]
```

- **OK:** shows a green one-line card that can be expanded.
- **Warning:** shows as yellow.
- **History:** lists the last 20 checks.
- **Check again:** runs only the after step again.
- **Project settings:** show the page list with "add / remove" and "pick again automatically".

### Tests

- **`PageProbe` rules:** one test per rule, using Http::fake responses. Cases:
  - the German critical-error page;
  - `id="error-page"`;
  - the maintenance text;
  - empty and cut-off pages;
  - a 4xx that was 2xx before;
  - a hidden login that stays 404;
  - "already broken before".
- **Page picking:**
  - finds a contact page;
  - skips files, anchors and other hosts;
  - respects the maximum of 6 paths.
- **Service:**
  - one test each for the before, update and after steps;
  - the retry turns a one-off error into OK;
  - no baseline still gives a verdict;
  - the failed status.
- **Endpoints:** policy (a viewer can't start a check), the record's shape, and that the update endpoints store their result on the record.
- **MCP tools:** the answer contains the verdict.
- **Web:** typecheck, lint and build (lsm-web has no test runner), plus a manual run on the local WordPress (scratchpad `wp-smoke`) with a plugin that breaks on purpose.

## Left to the builder

- Exact class layout inside `App\Services\UpdateCheck`.
- HTML parsing details: DOMDocument, with errors suppressed.
- How the result card fits the current PluginsSection layout.
- Wording of the finding texts within the meaning above.

## Later (other groups, not built here)

- Group 3: a plugin endpoint for a quick self-check after each single plugin, and a logged-in admin
  dashboard check done inside the plugin (no login session leaves the site), then undo.
- Group 5: emailing "broken" results.

## Calls I made (for the reader to check)

1. LSM checks from outside (A). The plugin part waits for group 3.
2. Three short requests from the web app instead of one long one, because of the time limits.
3. The admin area is checked logged out only (redirect versus 500). The logged-in check comes with the plugin in group 3.
4. Core and theme updates from the app get the same check, since it is the same code path.
5. The update result is stored by the API from the update request itself, so the web app can't forge it.
6. At most 6 key pages per site, picked automatically and saved, then editable.
7. One retry after 10 s before "broken" is reported.
8. Records are kept for 90 days.
9. A problem that was already there before the update is grey (`known`). It makes the result yellow at most, never red.
10. A site that blocks our checker everywhere is "could not check", not green.
11. When the update doesn't report back, the check first waits up to 90 s for the plugin's "finished" log entry, then checks anyway.
12. PHP errors count when they are new fatal errors, or new warnings from the plugin that was just updated. Old recurring warnings don't count.
