<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\AppRemote;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{0: Workspace, 1: Machine, 2: Machine, 3: string} */
function moveSetup(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $from = Machine::factory()->for($workspace)->create(['name' => 'old-box']);
    $from->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.1.1-pre.45',
        'facts' => ['arch' => 'x86_64', 'docker_version' => '27.0.1', 'memory_bytes' => 8 << 30],
        'memory_used_mb' => 2048,
        'disks' => [['mount' => '/', 'used' => 30 << 30, 'total' => 80 << 30]],
        'inventory' => ['services' => [
            ['key' => 'docker:web', 'name' => 'serveros-shop-aaaaaaaaaaaa', 'kind' => 'app', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true', 'backup' => 'tar']],
            ['key' => 'docker:pg', 'name' => 'serveros-shopdb-postgres-1', 'kind' => 'database', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-shopdb', 'backup' => 'pg_dumpall']],
            ['key' => 'docker:legacy', 'name' => 'legacy-api', 'kind' => 'app', 'managed' => true, 'origin' => 'adopted', 'details' => ['managed' => 'true']],
            ['key' => 'systemd:nginx.service', 'name' => 'nginx', 'kind' => 'web_server', 'details' => []],
        ], 'scheduled' => [
            ['command' => 'curl -H "Authorization: Bearer s3cret-token" https://example.com/ping', 'schedule' => '0 3 * * *', 'source' => '/etc/crontab', 'user' => 'root'],
            ['command' => '/usr/bin/serverosd backfill', 'schedule' => '*/5 * * * *', 'source' => '/etc/cron.d/serveros', 'user' => 'root'],
        ]],
    ])->save();

    $to = Machine::factory()->for($workspace)->create(['name' => 'new-box']);
    $to->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.1.1-pre.45',
        'facts' => ['arch' => 'x86_64', 'docker_version' => '27.0.1', 'memory_bytes' => 16 << 30],
        'memory_used_mb' => 1024,
        'disks' => [['mount' => '/', 'used' => 5 << 30, 'total' => 160 << 30]],
        'inventory' => ['services' => [], 'listeners' => [['port' => 22, 'address' => '0.0.0.0', 'proto' => 'tcp']]],
    ])->save();

    moveDeploy($from, 'shop', [
        'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('a', 40), 'dockerfile' => 'Dockerfile',
        'env' => ['DB_PASSWORD' => 'hunter2-secret', 'APP_URL' => 'https://shop.example.com'],
        'files' => ['.env.production' => 'API_KEY=file-secret'],
        'domains' => ['shop.example.com'], 'port' => 3000,
        'health' => ['path' => '/up', 'expected_status' => 200, 'timeout_secs' => 30, 'retries' => 5],
    ]);
    moveDeploy($from, 'shopdb', [
        'repo' => '', 'commit' => 'stack', 'compose_file' => 'compose.yaml',
        'env' => ['POSTGRES_PASSWORD' => 'pg-secret'], 'port' => 5433,
    ]);

    return [$workspace, $from, $to, $workspace->url('machines/'.$from->id)];
}

/** @param  array<string, mixed>  $spec */
function moveDeploy(Machine $machine, string $app, array $spec): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $machine->workspace->owner_id,
        'kind' => 'deploy',
        'service' => $app,
        'state' => 'succeeded',
        'command' => ['job' => ['type' => 'deploy', 'service' => $app, ...$spec]],
    ]);
}

