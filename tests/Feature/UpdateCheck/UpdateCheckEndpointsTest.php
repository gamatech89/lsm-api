<?php

use App\Models\UpdateCheck;
use App\Support\UrlGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

function fakeHealthySite(): void
{
    Http::fake([
        'client.example.com/wp-json/lsm/v1/errors/list*' => Http::response(['success' => true, 'data' => []]),
        'client.example.com/wp-json/lsm/v1/activity/list*' => Http::response(['success' => true, 'activity' => []]),
        'client.example.com/wp-login.php*' => Http::response('<html><form id="loginform"><input name="log"></form></html>', 200),
        'client.example.com/wp-admin/*' => Http::response('', 302, ['Location' => 'https://client.example.com/wp-login.php']),
        'client.example.com/*' => Http::response('<html><head><title>Start</title></head><body>' . str_repeat('Inhalt ', 200) . '</body></html>', 200),
    ]);
}

beforeEach(function () {
    Sleep::fake();
    Http::preventStrayRequests();
    UrlGuard::resolveUsing(fn () => ['93.184.216.34']);
    fakeHealthySite();

    $this->p = hardeningProject();
    $this->p->forceFill(['check_pages' => ['/']])->save();
    $this->manager = hardeningUser('manager');
    $this->p->managers()->attach($this->manager->id);
    $this->admin = hardeningUser('admin');
    $this->viewer = hardeningUser('viewer');
    $this->url = "/api/v1/projects/{$this->p->id}/update-checks";
});

afterEach(function () {
    UrlGuard::resolveUsing(null);
});

test('a viewer cannot start a check', function () {
    $this->actingAs($this->viewer)->postJson($this->url, ['action' => 'plugins_all'])->assertForbidden();
    expect(UpdateCheck::count())->toBe(0);
});

test('a manager of another project cannot start a check', function () {
    $other = hardeningUser('manager');
    $this->actingAs($other)->postJson($this->url, ['action' => 'plugins_all'])->assertForbidden();
});

