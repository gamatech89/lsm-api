<?php

use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * U4: WordPress actions answered 200 with {error} when the plugin call failed, so
 * the app showed "done". They now answer 502 with the reason in plain words, and so
 * does the WordPress login (SSO): on 1 Dec procfit.at's firewall refused it with a
 * 503 page and the team only saw "SSO login failed".
 */
beforeEach(function () {
    $this->admin = hardeningUser('admin');
    $this->project = hardeningProject();
});

function lsmPost(string $path)
{
    return test()->actingAs(test()->admin)->postJson('/api/v1/projects/' . test()->project->id . '/lsm/' . $path);
}

test('a firewall page instead of the plugin fails the action with that reason', function () {
    Http::fake(['*' => Http::response('<html><title>503 Service Unavailable</title></html>', 503)]);

    lsmPost('enable-maintenance')
        ->assertStatus(502)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', "Failed to enable maintenance mode: the site's firewall or bot protection blocked the request (HTTP 503).");
});

test('a site that does not answer in time says so', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds')]);

    lsmPost('emergency-recovery')
        ->assertStatus(502)
        ->assertJsonPath('message', 'Failed to execute emergency recovery: the site did not answer in time.');
});

test('an error the plugin itself reports is passed on', function () {
    Http::fake(['*' => Http::response(['success' => false, 'message' => 'Maintenance mode is already active'], 200)]);

    lsmPost('enable-maintenance')
        ->assertStatus(502)
        ->assertJsonPath('message', 'Failed to enable maintenance mode: Maintenance mode is already active');
});

test('a rejected connection key is named', function () {
    Http::fake(['*' => Http::response(['code' => 'lsm_unauthorized', 'message' => 'Invalid API key', 'data' => ['status' => 401]], 401)]);

    lsmPost('update-core')
        ->assertStatus(502)
        ->assertJsonPath('message', "Failed to update core: the plugin rejected LSM's connection key (it may have been changed on the site).");
});

test('a working action still answers 200 with the plugin result', function () {
    Http::fake(['*' => Http::response(['success' => true, 'data' => ['enabled' => true]], 200)]);

    lsmPost('enable-maintenance')->assertOk()->assertJsonPath('enabled', true);
});

test('the WordPress login gives the reason when the site refuses it', function () {
    Http::fake(['*' => Http::response('<html><title>503 Service Unavailable</title></html>', 503)]);

    lsmPost('login-token')
        ->assertStatus(502)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', "WordPress login failed: the site's firewall or bot protection blocked the request (HTTP 503).");
});

test('the connection check explains a host page that answers instead of the plugin', function () {
    Http::fake(['*' => Http::response('<html><title>One moment, please...</title></html>', 200)]);

    test()->actingAs(test()->admin)->getJson('/api/v1/projects/' . test()->project->id . '/lsm/status')
        ->assertOk()
        ->assertJsonPath('connected', false)
        ->assertJsonPath('message', 'Cannot connect to LSM plugin: the site answered, but not our plugin: the host may be blocking LSM (bot protection or firewall).');
});
