<?php

use App\Enums\Plan;
use App\Mcp\Tools\WorkflowTools;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\Workflows\AgentAccess;
use App\Support\Workflows\WorkflowSteps;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202), '*' => Http::response('ok')]);
    Notification::fake();
    $this->withoutDefer();
});

/** @return array{0: Workspace, 1: Machine} */
function apWorkspace(): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $workspace->owner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:aaa', 'name' => 'shop', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    return [$workspace, $machine];
}

/** @param  list<array{0: string, 1: string, 2: array<string, mixed>, 3?: string, 4?: string}>  $steps */
function apFlow(Workspace $workspace, array $steps, string $access = 'off', string $name = 'Fix shop'): Workflow
{
    $nodes = [];
    $edges = [];
    foreach ($steps as $i => $step) {
        [$id, $kind, $rules] = $step;
        $nodes[] = ['id' => $id, 'kind' => $kind, 'x' => 0, 'y' => $i * 200, 'title' => '', 'description' => '', 'rules' => $rules];
        if (isset($step[3])) {
            $edges[] = ['id' => "e{$i}", 'source' => $step[3], 'port' => $step[4] ?? 'out', 'target' => $id];
        }
    }

    return $workspace->workflows()->create([
        'name' => $name, 'graph' => WorkflowSteps::clean(['nodes' => $nodes, 'edges' => $edges]), 'enabled' => false,
        'run_as' => $workspace->owner_id, 'trigger' => 'manual', 'agent_access' => $access,
    ]);
}

function apRestart(Workspace $workspace, Machine $machine, string $access = 'off'): Workflow
{
    return apFlow($workspace, [['t', 'trigger', ['event' => 'manual']], ['r', 'restart', ['machine_id' => $machine->id, 'service' => 'docker:aaa'], 't']], $access, 'Restart shop');
}

function apStop(Workspace $workspace, Machine $machine, string $access = 'ask'): Workflow
{
    return apFlow($workspace, [['t', 'trigger', ['event' => 'manual']], ['s', 'stop', ['machine_id' => $machine->id, 'service' => 'docker:aaa'], 't']], $access, 'Stop shop');
}

function apFinish(Machine $machine, DaemonJob $job, string $state = 'succeeded', array $extra = []): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => $state, 'log' => ['ok'], ...$extra]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

test('agent access is off by default, and a step that stops things holds it to ask', function () {
    [$workspace, $machine] = apWorkspace();

    $restart = apRestart($workspace, $machine);
    expect($restart->fresh()->agent_access)->toBe('off');

    $stop = apStop($workspace, $machine, 'auto');
    expect($stop->fresh()->agent_access)->toBe('ask')
        ->and(AgentAccess::ceiling($stop->graph))->toBe('ask')
        ->and(AgentAccess::destructiveKinds($stop->graph))->toBe(['stop'])
        ->and(AgentAccess::ceiling($restart->graph))->toBe('auto');

    foreach (['command', 'promote', 'copy_data', 'release', 'agent'] as $kind) {
        expect(AgentAccess::clamp('auto', ['nodes' => [['id' => 'x', 'kind' => $kind]], 'edges' => []]))->toBe('ask');
    }
});

test('a person sets agent access in the editor, and it is in the activity log', function () {
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine);
    $stop = apStop($workspace, $machine, 'off');
    $url = $workspace->url()."/workflows/{$restart->id}";

    $this->actingAs($workspace->owner)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('workflow.agentAccess', 'off')
        ->where('workflow.agentCeiling', 'auto'));

    $this->actingAs($workspace->owner)->put("{$url}/agent-access", ['access' => 'auto'])->assertRedirect();
    expect($restart->fresh()->agent_access)->toBe('auto')
        ->and(Activity::query()->where('action', 'workflow.agent_access')->sole()->meta)->toMatchArray(['access' => 'auto']);

    $this->actingAs($workspace->owner)->put($workspace->url()."/workflows/{$stop->id}/agent-access", ['access' => 'auto'])
        ->assertSessionHasErrors(['access' => 'It has a step that stops or replaces things, so agents always need a person to approve it.']);
    expect($stop->fresh()->agent_access)->toBe('off');

    $this->actingAs($workspace->owner)->get($workspace->url()."/workflows/{$stop->id}")->assertInertia(fn (Assert $page) => $page
        ->where('workflow.agentCeiling', 'ask')
        ->where('workflow.destructive', ['Stop service']));

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->put("{$url}/agent-access", ['access' => 'off'])->assertForbidden();
});

