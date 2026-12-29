<?php

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\Deploys\DeployFailure;
use App\Support\Workflows\WorkflowEngine;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;

function causeOf(string $phase, string $message, array $tail = [], bool $timedOut = false): ?string
{
    return DeployFailure::fromError($phase, $message, $tail, $timedOut)['cause'] ?? null;
}

test('a snapshot of a stopped container isn’t blamed on disk space', function (): void {
    $why = DeployFailure::fromError('dump', 'docker exited 1', [
        'Error response from daemon: container efa4977e533b9227c68f06c06592551638b82af7fb4136854d25117edbabc7a2 is not running',
    ]);

    expect($why['cause'])->toContain('container isn’t running')
        ->and($why['fix'])->toContain('Snapshot data before each deploy');
});

test('a template bound to an address the machine doesn’t have says so, not "fix the build"', function (): void {
    expect(causeOf('build', 'docker compose up exited 1', [
        'Container serveros-pgtest-postgres-1 Starting',
        'Error response from daemon: failed to set up container networking: driver failed programming external connectivity on endpoint serveros-pgtest-postgres-1 (9cbb1457f52a): failed to bind host port 172.17.0.1:5432/tcp: cannot assign requested address',
    ]))->toContain('address this machine doesn’t have');
});

test('a stopped Caddy says to start it, not just "check systemctl"', function (): void {
    $why = DeployFailure::fromError('proxy', 'caddy reload failed', [
        '{"level":"warn","msg":"Caddyfile input is not formatted; run \'caddy fmt --overwrite\' to fix inconsistencies"}',
        'Error: sending configuration to instance: performing request: Post "http://localhost:2019/load": dial tcp [::1]:2019: connect: connection refused',
    ]);

    expect($why['cause'])->toContain('Caddy')
        ->and($why['command'])->toBe('systemctl enable --now caddy');
});

test('each common cause is recognised from its output', function (string $phase, string $message, array $tail, string $expected): void {
    expect(causeOf($phase, $message, $tail))->toContain($expected);
})->with([
    'no docker' => ['build', 'Failed to find executable docker', [], 'Docker isn’t installed'],
    'no compose plugin' => ['build', 'docker compose up exited 1', ["docker: 'compose' is not a docker command."], 'without its build and Compose plugins'],
    'disk' => ['build', 'docker build failed at Step 7, exited 1', ['ERROR: failed to solve: write /var/lib/docker/tmp/x: no space left on device'], 'ran out of disk space'],
    'node heap' => ['build', 'docker build exited 1', ['FATAL ERROR: Reached heap limit Allocation failed - JavaScript heap out of memory'], 'ran out of memory'],
    'killed' => ['build', 'docker build exited 137', ['#12 41.3 Killed'], 'ran out of memory'],
    'private repo' => ['fetch', 'git fetch exited 128', ["fatal: could not read Username for 'https://github.com': terminal prompts disabled"], 'private, or the address is wrong'],
    'dns' => ['build', 'docker build exited 1', ['npm ERR! getaddrinfo EAI_AGAIN registry.npmjs.org', 'curl: (6) Could not resolve host: deb.debian.org'], 'couldn’t reach the internet'],
    'hub limit' => ['build', 'docker build exited 1', ['ERROR: toomanyrequests: You have reached your unauthenticated pull rate limit.'], 'download limit'],
    'bad image' => ['build', 'docker build exited 1', ['ERROR: failed to solve: node:99-alpine: docker.io/library/node:99-alpine: not found', 'manifest for node:99-alpine not found: manifest unknown'], 'name or tag is wrong'],
    'port taken' => ['build', 'docker compose up exited 1', ['Error response from daemon: driver failed programming external connectivity: Bind for 127.0.0.1:3000 failed: port is already allocated'], 'already taken'],
    'no build script' => ['build', 'docker build failed at Step 6, exited 1', ['npm ERR! Missing script: "build"'], 'no build script'],
    'lockfile' => ['build', 'docker build exited 1', ['npm ERR! `npm ci` can only install packages when your package.json and package-lock.json or npm-shrinkwrap.json are in sync.'], 'package-lock.json'],
    'node version' => ['build', 'docker build exited 1', ['error my-app@1.0.0: The engine "node" is incompatible with this module. Expected version ">=20". Got "18.19.0"'], 'version of Node.js'],
    'php version' => ['build', 'docker build exited 2', ['  Problem 1', '    - Root composer.json requires php ^8.3 but your php version (8.2.12) does not satisfy that requirement.'], 'version of PHP'],
    'composer' => ['build', 'docker build exited 2', ['Your lock file does not contain a compatible set of packages. Please run composer update.'], 'Composer couldn’t install'],
    'pip' => ['build', 'docker build exited 1', ['ERROR: Could not find a version that satisfies the requirement django==9.0', 'ERROR: No matching distribution found for django==9.0'], 'pip couldn’t find'],
    'missing file' => ['build', 'docker build exited 1', ['ERROR: failed to solve: failed to compute cache key: failed to calculate checksum of ref abc::xyz: "/dist": not found'], 'isn’t in the repository'],
    'env var' => ['health', 'release never became healthy: /health returned HTTP 500, expected 200', ['Error: Missing required environment variable DATABASE_URL'], 'DATABASE_URL'],
    'laravel key' => ['health', 'release never became healthy: / returned HTTP 500, expected 200', ['No application encryption key has been specified.'], 'APP_KEY'],
    'not listening' => ['health', 'release never became healthy: port 3000 not accepting connections (Connection refused (os error 111))', [], 'nothing answered on its port'],
    'answers 500' => ['health', 'release never became healthy: /health returned HTTP 502, expected 200', [], 'answers with an error'],
    'never healthy' => ['health', 'release never became healthy: no response within 5s', [], 'never answered its health check'],
]);

