<?php

use App\Enums\ScriptExecutionStatus;
use App\Facades\SSH;
use App\Models\Script;
use App\Models\ScriptExecution;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

test('see scripts', function () {
    $this->actingAs($this->user);

    Script::factory()->create([
        'user_id' => $this->user->id,
    ]);

    $this->get(route('scripts'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('scripts/index'));
});

test('create script', function () {
    $this->actingAs($this->user);

    $this->post(route('scripts.store'), [
        'name' => 'Test Script',
        'content' => 'echo "Hello, World!"',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('scripts', [
        'name' => 'Test Script',
        'content' => 'echo "Hello, World!"',
    ]);
});

test('edit script', function () {
    $this->actingAs($this->user);

    $script = Script::factory()->create([
        'user_id' => $this->user->id,
    ]);

    $this->put(route('scripts.update', $script), [
        'name' => 'New Name',
        'content' => 'echo "Hello, new World!"',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('scripts', [
        'id' => $script->id,
        'name' => 'New Name',
        'content' => 'echo "Hello, new World!"',
    ]);
});

test('delete script', function () {
    $this->actingAs($this->user);

    $script = Script::factory()->create([
        'user_id' => $this->user->id,
    ]);

    $scriptExecution = ScriptExecution::factory()->create([
        'script_id' => $script->id,
        'status' => ScriptExecutionStatus::EXECUTING,
    ]);

    $this->delete(route('scripts.destroy', $script->id));

    $this->assertDatabaseMissing('scripts', [
        'id' => $script->id,
    ]);

    $this->assertDatabaseMissing('script_executions', [
        'id' => $scriptExecution->id,
    ]);
});

test('execute script and view log', function () {
    SSH::fake('script output');

    $this->actingAs($this->user);

    $script = Script::factory()->create([
        'user_id' => $this->user->id,
    ]);

    $this->post(route('scripts.execute', $script), [
        'server' => $this->server->id,
        'user' => 'root',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('script_executions', [
        'script_id' => $script->id,
        'status' => ScriptExecutionStatus::COMPLETED,
        'user' => 'root',
    ]);

    SSH::assertExecutedContains('if ! cd -- "$HOME"\'/\'; then');

    $this->assertDatabaseHas('server_logs', [
        'server_id' => $this->server->id,
    ]);

    $this->get(route('scripts.show', $script))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('scripts/show'));
});

test('execute script as isolated user', function () {
    SSH::fake('script output');

    $this->actingAs($this->user);

    $script = Script::factory()->create([
        'user_id' => $this->user->id,
    ]);

    Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'example',
    ]);

    $this->post(route('scripts.execute', $script), [
        'server' => $this->server->id,
        'user' => 'example',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('script_executions', [
        'script_id' => $script->id,
        'status' => ScriptExecutionStatus::COMPLETED,
        'user' => 'example',
    ]);
});

test('cannot execute script as non existing user', function () {
    $this->actingAs($this->user);

    $script = Script::factory()->create([
        'user_id' => $this->user->id,
    ]);

    $this->post(route('scripts.execute', $script), [
        'server' => $this->server->id,
        'user' => 'example',
    ])
        ->assertSessionHasErrors();

    $this->assertDatabaseMissing('script_executions', [
        'script_id' => $script->id,
        'user' => 'example',
    ]);
});

test('cannot execute script as user not on server', function () {
    $this->actingAs($this->user);

    $script = Script::factory()->create([
        'user_id' => $this->user->id,
    ]);

    Site::factory()->create([
        'server_id' => Server::factory()->create(['user_id' => 1])->id,
        'user' => 'example',
    ]);

    $this->post(route('scripts.execute', $script), [
        'server' => $this->server->id,
        'user' => 'example',
    ])
        ->assertSessionHasErrors();

    $this->assertDatabaseMissing('script_executions', [
        'script_id' => $script->id,
        'user' => 'example',
    ]);
});

test('execution history omits a server the owner can no longer view', function () {
    $this->actingAs($this->user);
    $script = Script::factory()->create(['user_id' => $this->user->id]);
    ScriptExecution::factory()->create([
        'script_id' => $script->id,
        'server_id' => $this->server->id,
        'status' => ScriptExecutionStatus::COMPLETED,
    ]);

    $this->get(route('scripts.show', $script))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('executions.data.0.server.id', $this->server->id)
            ->where('script.last_execution.server.id', $this->server->id));

    $this->server->project->users()->where('user_id', $this->user->id)->delete();

    $this->get(route('scripts.show', $script))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('executions.data.0.server')
            ->missing('script.last_execution.server')
            ->where('executions.data.0.server_id', $this->server->id));
});

test('script variables are substituted once and oversized expansions are rejected', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $script = Script::factory()->create(['user_id' => $this->user->id, 'content' => 'echo "${A}-${B}"']);
    $this->post(route('scripts.execute', $script), ['server' => $this->server->id, 'user' => 'root', 'A' => '${B}${B}', 'B' => 'x'])
        ->assertSessionDoesntHaveErrors();
    SSH::assertExecutedContains('echo "${B}${B}-x"');

    $huge = Script::factory()->create(['user_id' => $this->user->id, 'content' => str_repeat('${A}', 5000)]);
    $this->post(route('scripts.execute', $huge), ['server' => $this->server->id, 'user' => 'root', 'A' => str_repeat('a', 255)])
        ->assertSessionHasErrors('variables');
    $this->assertDatabaseMissing('script_executions', ['script_id' => $huge->id]);
});

test('executing a script answers the same for missing and inaccessible servers', function () {
    $user = User::factory()->create(['is_admin' => false]);
    $user->ensureHasDefaultProject();
    $script = Script::factory()->create(['user_id' => $user->id, 'content' => 'id']);
    $this->actingAs($user->refresh());

    $answers = array_map(
        fn (array $input): string => $this->postJson(route('scripts.execute', $script), $input)->assertUnprocessable()->getContent(),
        [
            ['server' => 999999, 'user' => 'root'],
            ['server' => $this->server->id, 'user' => 'root'],
            ['server' => 999999, 'user' => $this->server->getSshUser()],
            ['server' => $this->server->id, 'user' => $this->server->getSshUser()],
        ],
    );

    expect($answers[1])->toBe($answers[0])->and($answers[3])->toBe($answers[2]);
    $this->postJson(route('scripts.execute', $script), ['server' => false, 'user' => 'root'])->assertJsonValidationErrors('server');
    $this->assertDatabaseCount('script_executions', 0);
});

test('script variables named server and user keep the rules of the selection', function (string $type) {
    SSH::fake();
    $this->actingAs($this->user);
    $script = Script::factory()->create(['user_id' => $this->user->id, 'content' => 'echo "${server}-${user}-${1}"']);
    $input = ['server' => $this->server->id, 'user' => 'root', '1' => 'x'];
    settype($input['server'], $type);

    $this->postJson(route('scripts.execute', $script), ['server' => '999999'] + $input)->assertJsonValidationErrors('server');
    $this->postJson(route('scripts.execute', $script), ['user' => 'nobody'] + $input)->assertJsonValidationErrors('user');
    $this->assertDatabaseCount('script_executions', 0);

    $this->postJson(route('scripts.execute', $script), $input)->assertSessionDoesntHaveErrors();
    SSH::assertExecutedContains("echo \"{$this->server->id}-root-x\"");
})->with(['string', 'integer']);