test('changing a workflow’s steps over MCP turns agent access off', function () {
    config()->set('mcp.groups', [WorkflowTools::class]);
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine, 'auto');
    $graph = $restart->graph;
    $graph['nodes'][1]['title'] = 'Restart it';

    $renamed = mcpCall($workspace, mcpKey($workspace), 'update_workflow', ['workflow' => $restart->id, 'name' => 'Restart the shop']);
    expect($renamed['error'])->toBeFalse()
        ->and($restart->fresh()->agent_access)->toBe('auto')
        ->and($renamed['data']['workflow']['agentAccess'])->toBe('auto');

    $saved = mcpCall($workspace, mcpKey($workspace), 'update_workflow', ['workflow' => $restart->id, 'graph' => $graph]);
    expect($saved['error'])->toBeFalse()
        ->and($restart->fresh()->agent_access)->toBe('off')
        ->and($saved['data']['note'])->toContain('agents may no longer run it');
});

test('run_workflow over MCP refuses a workflow agents may not run', function () {
    config()->set('mcp.groups', [WorkflowTools::class]);
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine);

    $result = mcpCall($workspace, mcpKey($workspace), 'run_workflow', ['workflow' => $restart->id]);
    expect($result['error'])->toBeTrue()
        ->and($result['data']['error'])->toContain('its agent access is off')
        ->and($restart->runs()->count())->toBe(0)
        ->and(DaemonJob::query()->count())->toBe(0);
});

test('an auto workflow runs at once, and the run and activity say which agent started it', function () {
    config()->set('mcp.groups', [WorkflowTools::class]);
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine, 'auto');

    $result = mcpCall($workspace, mcpKey($workspace), 'run_workflow', ['workflow' => $restart->id, 'reason' => 'shop keeps timing out']);
    $run = $restart->runs()->sole();
    expect($result['error'])->toBeFalse()
        ->and($run->state)->toBe('running')
        ->and($run->agent)->toMatchArray(['kind' => 'mcp', 'name' => 'Test key', 'reason' => 'shop keeps timing out'])
        ->and(DaemonJob::query()->sole()->kind)->toBe('service_action')
        ->and($result['data']['run']['agent'])->toMatchArray(['kind' => 'mcp', 'name' => 'Test key', 'approval' => null]);

    expect(Activity::query()->where('action', 'workflow.run')->sole()->meta)
        ->toMatchArray(['run' => $run->id, 'agent' => 'mcp', 'agent_name' => 'Test key', 'via' => 'mcp']);
});

test('an ask workflow waits for a person instead of running', function () {
    config()->set('mcp.groups', [WorkflowTools::class]);
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine);

    $result = mcpCall($workspace, mcpKey($workspace), 'run_workflow', ['workflow' => 'Stop shop', 'reason' => 'It is using all the memory', 'wait' => 2]);
    $run = $stop->runs()->sole();
    expect($result['error'])->toBeFalse()
        ->and($result['data']['waitingForApproval'])->toBeTrue()
        ->and($result['data']['note'])->toContain('waiting for a person to approve it')
        ->and($result['data']['run']['state'])->toBe('approval')
        ->and($result['data']['run']['agent']['steps'])->toBe([['id' => 's', 'kind' => 'stop', 'title' => 'Stop service', 'destructive' => true]])
        ->and($run->state)->toBe('approval')
        ->and($run->agent['approval'])->toBe(['state' => 'pending'])
        ->and(DaemonJob::query()->count())->toBe(0);

    expect(Activity::query()->where('action', 'workflow.ask')->sole()->meta)
        ->toMatchArray(['run' => $run->id, 'agent' => 'mcp', 'agent_name' => 'Test key']);
});

test('people, schedules and events are not agents', function () {
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine);

    $this->actingAs($workspace->owner)->post($workspace->url()."/workflows/{$restart->id}/run")->assertRedirect();
    $run = $restart->runs()->sole();
    expect($run->state)->toBe('running')
        ->and($run->agent)->toBeNull()
        ->and(Activity::query()->where('action', 'workflow.run')->sole()->meta)->not->toHaveKey('agent');
});
