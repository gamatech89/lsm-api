<?php

use App\Models\Project;
use App\Models\User;
use App\Support\LsmPluginVersion;
use Illuminate\Support\Facades\Http;

/**
 * W11: every connected site records which version of our plugin it runs, so a plugin
 * release can be watched as it reaches the fleet. The version comes from the plugin's
 * /health payload (our entry in the plugin list). last_health_details is no place for it:
 * other checks overwrite that field every 30 minutes.
 */
function pluginHealthPayload(?string $lsmVersion = '2.10.1'): array
{
    $list = [['name' => 'Yoast SEO', 'version' => '25.1', 'active' => true]];
    if ($lsmVersion !== null) {
        $list[] = ['name' => 'Landeseiten Maintenance', 'version' => $lsmVersion, 'active' => true];
    }

    return [
        'success' => true,
        'data' => [
            'wordpress' => ['version' => '6.8'],
            'php' => ['version' => '8.2'],
            'plugins' => ['outdated_count' => 1, 'list' => $list],
        ],
    ];
}

function connectedProject(array $attrs = []): Project
{
    return Project::factory()->create(array_merge([
        'url' => 'https://site.example.com',
        'health_status' => 'online',
        'uptime_monitoring_enabled' => true,
        'health_check_secret' => 'SECRET123',
    ], $attrs));
}

test('reads our version from the plugin list, with or without the success/data envelope', function () {
    $payload = pluginHealthPayload('2.10.2');

    expect(LsmPluginVersion::fromHealth($payload))->toBe('2.10.2');
    expect(LsmPluginVersion::fromHealth($payload['data']))->toBe('2.10.2');
});

test('gives null when our plugin is not in the list or the payload is not a plugin payload', function () {
    expect(LsmPluginVersion::fromHealth(pluginHealthPayload(null)))->toBeNull();
    expect(LsmPluginVersion::fromHealth([]))->toBeNull();
    expect(LsmPluginVersion::fromHealth(null))->toBeNull();
    expect(LsmPluginVersion::fromHealth(['data' => ['plugins' => ['list' => 'not a list']]]))->toBeNull();
    expect(LsmPluginVersion::fromHealth(pluginHealthPayload(str_repeat('9', 40))))->toBeNull();
});

test('the uptime check stores the plugin version', function () {
    $project = connectedProject();
    Http::fake(['*' => Http::response(pluginHealthPayload('2.10.1'), 200)]);

    $this->artisan('sites:check-uptime');

    expect($project->fresh()->lsm_plugin_version)->toBe('2.10.1');
});

test('the deep health check stores the plugin version', function () {
    $project = connectedProject(['url' => 'http://site.example.com']);
    Http::fake([
        'site.example.com/wp-json/lsm/v1/health*' => Http::response(pluginHealthPayload('2.10.1'), 200),
        '*' => Http::response('ok', 200),
    ]);

    $this->artisan('projects:health-check --deep');

    expect($project->fresh()->lsm_plugin_version)->toBe('2.10.1');
});

test('the Check health button stores the plugin version', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $project = connectedProject();
    Http::fake(['*' => Http::response(pluginHealthPayload('2.10.1'), 200)]);

    $this->actingAs($admin)->postJson("/api/v1/projects/{$project->id}/check-health")->assertOk();

    expect($project->fresh()->lsm_plugin_version)->toBe('2.10.1');
});

test('a payload without our plugin keeps the last known version', function () {
    $project = connectedProject(['lsm_plugin_version' => '2.10.0']);
    Http::fake(['*' => Http::response(pluginHealthPayload(null), 200)]);

    $this->artisan('sites:check-uptime');

    expect($project->fresh()->lsm_plugin_version)->toBe('2.10.0');
});

test('the project resource exposes the plugin version', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $project = connectedProject(['lsm_plugin_version' => '2.10.1']);

    $this->actingAs($admin)
        ->getJson("/api/v1/projects/{$project->id}")
        ->assertOk()
        ->assertJsonPath('data.lsm_plugin_version', '2.10.1');
});
