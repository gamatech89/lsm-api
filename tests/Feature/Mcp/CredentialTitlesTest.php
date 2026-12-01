<?php

use App\Mcp\Resources\VaultResource;
use App\Mcp\Servers\LsmServer;
use App\Mcp\Tools\GetProjectTool;
use App\Models\Credential;
use App\Models\Project;
use App\Models\User;

/**
 * D1: the credentials table has `title`, not `label`. get-project and the vault
 * resource selected `label`, so both failed with "Unknown column 'label'" on
 * MySQL for every project that has credentials (63 production errors).
 */

test('get-project lists credential titles and never passwords', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $project = Project::factory()->create(['name' => 'Procfit']);
    Credential::factory()->create(['project_id' => $project->id, 'title' => 'Hosting SSH', 'username' => 'ftp4322759', 'password' => 'not-for-mcp-123']);

    LsmServer::actingAs(actingWithScopes($admin, ['*']))
        ->tool(GetProjectTool::class, ['project_id' => $project->id])
        ->assertOk()
        ->assertSee('Hosting SSH: ftp4322759')
        ->assertDontSee('not-for-mcp-123');
});

test('the vault resource lists credentials by title', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $project = Project::factory()->create(['name' => 'Procfit']);
    Credential::factory()->create(['project_id' => $project->id, 'title' => 'WordPress admin', 'username' => 'lsm-admin', 'password' => 'not-for-mcp-456']);

    LsmServer::actingAs(actingWithScopes($admin, ['mcp:read']))
        ->resource(VaultResource::class)
        ->assertOk()
        ->assertSee('WordPress admin')
        ->assertDontSee('not-for-mcp-456');
});