/** The machine is found to run something more: a release of an app, unless it's said otherwise. */
function moveFound(Machine $machine, string $app, array $service = []): void
{
    $inventory = $machine->inventory;
    $inventory['services'][] = ['key' => "docker:{$app}", 'name' => "serveros-{$app}-bbbbbbbbbbbb", 'kind' => 'app', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true'], ...$service];
    $machine->forceFill(['inventory' => $inventory])->save();
}

/** @param  list<array<string, mixed>>  $listeners */
function moveListeners(Machine $machine, array $listeners): void
{
    $machine->forceFill(['inventory' => [...$machine->inventory, 'listeners' => $listeners]])->save();
}

/** @return array{ready: bool, apps: list<array<string, mixed>>, blocking: list<string>, warnings: list<string>} */
function moveCheck(Workspace $workspace, string $url, Machine $to): array
{
    return test()->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();
}

test('the machine file describes what ServerOS deployed without any secret values', function () {
    [$workspace, $from, , $url] = moveSetup();

    $response = $this->actingAs($workspace->owner)->get($url.'/machine-file')
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="old-box.serveros.json"');

    $file = $response->json();
    expect($file)->toMatchArray(['kind' => 'serveros-machine', 'version' => 1])
        ->and($file['machine'])->toMatchArray(['name' => 'old-box', 'arch' => 'x86_64', 'daemon_version' => 'v0.1.1-pre.45'])
        ->and(array_column($file['apps'], 'name'))->toBe(['shop', 'shopdb'])
        ->and($file['apps'][0])->toMatchArray([
            'source' => 'git', 'repo' => 'https://github.com/acme/shop', 'env' => ['APP_URL', 'DB_PASSWORD'],
            'files' => ['.env.production'], 'domains' => ['shop.example.com'], 'data' => ['tar'],
            'health' => ['path' => '/up', 'expected_status' => 200, 'timeout_secs' => 30, 'retries' => 5],
        ])
        ->and($file['apps'][0])->not->toHaveKey('services')
        ->and($file['apps'][1])->toMatchArray(['source' => 'stack', 'repo' => null, 'commit' => null, 'port' => 5433, 'data' => ['pg_dumpall']])
        ->and(array_column($file['not_moved'], 'key'))->toBe(['docker:legacy', 'systemd:nginx.service'])
        ->and($file['not_moved'][0]['reason'])->toContain('adopted')
        ->and($file['scheduled'])->toBe([['kind' => 'cron', 'schedule' => '0 3 * * *', 'user' => 'root', 'service' => null]]);

    $raw = $response->getContent();
    foreach (['hunter2-secret', 'file-secret', 'pg-secret', 's3cret-token'] as $secret) {
        expect($raw)->not->toContain($secret);
    }

    $activity = Activity::query()->where('action', 'machine.file')->sole();
    expect($activity->machine_id)->toBe($from->id)
        ->and(ActivityLine::describe($activity, false)['verb'])->toBe('downloaded the machine file of');
});

test('an uploaded app is described without the upload’s secret address', function () {
    [$workspace, $from, , $url] = moveSetup();
    moveDeploy($from, 'shop', ['repo' => 'https://panel.test/api/deploy-sources/'.str_repeat('t', 40).'.git', 'commit' => str_repeat('b', 40)])
        ->forceFill(['created_at' => now()->addMinute()])->save();

    $raw = $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->getContent();

    expect(json_decode($raw, true)['apps'][0])->toMatchArray(['source' => 'upload', 'repo' => null])
        ->and($raw)->not->toContain(str_repeat('t', 40));
});

test('only people who manage machines can download the file or check a move', function () {
    [$workspace, , $to, $url] = moveSetup();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->get($url.'/machine-file')->assertForbidden();
    $this->actingAs($viewer)->postJson($url.'/move-check', ['to' => $to->id])->assertForbidden();
    expect(Activity::query()->where('action', 'machine.file')->exists())->toBeFalse();
});

test('a move is checked against a machine in the same workspace only', function () {
    [$workspace, $from, , $url] = moveSetup();
    $elsewhere = Machine::factory()->create();

    $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $from->id])->assertJsonValidationErrors('to');
    $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $elsewhere->id])->assertJsonValidationErrors('to');
});