test('a timeout says so', function (): void {
    expect(causeOf('build', 'docker build timed out', [], timedOut: true))->toContain('took too long');
});

test('ordinary log lines about environment variables aren’t mistaken for a missing one', function (): void {
    expect(causeOf('build', 'docker build failed at Step 9, exited 2', [
        'Step 4/9 : ENV NODE_ENV production',
        'Reading environment variable PATH from the image',
        'error TS2304: Cannot find name \'foo\'.',
    ]))->toBeNull();
});

test('something it doesn’t recognise keeps the daemon’s words', function (): void {
    expect(DeployFailure::fromError('build', 'docker build failed at Step 9, exited 2', ['src/index.ts(3,1): error TS2304: Cannot find name \'foo\'.']))->toBeNull();
});

test('missing Docker or its plugins offers to install them', function (): void {
    expect(DeployFailure::fromError('build', 'Failed to find executable docker', [])['install'])
        ->toBe(['label' => 'Install Docker', 'packages' => DeployFailure::DOCKER_PACKAGES])
        ->and(DeployFailure::fromError('build', 'docker compose up exited 1', ["docker: 'compose' is not a docker command."])['install']['packages'])
        ->toBe(['docker-buildx', 'docker-compose-v2'])
        ->and(DeployFailure::fromError('build', 'docker build exited 1', ['no space left on device']))->not->toHaveKey('install');
});

test('other kinds of job get a cause and a fix for common failures too', function (string $state, string $message, array $log, ?string $expected): void {
    $job = (new DaemonJob)->forceFill(['kind' => 'update_machine', 'state' => $state, 'error' => ['message' => $message], 'log' => $log]);

    expect(DeployFailure::explain($job)['cause'] ?? null)->toBe($expected);
})->with([
    'disk' => ['failed', 'apt-get exited 100', ['E: Write error - write (28: No space left on device)'], 'The machine ran out of disk space.'],
    'apt lock' => ['failed', 'apt-get exited 100', ['E: Could not get lock /var/lib/dpkg/lock-frontend. It is held by process 1234 (unattended-upgr)'], 'Another install or update is already running on the machine, so the package manager is locked.'],
    'no package' => ['failed', 'E: Unable to locate package nginx-full', [], 'The machine’s package list doesn’t have that package.'],
    'port' => ['failed', 'listen tcp :8080: bind: address already in use', [], 'The port is already taken by something else on this machine.'],
    'dns' => ['failed', 'Temporary failure in name resolution', [], 'The machine couldn’t reach the internet.'],
    'timeout' => ['timed_out', '', [], 'It took too long and was stopped.'],
    'unknown' => ['failed', 'exit 1', [], null],
    'still running' => ['running', 'No space left on device', [], null],
]);

test('a console command’s own output isn’t explained as a machine problem', function (): void {
    $job = (new DaemonJob)->forceFill(['kind' => 'service_exec', 'state' => 'failed', 'error' => ['message' => 'exited 1'], 'log' => ['curl: (6) Could not resolve host: nope']]);

    expect(DeployFailure::explain($job))->toBeNull();
});

