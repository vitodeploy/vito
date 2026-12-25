<?php

use App\Enums\UserRole;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('search returns only what is in the projects of the user', function () {
    $project = $this->server->project;
    $project->update(['name' => 'findme project']);
    $this->server->update(['name' => 'findme-server']);
    $this->site->update(['domain' => 'findme.test']);
    $labels = ['findme project', 'findme-server', 'findme.test'];

    $user = User::factory()->create(['is_admin' => false]);
    $user->ensureHasDefaultProject();
    $ownServer = Server::factory()->create(['user_id' => $user->id, 'project_id' => $user->refresh()->current_project_id, 'name' => 'findme-own']);
    Site::factory()->create(['server_id' => $ownServer->id, 'domain' => 'findme-own.test']);
    $search = fn (User $as): array => $this->actingAs($as)->getJson(route('search', ['query' => 'findme']))->assertOk()->json('data.*.label');

    expect($search($user))->toEqualCanonicalizing(['findme-own', 'findme-own.test']);

    $project->users()->create(['user_id' => $user->id, 'role' => UserRole::USER]);
    expect($search($user->refresh()))->toEqualCanonicalizing([...$labels, 'findme-own', 'findme-own.test']);

    $admin = User::factory()->create(['is_admin' => true]);
    expect($search($admin))->toEqualCanonicalizing([...$labels, 'findme-own', 'findme-own.test']);
});
