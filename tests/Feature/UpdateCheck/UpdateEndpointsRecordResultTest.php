<?php

use App\Models\UpdateCheck;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->p = hardeningProject();
    $this->manager = hardeningUser('manager');
    $this->p->managers()->attach($this->manager->id);
    $this->admin = hardeningUser('admin');
    $this->check = UpdateCheck::create(['project_id' => $this->p->id, 'trigger' => 'app', 'action' => 'plugins_all', 'status' => 'running']);
    $this->base = "/api/v1/projects/{$this->p->id}/lsm";
});

test('update-all stores the plugin answer on the check', function () {
    Http::fake(['client.example.com/wp-json/lsm/v1/updates/plugins' => Http::response(['success' => true, 'data' => ['updated' => ['imagify'], 'failed' => []]])]);

    $this->actingAs($this->manager)->postJson("{$this->base}/update-all-plugins", ['update_check_id' => $this->check->id])
        ->assertOk()->assertJson(['updated' => ['imagify'], 'failed' => []]);

    expect($this->check->fresh()->update_result)->toMatchArray(['answered' => true, 'updated' => ['imagify'], 'failed' => []])
        ->and($this->check->fresh()->update_result)->toHaveKeys(['seconds', 'recorded_at']);
});

test('single plugin, theme and core updates store their answer too', function () {
    Http::fake([
        'client.example.com/wp-json/lsm/v1/plugins/update' => Http::response(['success' => true, 'message' => 'Plugin updated to version 2.3.3', 'new_version' => '2.3.3']),
        'client.example.com/wp-json/lsm/v1/themes/update' => Http::response(['success' => true, 'message' => 'Theme updated']),
        'client.example.com/wp-json/lsm/v1/updates/core' => Http::response(['success' => true, 'data' => ['version' => '7.1']]),
    ]);
    $plugin = UpdateCheck::create(['project_id' => $this->p->id, 'trigger' => 'app', 'action' => 'plugin', 'target' => 'imagify', 'status' => 'running']);
    $theme = UpdateCheck::create(['project_id' => $this->p->id, 'trigger' => 'app', 'action' => 'theme', 'target' => 'astra', 'status' => 'running']);
    $core = UpdateCheck::create(['project_id' => $this->p->id, 'trigger' => 'app', 'action' => 'core', 'status' => 'running']);

    $this->actingAs($this->manager)->postJson("{$this->base}/update-plugin", ['slug' => 'imagify', 'update_check_id' => $plugin->id])->assertOk();
    $this->actingAs($this->manager)->postJson("{$this->base}/update-theme", ['slug' => 'astra', 'update_check_id' => $theme->id])->assertOk();
    $this->actingAs($this->manager)->postJson("{$this->base}/update-core", ['update_check_id' => $core->id])->assertOk();

    expect($plugin->fresh()->update_result['new_version'])->toBe('2.3.3')
        ->and($theme->fresh()->update_result['message'])->toBe('Theme updated')
        ->and($core->fresh()->update_result['version'])->toBe('7.1');
});

test('a failed update stores answered false', function () {
    Http::fake(['client.example.com/wp-json/lsm/v1/plugins/update' => Http::response('nope', 500)]);

    $this->actingAs($this->manager)->postJson("{$this->base}/update-plugin", ['slug' => 'imagify', 'update_check_id' => $this->check->id])
        ->assertStatus(500);

    expect($this->check->fresh()->update_result['answered'])->toBeFalse();
});

test('a check from another project is rejected and left alone', function () {
    $other = hardeningProject(['url' => 'https://other.example.com']);
    $otherCheck = UpdateCheck::create(['project_id' => $other->id, 'trigger' => 'app', 'action' => 'core', 'status' => 'running']);
    Http::fake();

    $this->actingAs($this->admin)->postJson("{$this->base}/update-core", ['update_check_id' => $otherCheck->id])->assertStatus(422);

    expect($otherCheck->fresh()->update_result)->toBeNull();
    Http::assertNothingSent();
});

test('a finished check is rejected', function () {
    $this->check->update(['status' => 'ok']);
    Http::fake();

    $this->actingAs($this->manager)->postJson("{$this->base}/update-theme", ['slug' => 'astra', 'update_check_id' => $this->check->id])
        ->assertStatus(422);
    Http::assertNothingSent();
});

test('without a check id the endpoints work as before', function () {
    Http::fake(['client.example.com/wp-json/lsm/v1/updates/plugins' => Http::response(['success' => true, 'data' => ['updated' => [], 'failed' => []]])]);

    $this->actingAs($this->manager)->postJson("{$this->base}/update-all-plugins")->assertOk()->assertJson(['updated' => []]);

    expect($this->check->fresh()->update_result)->toBeNull();
});