test('a workflow step that fails says why, without leaking database or HTTP client details', function (): void {
    $failure = Closure::bind(fn (Throwable $e): string => WorkflowEngine::failure($e), null, WorkflowEngine::class);

    expect($failure(new RuntimeException('Whoever last saved this workflow can no longer manage machines.')))->toBe('Whoever last saved this workflow can no longer manage machines.')
        ->and($failure(new PDOException('SQLSTATE[42S02]: Base table or view not found: workflows')))->not->toContain('SQLSTATE')
        ->and($failure(new ConnectException('cURL error 6 for https://hooks.example.com/secret-token', new Request('POST', 'https://hooks.example.com/secret-token'))))->not->toContain('secret-token')
        ->and($failure(new ConnectionException('cURL error 7 for https://hooks.example.com/secret-token')))->toContain('Couldn’t connect')
        ->and($failure(new LogicException('internal')))->toContain('It’s been logged')
        ->and($failure(new UnexpectedValueException('read error on connection to 10.0.0.5:6379')))->not->toContain('10.0.0.5')
        ->and($failure(new class('read error on connection to 10.0.0.5:6379') extends RuntimeException {}))->not->toContain('10.0.0.5')
        ->and($failure((new ModelNotFoundException)->setModel(Machine::class, [5])))->toContain('was deleted')->not->toContain('App\\Models');
});

test('the most telling line of a failure’s output is picked out', function (array $lines, ?string $expected): void {
    expect(DeployFailure::keyLine($lines))->toBe($expected);
})->with([
    'apt' => [['Reading package lists...', 'Building dependency tree...', 'E: Unable to locate package nginx-full', 'W: some warning'], 'E: Unable to locate package nginx-full'],
    'colours stripped' => [["\e[31merror: permission denied\e[0m", 'done'], 'error: permission denied'],
    'nothing telling' => [['step 1', 'step 2', ''], 'step 2'],
    'empty' => [[], null],
    'not text' => [[['nested'], 42], null],
]);

test('the daemon’s own wording for new deploy failures gets a plain explanation', function (string $phase, string $message, string $expected): void {
    expect(causeOf($phase, $message))->toContain($expected);
})->with([
    'health status' => ['health', 'the health check failed: / answered HTTP 404, expected HTTP 200 (or a redirect)', 'HTTP 404'],
    'health error' => ['health', 'the health check failed: / answered HTTP 502, expected any answer below 500', 'answers with an error'],
    'health refused' => ['health', 'the health check failed: nothing is accepting connections on port 3000', 'nothing answered on its port'],
    'health slow' => ['health', 'the health check failed: no answer from / within 10 seconds', 'in time'],
    'docker missing' => ['docker', 'Docker isn\'t installed on this machine', 'Docker isn’t installed'],
    'docker stopped' => ['docker', 'Docker is installed but isn\'t running', 'isn’t running'],
    'compose missing' => ['docker', 'Docker Compose isn\'t installed on this machine', 'plugins'],
    'buildx missing' => ['docker', 'building without a Dockerfile needs Docker\'s buildx plugin, which isn\'t installed here', 'plugins'],
    'disk' => ['disk', 'only 1.2 GB is free on the disk Docker keeps images on (/var/lib/docker), and a build needs at least 2.0 GB', 'too little free disk space'],
    'pull denied' => ['pull', 'the registry wouldn\'t let this machine pull ghcr.io/acme/api:1', 'turned down the login'],
    'pull missing' => ['pull', 'ghcr.io/acme/api:9 isn\'t in its registry', 'couldn’t be pulled'],
    'timeout' => ['timeout', 'the deploy ran out of time', 'took too long'],
]);

test('a Railpack app it can’t work out says to set a start command', function (): void {
    $why = DeployFailure::fromError('build', 'Railpack couldn\'t tell how to start this app', [], method: 'railpack');

    expect($why['settings'] ?? null)->toBe('start_command');
});

test('a health check failure isn’t blamed on a build line from earlier in the log', function (): void {
    $why = DeployFailure::fromError('health', 'release never became healthy: Connection reset by peer (os error 104)', [
        'npm error Missing script: "build"',
        'Successfully built 008ac12e32fc',
        'health check attempt 5/5: Connection reset by peer (os error 104)',
    ]);

    expect($why['cause'])->toContain('health check')
        ->and($why['cause'])->not->toContain('build script');
});