test('a move onto a ready machine has no blockers, and says what won’t move', function () {
    [$workspace, , $to, $url] = moveSetup();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect($check['ready'])->toBeTrue()
        ->and($check['blocking'])->toBe([])
        ->and(array_column($check['apps'], 'name'))->toBe(['shop', 'shopdb'])
        ->and(implode("\n", $check['warnings']))
        ->toContain('shop keeps files outside its container')
        ->toContain('Point shop.example.com at new-box only when you switch over')
        ->toContain('2 services on old-box weren’t deployed by ServerOS')
        ->toContain('1 scheduled task on old-box won’t move');

    expect(DaemonJob::query()->where('kind', '!=', 'deploy')->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('name and port clashes, a missing Docker and an offline machine block a move', function () {
    [$workspace, , $to, $url] = moveSetup();
    $to->forceFill([
        'last_seen_at' => now()->subMinutes(10),
        'facts' => ['arch' => 'aarch64'],
        'inventory' => ['services' => [
            ['key' => 'systemd:shop.service', 'name' => 'serveros-shop-cccccccccccc', 'kind' => 'app', 'details' => []],
        ], 'listeners' => [['port' => 5433, 'address' => '127.0.0.1', 'proto' => 'tcp']]],
    ])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect($check['ready'])->toBeFalse()
        ->and(implode("\n", $check['blocking']))
        ->toContain('new-box is offline')
        ->toContain('Docker isn’t installed on new-box')
        ->toContain('Something called shop is already on new-box')
        ->toContain('Port 5433, which shopdb uses, is already taken on new-box')
        ->and(implode("\n", $check['warnings']))->toContain('old-box is x86_64 and new-box is aarch64');
});

test('a move warns about a smaller or older destination and blocks cleared uploads', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    moveDeploy($from, 'shop', ['repo' => 'https://panel.test/api/deploy-sources/'.str_repeat('c', 40).'.git', 'commit' => str_repeat('b', 40)])
        ->forceFill(['created_at' => now()->addMinute()])->save();
    $to->forceFill([
        'daemon_version' => 'v0.1.1-pre.40',
        'facts' => ['arch' => 'x86_64', 'docker_version' => '27.0.1', 'memory_bytes' => 1 << 30],
        'disks' => [['mount' => '/', 'used' => 15 << 30, 'total' => 20 << 30]],
    ])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect(implode("\n", $check['blocking']))->toContain('The code uploaded for shop has been cleared')
        ->and(implode("\n", $check['warnings']))
        ->toContain('new-box runs an older daemon (v0.1.1-pre.40)')
        ->toContain('new-box has less free memory than old-box uses now')
        ->toContain('new-box has less free disk than old-box uses now');
});

test('the settings page offers the workspace’s other machines to move to', function () {
    [$workspace, , $to, $url] = moveSetup();
    Machine::factory()->create(['name' => 'not-ours']);

    $this->actingAs($workspace->owner)->get($url.'/settings')
        ->assertInertia(fn (Assert $page) => $page->where('moveTargets', [['id' => $to->id, 'name' => 'new-box']]));
});

test('people who can’t manage machines aren’t sent the machines to move to', function () {
    [$workspace, , , $url] = moveSetup();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->get($url.'/settings')
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('moveTargets', []));
});

test('an image app is described by its image, and takes no port of the machine', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    $digest = 'sha256:'.str_repeat('b', 64);
    moveFound($from, 'hub');
    moveDeploy($from, 'hub', [
        'repo' => '', 'commit' => str_repeat('b', 40), 'dockerfile' => 'Dockerfile', 'port' => 80,
        'files' => ['Dockerfile' => "FROM docker.io/library/nginx:1.27@{$digest}\n"], 'env' => ['TOKEN' => 'image-secret'],
    ]);
    moveFound($from, 'ghcr');
    moveDeploy($from, 'ghcr', [
        'repo' => '', 'commit' => str_repeat('b', 40), 'port' => 80, 'files' => [],
        'build' => ['method' => 'image', 'image' => 'ghcr.io/acme/app:1.4', 'args' => ['KEY' => 'arg-secret']],
        'registries' => [['host' => 'ghcr.io', 'username' => 'acme', 'password' => 'registry-secret']],
    ]);
    moveListeners($to, [['port' => 80, 'address' => '0.0.0.0', 'proto' => 'tcp', 'exe' => '/usr/bin/caddy']]);

    $raw = $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->getContent();
    $apps = array_column(json_decode($raw, true)['apps'], null, 'name');
    expect($apps['hub'])->toMatchArray(['source' => 'image', 'image' => 'nginx:1.27', 'digest' => $digest, 'repo' => null, 'commit' => null, 'build' => null, 'dockerfile' => null, 'files' => []])
        ->and($apps['ghcr'])->toMatchArray(['source' => 'image', 'image' => 'ghcr.io/acme/app:1.4', 'digest' => null])
        ->and($apps['shopdb'])->toMatchArray(['source' => 'stack', 'image' => null, 'digest' => null, 'build' => null]);
    foreach (['image-secret', 'arg-secret', 'registry-secret', 'FROM '] as $secret) {
        expect($raw)->not->toContain($secret);
    }

    $check = moveCheck($workspace, $url, $to);
    expect($check['ready'])->toBeTrue()
        ->and($check['blocking'])->toBe([])
        ->and(array_column($check['apps'], 'source', 'name'))->toMatchArray(['hub' => 'image', 'ghcr' => 'image']);
});

test('a code app is described with how it’s built, without what its build reads', function () {
    [$workspace, $from, , $url] = moveSetup();
    moveFound($from, 'api');
    moveDeploy($from, 'api', [
        'repo' => 'https://github.com/acme/api', 'commit' => str_repeat('b', 40),
        'build' => ['method' => 'railpack', 'install_command' => 'npm ci', 'build_command' => 'npm run build', 'start_command' => 'node server.js', 'args' => ['NPM_TOKEN' => 'arg-secret']],
    ]);
    moveFound($from, 'site');
    moveDeploy($from, 'site', [
        'repo' => 'https://github.com/acme/site', 'commit' => str_repeat('b', 40), 'dockerfile' => 'docker/web.Dockerfile',
        'build' => ['method' => 'dockerfile', 'target' => 'production'],
    ]);

    $raw = $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->getContent();
    $apps = array_column(json_decode($raw, true)['apps'], null, 'name');

    expect($apps['api']['build'])->toBe(['method' => 'railpack', 'install_command' => 'npm ci', 'build_command' => 'npm run build', 'start_command' => 'node server.js'])
        ->and($apps['site']['build'])->toBe(['method' => 'dockerfile', 'target' => 'production'])
        ->and($apps['site']['dockerfile'])->toBe('docker/web.Dockerfile')
        ->and($raw)->not->toContain('arg-secret');
});

