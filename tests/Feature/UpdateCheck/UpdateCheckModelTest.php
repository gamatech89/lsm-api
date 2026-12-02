<?php

use App\Models\Project;
use App\Models\UpdateCheck;
use Illuminate\Console\Scheduling\Schedule;

test('an update check stores json columns as arrays', function () {
    $c = UpdateCheck::create([
        'project_id' => Project::factory()->create()->id,
        'trigger' => 'app',
        'action' => 'plugin',
        'target' => 'imagify',
        'status' => 'running',
        'before' => ['pages' => ['/' => ['status' => 200]]],
        'notes' => ['no_baseline'],
    ]);

    $fresh = $c->fresh();
    expect($fresh->before['pages']['/']['status'])->toBe(200)
        ->and($fresh->notes)->toBe(['no_baseline'])
        ->and($fresh->isRunning())->toBeTrue()
        ->and($fresh->project->id)->toBe($c->project_id);
});

test('records older than 90 days are prunable, newer ones are not', function () {
    $p = Project::factory()->create();
    $min = ['project_id' => $p->id, 'trigger' => 'app', 'action' => 'plugins_all', 'status' => 'running'];
    $old = UpdateCheck::create($min);
    $old->forceFill(['created_at' => now()->subDays(91)])->save();
    UpdateCheck::create($min);

    expect((new UpdateCheck)->prunable()->pluck('id')->all())->toBe([$old->id]);
});

test('project check_pages is a nullable array', function () {
    $p = Project::factory()->create();
    expect($p->fresh()->check_pages)->toBeNull();

    $p->forceFill(['check_pages' => ['/', '/kontakt/']])->save();
    expect($p->fresh()->check_pages)->toBe(['/', '/kontakt/'])
        ->and($p->updateChecks()->count())->toBe(0);
});

test('check_pages cannot be mass assigned', function () {
    $p = Project::factory()->create();
    $p->fill(['check_pages' => ['/x/']]);
    expect($p->check_pages)->toBeNull();
});

test('the prune schedule is registered', function () {
    $names = collect(app(Schedule::class)->events())->map(fn ($e) => $e->description);
    expect($names)->toContain('update-checks-prune');
});