test('start returns a running record with targets', function () {
    $this->actingAs($this->manager)->postJson($this->url, ['action' => 'plugin', 'target' => 'imagify'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'running')
        ->assertJsonPath('data.trigger', 'app')
        ->assertJsonPath('data.action', 'plugin')
        ->assertJsonPath('data.target', 'imagify')
        ->assertJsonPath('data.waiting', false)
        ->assertJsonPath('data.user.id', $this->manager->id)
        ->assertJsonPath('data.targets.0', ['target' => '/', 'label' => 'Homepage', 'state' => 'unchecked'])
        ->assertJsonStructure(['data' => ['id', 'project_id', 'reason', 'notes', 'findings', 'update_result', 'started_at', 'finished_at', 'targets' => [['target', 'label', 'state']]]]);
});

test('action must be valid and plugin and theme need a target', function () {
    $this->actingAs($this->manager)->postJson($this->url, ['action' => 'everything'])->assertStatus(422);
    $this->actingAs($this->manager)->postJson($this->url, ['action' => 'theme'])->assertStatus(422);
    $this->actingAs($this->manager)->postJson($this->url, ['action' => 'core'])->assertCreated();
});

test('finish returns the verdict and per-target states', function () {
    $id = $this->actingAs($this->manager)->postJson($this->url, ['action' => 'core'])->json('data.id');
    app(\App\Services\UpdateCheck\UpdateCheckService::class)->recordUpdateResult(UpdateCheck::find($id), ['version' => '7.1'], 3.0);

    $this->actingAs($this->manager)->postJson("{$this->url}/{$id}/finish")
        ->assertOk()
        ->assertJsonPath('data.status', 'ok')
        ->assertJsonPath('data.targets', [
            ['target' => '/', 'label' => 'Homepage', 'state' => 'ok'],
            ['target' => 'login', 'label' => 'Login page', 'state' => 'ok'],
            ['target' => 'admin', 'label' => 'Admin area', 'state' => 'ok'],
        ]);
});

test('finish says waiting while the update has not reported back', function () {
    $id = $this->actingAs($this->manager)->postJson($this->url, ['action' => 'plugins_all'])->json('data.id');

    $this->actingAs($this->manager)->postJson("{$this->url}/{$id}/finish")
        ->assertOk()->assertJsonPath('data.status', 'running')->assertJsonPath('data.waiting', true);
});

test('check again reruns a finished check', function () {
    $id = $this->actingAs($this->manager)->postJson($this->url, ['action' => 'core'])->json('data.id');
    UpdateCheck::find($id)->update(['status' => 'broken', 'finished_at' => now(), 'update_result' => ['answered' => true]]);

    $this->actingAs($this->manager)->postJson("{$this->url}/{$id}/finish", ['again' => true])
        ->assertOk()->assertJsonPath('data.status', 'ok');
});

test('a viewer cannot finish a check', function () {
    $id = $this->actingAs($this->manager)->postJson($this->url, ['action' => 'core'])->json('data.id');

    $this->actingAs($this->viewer)->postJson("{$this->url}/{$id}/finish")->assertForbidden();
});

test('a check from another project is not found', function () {
    $id = $this->actingAs($this->manager)->postJson($this->url, ['action' => 'core'])->json('data.id');
    $other = hardeningProject(['url' => 'https://other.example.com']);

    $this->actingAs($this->admin)->postJson("/api/v1/projects/{$other->id}/update-checks/{$id}/finish")->assertNotFound();
});

test('running checks older than 30 minutes are closed when the history is read', function () {
    $old = UpdateCheck::create(['project_id' => $this->p->id, 'trigger' => 'app', 'action' => 'core', 'status' => 'running', 'started_at' => now()->subMinutes(31)]);
    $fresh = UpdateCheck::create(['project_id' => $this->p->id, 'trigger' => 'app', 'action' => 'core', 'status' => 'running', 'started_at' => now()->subMinutes(5)]);

    $this->actingAs($this->manager)->getJson($this->url)->assertOk();

    expect($old->fresh()->status)->toBe('failed')
        ->and($old->fresh()->reason)->toContain('not finished')
        ->and($fresh->fresh()->status)->toBe('running');
});

test('stop_waiting is passed to the service', function () {
    $id = $this->actingAs($this->manager)->postJson($this->url, ['action' => 'plugins_all'])->json('data.id');

    $this->actingAs($this->manager)->postJson("{$this->url}/{$id}/finish", ['stop_waiting' => true])
        ->assertOk()->assertJsonPath('data.status', 'ok')->assertJsonPath('data.waiting', false);
});

test('history lists the latest 20, newest first', function () {
    foreach (range(1, 25) as $i) {
        UpdateCheck::create(['project_id' => $this->p->id, 'trigger' => 'app', 'action' => 'plugins_all', 'status' => 'ok'])
            ->forceFill(['created_at' => now()->subMinutes(30 - $i)])->save();
    }

    $res = $this->actingAs($this->manager)->getJson($this->url)->assertOk()->assertJsonCount(20, 'data');
    $times = collect($res->json('data'))->pluck('id')->all();
    expect($times)->toBe(collect($times)->sortDesc()->values()->all());
});

test('check pages: paths only, same host, at most 6, home first', function () {
    $url = "/api/v1/projects/{$this->p->id}/check-pages";

    $this->actingAs($this->manager)->putJson($url, ['pages' => ['/kontakt/', 'https://www.client.example.com/team/', '/kontakt/']])
        ->assertOk()->assertJsonPath('check_pages', ['/', '/kontakt/', '/team/']);
    expect($this->p->fresh()->check_pages)->toBe(['/', '/kontakt/', '/team/']);

    $this->actingAs($this->manager)->putJson($url, ['pages' => ['https://evil.example/x']])->assertStatus(422);
    $this->actingAs($this->manager)->putJson($url, ['pages' => ['kontakt']])->assertStatus(422);
    $this->actingAs($this->manager)->putJson($url, ['pages' => ['/../etc/']])->assertStatus(422);
    $this->actingAs($this->manager)->putJson($url, ['pages' => array_fill(0, 7, '/a/')])->assertStatus(422);
    $this->actingAs($this->manager)->putJson($url, ['pages' => ['/a/', '/b/', '/c/', '/d/', '/e/', '/f/']])->assertStatus(422); // 7 with "/"
    $this->actingAs($this->viewer)->putJson($url, ['pages' => ['/a/']])->assertForbidden();

    $this->actingAs($this->manager)->putJson($url, ['pages' => []])->assertOk()->assertJsonPath('check_pages', null);
    expect($this->p->fresh()->check_pages)->toBeNull();
});

test('the project resource exposes check_pages', function () {
    $this->actingAs($this->admin)->getJson("/api/v1/projects/{$this->p->id}")
        ->assertOk()->assertJsonPath('data.check_pages', ['/']);
});