test('after a rollback the file has the version that’s live', function () {
    [$workspace, $from, , $url] = moveSetup();
    [$old, $new] = ['sha256:'.str_repeat('c', 64), 'sha256:'.str_repeat('d', 64)];
    moveFound($from, 'hub');
    foreach ([[$old, 'c', -2], [$new, 'd', -1]] as [$digest, $digit, $minutes]) {
        moveDeploy($from, 'hub', ['repo' => '', 'commit' => str_repeat($digit, 40), 'dockerfile' => 'Dockerfile', 'files' => ['Dockerfile' => "FROM docker.io/library/nginx:1.27@{$digest}\n"], 'port' => 80])
            ->forceFill(['created_at' => now()->addMinutes(5 + $minutes)])->save();
    }
    moveDeploy($from, 'shop', ['repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('e', 40), 'dockerfile' => 'Dockerfile'])
        ->forceFill(['created_at' => now()->addMinutes(4)])->save();
    foreach (['shop' => 'a', 'hub' => 'c'] as $app => $digit) {
        moveDeploy($from, $app, [])->forceFill(['kind' => 'rollback', 'result' => ['commit' => str_repeat($digit, 12)], 'created_at' => now()->addMinutes(10)])->save();
    }

    $apps = array_column($this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->json('apps'), null, 'name');

    expect($apps['shop']['commit'])->toBe(str_repeat('a', 40))
        ->and($apps['hub']['digest'])->toBe($old);
});

test('copies of another machine’s app aren’t this machine’s to move', function () {
    config()->set('daemon.multi_server_since', '0.1.0');
    [$workspace, $from, $to, $url] = moveSetup();
    $main = Machine::factory()->for($workspace)->create(['name' => 'main-box']);
    AppRemote::query()->create(['machine_id' => $main->id, 'service' => 'shop', 'node_machine_id' => $from->id, 'replicas' => 1, 'target' => 1, 'ports' => [21001], 'state' => 'serving']);

    $file = $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->json();
    expect(array_column($file['apps'], 'name'))->toBe(['shopdb'])
        ->and($file['copies'])->toBe([['name' => 'shop', 'of_machine' => 'main-box']])
        ->and(array_column($file['not_moved'], 'key'))->toBe(['docker:legacy', 'systemd:nginx.service']);

    $check = moveCheck($workspace, $url, $to);
    expect(array_column($check['apps'], 'name'))->toBe(['shopdb'])
        ->and($check['warnings'])->toContain('shop on old-box is a copy of the app on main-box, so it won’t move.')
        ->and(implode("\n", $check['warnings']))->toContain('2 services on old-box')->not->toContain('shop.example.com');
});

test('a domain another app on the target serves blocks a move, and names it', function () {
    [$workspace, , $to, $url] = moveSetup();
    moveDeploy($to, 'blog', ['repo' => 'https://github.com/acme/blog', 'commit' => str_repeat('b', 40), 'domains' => ['Shop.example.com']]);

    // Only an app that's still there keeps its domain.
    expect(moveCheck($workspace, $url, $to)['ready'])->toBeTrue();

    moveFound($to, 'blog');
    $check = moveCheck($workspace, $url, $to);
    expect($check['ready'])->toBeFalse()
        ->and($check['blocking'])->toBe(['shop.example.com, which shop uses, is already the domain of blog on new-box. Move or remove it there first.']);
});

test('a repository’s Compose file needs its port on the target, and code doesn’t', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    moveListeners($to, [['port' => 8080, 'address' => '0.0.0.0', 'proto' => 'tcp']]);
    $spec = ['repo' => 'https://github.com/acme/tools', 'commit' => str_repeat('b', 40), 'port' => 8080];
    moveFound($from, 'tools', ['name' => 'serveros-tools-web-1', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-tools']]);
    $deploy = moveDeploy($from, 'tools', [...$spec, 'dockerfile' => 'Dockerfile']);

    expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([]);

    $deploy->forceFill(['command' => ['job' => ['type' => 'deploy', 'service' => 'tools', ...$spec, 'compose_file' => 'compose.yaml']]])->save();
    $check = moveCheck($workspace, $url, $to);
    expect(array_column($check['apps'], 'source', 'name'))->toMatchArray(['tools' => 'git'])
        ->and($check['blocking'])->toBe(['Port 8080, which tools uses, is already taken on new-box.']);
});

test('apps with domains need ports 80 and 443 for the target’s proxy', function () {
    config()->set('daemon.external_proxy_since', '0.1.0');
    [$workspace, $from, $to, $url] = moveSetup();
    $listen = fn (string $exe) => moveListeners($to, array_map(fn (int $port) => ['port' => $port, 'address' => '0.0.0.0', 'proto' => 'tcp', 'exe' => $exe], [80, 443]));

    $listen('/usr/bin/caddy');
    expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([]);

    $listen('/usr/sbin/nginx');
    expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([
        'nginx is using port 80 on new-box, which apps with domains need. ServerOS won’t stop it, so free the port first.',
        'nginx is using port 443 on new-box, which apps with domains need. ServerOS won’t stop it, so free the port first.',
    ]);

    // Its own proxy, or none at all.
    foreach (['nginx', 'none'] as $proxy) {
        $to->forceFill(['proxy' => $proxy])->save();
        expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([]);
    }
    config()->set('daemon.external_proxy_since', '9.0.0');
    expect(implode("\n", moveCheck($workspace, $url, $to)['blocking']))->toContain('The daemon on new-box is too old to deploy without a reverse proxy');

    // Without a domain there's nothing for the proxy to serve.
    $to->forceFill(['proxy' => 'caddy'])->save();
    DaemonJob::query()->where('machine_id', $from->id)->where('service', 'shop')->delete();
    expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([]);
});

test('a move takes off the memory the target already uses', function () {
    [$workspace, , $to, $url] = moveSetup();
    $line = 'new-box has less free memory than old-box uses now.';

    expect(moveCheck($workspace, $url, $to)['warnings'])->not->toContain($line);

    // 16 GB, 15 of them used, for an old machine that uses 2.
    $to->forceFill(['memory_used_mb' => 15 * 1024])->save();
    expect(moveCheck($workspace, $url, $to)['warnings'])->toContain($line);
});

test('a move warns when the target has backups off', function () {
    [$workspace, , $to, $url] = moveSetup();
    $line = 'Backups are off on new-box. Turn them on there so what you move is backed up.';

    expect(moveCheck($workspace, $url, $to)['warnings'])->toContain($line);

    $destination = new BackupDestination;
    $destination->forceFill(['workspace_id' => $workspace->id, 'name' => 'Bucket', 'type' => 's3', 'settings' => []])->save();
    $to->forceFill(['backup_schedule' => 'daily', 'backup_destination_id' => $destination->id])->save();
    expect(moveCheck($workspace, $url, $to)['warnings'])->not->toContain($line);
});

test('what a move check says comes in the person’s language', function () {
    $source = file_get_contents(app_path('Support/Machines/MachineMoveCheck.php')).file_get_contents(app_path('Http/Controllers/MachineMoveController.php'));
    preg_match_all("/(?:self::say|trans_choice|__)\\('([^']+)'/u", $source, $found);
    expect(count($found[1]))->toBeGreaterThan(20);
    foreach (['de', 'es', 'hi', 'zh-CN'] as $code) {
        $strings = json_decode((string) file_get_contents(lang_path("{$code}.json")), true);
        expect(array_values(array_diff($found[1], array_keys($strings))))->toBe([], "lang/{$code}.json doesn’t have every string of the move check");
    }

    [$workspace, , $to, $url] = moveSetup();
    foreach ([
        'de' => 'Auf new-box sind Backups ausgeschaltet. Schalten Sie sie dort ein',
        'zh-CN' => 'new-box 上的备份已关闭',
    ] as $code => $line) {
        $workspace->owner->forceFill(['locale' => $code])->save();
        expect(implode("\n", moveCheck($workspace, $url, $to)['warnings']))->toContain($line);
    }
});

test('nothing to move is a blocker', function () {
    [$workspace, $from, $to] = moveSetup();
    $to->forceFill(['inventory' => ['services' => []]])->save();

    $check = $this->actingAs($workspace->owner)
        ->postJson($workspace->url('machines/'.$to->id.'/move-check'), ['to' => $from->id])
        ->assertOk()->json();

    expect($check['ready'])->toBeFalse()
        ->and($check['blocking'])->toContain('Nothing on new-box was deployed by ServerOS, so there’s nothing to move.');
});
