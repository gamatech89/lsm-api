<?php

use App\Models\Project;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * T1: the WV number lives in maintenance_id and is the only number most projects
 * have, but neither the projects-list search nor the header quick search looked
 * at it. The data mixes "wv10255" and "WV10209-1", so matching is case-insensitive
 * and a bare "10255" or "WV 10255" finds it too.
 */
beforeEach(function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'two_factor_confirmed_at' => now()]));
    $this->procfit = Project::factory()->create(['name' => 'Procfit', 'maintenance_id' => 'wv10216']);
    $this->jung = Project::factory()->create(['name' => 'Dr Jung AG', 'maintenance_id' => 'WV10201-1']);
    Project::factory()->create(['name' => 'Other', 'maintenance_id' => 'wv10999']);
});

function listNames(string $search): array
{
    return collect(test()->getJson('/api/v1/projects?search=' . urlencode($search))->assertOk()->json('data'))->pluck('name')->all();
}

function quickNames(string $search): array
{
    return collect(test()->getJson('/api/v1/projects-quick-search?q=' . urlencode($search))->assertOk()->json('data'))->pluck('name')->all();
}

test('the projects list finds a project by its WV number in any spelling', function (string $search, string $name) {
    expect(listNames($search))->toBe([$name]);
})->with([
    ['wv10216', 'Procfit'],
    ['WV10216', 'Procfit'],
    ['10216', 'Procfit'],
    ['WV 10216', 'Procfit'],
    ['wv10201', 'Dr Jung AG'],
    ['WV10201-1', 'Dr Jung AG'],
]);

test('the header quick search finds a project by its WV number', function (string $search, string $name) {
    expect(quickNames($search))->toBe([$name]);
})->with([
    ['wv10216', 'Procfit'],
    ['10201', 'Dr Jung AG'],
    ['WV 10216', 'Procfit'],
]);
