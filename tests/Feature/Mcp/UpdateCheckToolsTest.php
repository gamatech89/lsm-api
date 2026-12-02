<?php

use App\Mcp\Servers\LsmServer;
use App\Mcp\Tools\BulkWpActionTool;
use App\Mcp\Tools\WpUpdateCoreTool;
use App\Mcp\Tools\WpUpdatePluginsTool;
use App\Models\UpdateCheck;
use App\Models\User;
use App\Services\UpdateCheck\UpdateCheckSummary;
use App\Support\UrlGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Fake client site for the MCP tools. After an update ran, $state['broken']
 * makes the homepage answer with the WordPress error page.
 */
function fakeMcpSite(array &$state): void
{
    Http::fake(function (Request $r) use (&$state) {
        $path = parse_url($r->url(), PHP_URL_PATH) ?: '/';

        if (str_contains($path, '/wp-json/lsm/v1/updates/plugins')) {
            $state['updated'] = true;

            return Http::response(['success' => true, 'data' => ['updated' => ['Imagify'], 'failed' => []]]);
        }
        if (str_contains($path, '/wp-json/lsm/v1/updates/core')) {
            $state['updated'] = true;

            return Http::response(['success' => true, 'data' => ['version' => '7.1']]);
        }
        if (str_contains($path, '/wp-json/lsm/v1/errors/list')) {
            return Http::response(['success' => true, 'data' => []]);
        }
        if (str_contains($path, '/wp-json/lsm/v1/activity/list')) {
            return Http::response(['success' => true, 'activity' => []]);
        }
        if ($path === '/wp-login.php') {
            return Http::response('<html><form id="loginform"><input name="log"></form></html>', 200);
        }
        if ($path === '/wp-admin/') {
            return Http::response('', 302, ['Location' => 'https://client.example.com/wp-login.php']);
        }
        if (! empty($state['updated']) && ! empty($state['broken'])) {
            return Http::response('<html><body id="error-page">There has been a critical error on this website.</body></html>', 500);
        }

        return Http::response('<html><head><title>Start</title></head><body>' . str_repeat('Inhalt ', 200) . '</body></html>', 200);
    });
}

beforeEach(function () {
    Sleep::fake();
    Http::preventStrayRequests();
    UrlGuard::resolveUsing(fn () => ['93.184.216.34']);
    $this->p = hardeningProject();
    $this->p->forceFill(['check_pages' => ['/']])->save();
});

afterEach(function () {
    UrlGuard::resolveUsing(null);
});

test('wp-update-plugins answer contains the verdict', function () {
    $state = [];
    fakeMcpSite($state);
    $admin = actingWithScopes(User::factory()->create(['role' => 'admin']), ['mcp:wp']);

    LsmServer::actingAs($admin)->tool(WpUpdatePluginsTool::class, ['project_id' => $this->p->id])
        ->assertOk()
        ->assertSee('Plugins Updated Successfully')
        ->assertSee('Site check after the update: OK');

    $check = UpdateCheck::where('project_id', $this->p->id)->first();
    expect($check->trigger)->toBe('ai')
        ->and($check->action)->toBe('plugins_all')
        ->and($check->user_id)->toBe($admin->id)
        ->and($check->status)->toBe('ok');
});

test('a broken site is reported as BROKEN with its findings', function () {
    $state = ['broken' => true];
    fakeMcpSite($state);
    $admin = actingWithScopes(User::factory()->create(['role' => 'admin']), ['mcp:wp']);

    LsmServer::actingAs($admin)->tool(WpUpdateCoreTool::class, ['project_id' => $this->p->id])
        ->assertOk()
        ->assertSee('Site check after the update: BROKEN')
        ->assertSee('Homepage: WordPress error page (was a normal page before the update)');

    expect(UpdateCheck::first()->action)->toBe('core');
});

test('bulk update-plugins checks every project', function () {
    $state = [];
    fakeMcpSite($state);
    $q = hardeningProject();
    $q->forceFill(['check_pages' => ['/']])->save();
    $admin = actingWithScopes(User::factory()->create(['role' => 'admin']), ['mcp:wp-destructive']);

    LsmServer::actingAs($admin)->tool(BulkWpActionTool::class, ['action' => 'update-plugins', 'mode' => 'specific', 'project_ids' => [$this->p->id, $q->id]])
        ->assertOk()
        ->assertSee('(check: ok)');

    expect(UpdateCheck::count())->toBe(2)->and(UpdateCheck::pluck('trigger')->unique()->all())->toBe(['ai']);
});

test('bulk lists a broken project under failed', function () {
    $state = ['broken' => true];
    fakeMcpSite($state);
    $admin = actingWithScopes(User::factory()->create(['role' => 'admin']), ['mcp:wp-destructive']);

    LsmServer::actingAs($admin)->tool(BulkWpActionTool::class, ['action' => 'update-plugins', 'mode' => 'specific', 'project_ids' => [$this->p->id]])
        ->assertOk()
        ->assertSee("{$this->p->name}: site check BROKEN");
});

test('bulk skips the site check for projects that are not connected', function () {
    $state = [];
    fakeMcpSite($state);
    $offline = \App\Models\Project::factory()->create(['url' => 'https://offline.example.com', 'health_check_secret' => null]);
    $admin = actingWithScopes(User::factory()->create(['role' => 'admin']), ['mcp:wp-destructive']);

    LsmServer::actingAs($admin)->tool(BulkWpActionTool::class, ['action' => 'update-plugins', 'mode' => 'specific', 'project_ids' => [$offline->id]])
        ->assertOk();

    expect(UpdateCheck::count())->toBe(0);
});

test('bulk clear-cache runs no site check', function () {
    Http::fake(['*' => Http::response(['success' => true, 'data' => []])]);
    $admin = actingWithScopes(User::factory()->create(['role' => 'admin']), ['mcp:wp-destructive']);

    LsmServer::actingAs($admin)->tool(BulkWpActionTool::class, ['action' => 'clear-cache', 'mode' => 'specific', 'project_ids' => [$this->p->id]])
        ->assertOk();

    expect(UpdateCheck::count())->toBe(0);
});

test('the summary lists broken findings first, at most 8, and the reason when failed', function () {
    $findings = [];
    foreach (range(1, 6) as $i) {
        $findings[] = ['target' => "/w{$i}/", 'level' => 'warning', 'rule' => 'title_changed', 'text' => "/w{$i}/: title changed"];
    }
    $findings[] = ['target' => '/', 'level' => 'broken', 'rule' => 'error_page', 'text' => 'Homepage: WordPress error page'];
    foreach (range(1, 3) as $i) {
        $findings[] = ['target' => "/b{$i}/", 'level' => 'blocked', 'rule' => 'blocked', 'text' => "/b{$i}/: could not check this page"];
    }
    $check = new UpdateCheck(['status' => 'broken', 'findings' => $findings]);

    $md = UpdateCheckSummary::markdown($check);
    $lines = array_values(array_filter(explode("\n", $md), fn ($l) => str_starts_with($l, '- ')));

    expect($md)->toStartWith('**Site check after the update: BROKEN**')
        ->and($lines)->toHaveCount(8)
        ->and($lines[0])->toBe('- Homepage: WordPress error page');

    $failed = new UpdateCheck(['status' => 'failed', 'findings' => [], 'reason' => 'Check could not run: boom']);
    expect(UpdateCheckSummary::markdown($failed))->toContain('Could not check')->toContain('Reason: Check could not run: boom');

    expect(UpdateCheckSummary::markdown(new UpdateCheck(['status' => 'warning', 'findings' => []])))->toContain('Have a look');
});
