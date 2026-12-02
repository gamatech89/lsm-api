<?php

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Http;

/**
 * M2: the "Check health" button read the plugin's answer without its {success, data}
 * envelope (so it wiped the PHP and WordPress versions), set the status from keys
 * the plugin never sends, and crashed with a 500 when the site answered with a page
 * that isn't JSON (8x in the production log), e.g. a host's bot-check page.
 */
function healthButtonProject(array $attrs = []): Project
{
    return Project::factory()->create(array_merge([
        'url' => 'https://site.example.com',
        'health_status' => 'online',
        'health_check_secret' => 'SECRET123',
        'wp_version' => '6.5',
        'php_version' => '8.1',
    ], $attrs));
}

function pressCheckHealth(Project $project)
{
    $admin = User::factory()->create(['role' => 'admin', 'two_factor_confirmed_at' => now()]);

    return test()->actingAs($admin)->postJson("/api/v1/projects/{$project->id}/check-health");
}

test('the button reads the versions inside the plugin envelope', function () {
    $project = healthButtonProject();
    Http::fake(['*' => Http::response(['success' => true, 'data' => [
        'wordpress' => ['version' => '6.8'], 'php' => ['version' => '8.2'], 'plugins' => ['outdated_count' => 9, 'list' => []],
    ]], 200)]);

    pressCheckHealth($project)->assertOk();

    $fresh = $project->fresh();
    expect($fresh->wp_version)->toBe('6.8')
        ->and($fresh->php_version)->toBe('8.2')
        ->and($fresh->outdated_plugins_count)->toBe(9)
        // The button only confirms the site works; outages and the rest belong to the uptime check.
        ->and($fresh->health_status)->toBe('online');
});

test('an answer without versions keeps the versions LSM already knows', function () {
    $project = healthButtonProject();
    Http::fake(['*' => Http::response(['success' => true, 'data' => ['plugins' => ['outdated_count' => 0, 'list' => []]]], 200)]);

    pressCheckHealth($project)->assertOk();

    expect($project->fresh()->wp_version)->toBe('6.5')
        ->and($project->fresh()->php_version)->toBe('8.1');
});

test('a page that is not our plugin answering gives a clear error, not a 500, and changes nothing', function () {
    $project = healthButtonProject(['health_status' => 'online']);
    Http::fake(['*' => Http::response('<html><title>One moment, please...</title>Please wait while your request is being verified...</html>', 200)]);

    pressCheckHealth($project)
        ->assertStatus(502)
        ->assertJsonPath('success', false)
        ->assertJsonFragment(['message' => 'The site answered, but not our plugin: the host may be blocking LSM (bot protection or firewall).']);

    $fresh = $project->fresh();
    expect($fresh->wp_version)->toBe('6.5')
        ->and($fresh->php_version)->toBe('8.1')
        ->and($fresh->health_status)->toBe('online');
});
