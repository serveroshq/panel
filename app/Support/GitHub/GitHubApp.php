<?php

namespace App\Support\GitHub;

use App\Models\GitHubAppSetting;
use App\Models\GitHubInstallation;
use App\Models\Workspace;
use App\Support\Edition;
use App\Support\ServiceTemplates\RepositoryDetector;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class GitHubApp
{
    private const API = 'https://api.github.com';

    private const TOKEN_TTL_SECONDS = 50 * 60;

    public static function enabled(): bool
    {
        return collect(['id', 'slug', 'client_id', 'client_secret', 'private_key'])
            ->every(fn (string $key) => filled(self::setting($key)));
    }

    /**
     * One of the app's settings. GITHUB_APP_* in .env decide when they name an
     * app; otherwise a self-hosted install uses the app it saved in Settings.
     */
    public static function setting(string $key): ?string
    {
        if (self::fromEnvironment() || ! Edition::selfHosted()) {
            $value = config("services.github_app.{$key}");

            return is_scalar($value) ? (string) $value : null;
        }

        $stored = self::stored();

        return match ($key) {
            'id' => $stored?->app_id,
            'slug' => $stored?->slug,
            'client_id' => $stored?->client_id,
            'client_secret' => $stored?->client_secret,
            'private_key' => $stored?->private_key,
            'webhook_secret' => $stored?->webhook_secret,
            default => null,
        };
    }

    public static function fromEnvironment(): bool
    {
        return filled(config('services.github_app.id'));
    }

    public static function stored(): ?GitHubAppSetting
    {
        return app(StoredGitHubApp::class)->get();
    }

    /**
     * Checks an app ID and private key belong together by signing in as the
     * app, and returns what GitHub says the app is.
     *
     * @return array{slug: string, name: string|null, owner: string|null, html_url: string|null}|null
     */
    public function describe(string $id, string $privateKey): ?array
    {
        try {
            $response = $this->client()->withToken($this->jwt($id, $privateKey))->get(self::API.'/app');
        } catch (ConnectionException|RuntimeException) {
            return null;
        }
        $slug = $response->json('slug');
        if (! $response->successful() || ! is_string($slug) || $slug === '' || (string) $response->json('id') !== $id) {
            return null;
        }

        return [
            'slug' => $slug,
            'name' => is_string($response->json('name')) ? $response->json('name') : null,
            'owner' => is_string($response->json('owner.login')) ? $response->json('owner.login') : null,
            'html_url' => is_string($response->json('html_url')) ? $response->json('html_url') : null,
        ];
    }

    /**
     * Turns the code GitHub sends back after creating an app from a manifest
     * into the app's settings. The code works once, within an hour.
     *
     * @return array{id: string, slug: string, name: string|null, owner: string|null, html_url: string|null, client_id: string, client_secret: string, pem: string, webhook_secret: string|null}|null
     */
    public function convertManifest(string $code): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,100}$/', $code) !== 1) {
            return null;
        }

        try {
            // No body at all: post() would send [], which GitHub turns down
            // with a 422, and the code only works once.
            $response = $this->client()->send('POST', self::API.'/app-manifests/'.rawurlencode($code).'/conversions');
        } catch (ConnectionException $e) {
            Log::warning('GitHub App manifest conversion: GitHub didn’t answer.', ['error' => $e->getMessage()]);

            return null;
        }
        $app = $response->json();
        if (! $response->successful() || ! is_array($app)) {
            Log::warning('GitHub App manifest conversion failed.', ['status' => $response->status(), 'message' => $response->json('message')]);

            return null;
        }
        foreach (['slug', 'client_id', 'client_secret', 'pem'] as $required) {
            if (! is_string($app[$required] ?? null) || $app[$required] === '') {
                return null;
            }
        }
        if (! is_int($app['id'] ?? null)) {
            return null;
        }

        return [
            'id' => (string) $app['id'],
            'slug' => $app['slug'],
            'name' => is_string($app['name'] ?? null) ? $app['name'] : null,
            'owner' => is_string($app['owner']['login'] ?? null) ? $app['owner']['login'] : null,
            'html_url' => is_string($app['html_url'] ?? null) ? $app['html_url'] : null,
            'client_id' => $app['client_id'],
            'client_secret' => $app['client_secret'],
            'pem' => $app['pem'],
            'webhook_secret' => is_string($app['webhook_secret'] ?? null) ? $app['webhook_secret'] : null,
        ];
    }

    public function installUrl(string $state): string
    {
        return 'https://github.com/apps/'.rawurlencode(self::slug()).'/installations/new?state='.rawurlencode($state);
    }

    public function tokenFor(Workspace $workspace, string $owner, string $repo): ?string
    {
        return $this->installationToken($workspace, $owner, $repo, 'read');
    }

    public function writeTokenFor(Workspace $workspace, string $owner, string $repo): ?string
    {
        return $this->installationToken($workspace, $owner, $repo, 'write');
    }

    /** Reads a repository's pull requests and their reviews too, when the installation allows it. */
    public function reviewTokenFor(Workspace $workspace, string $owner, string $repo): ?string
    {
        return $this->installationToken($workspace, $owner, $repo, 'review') ?? $this->tokenFor($workspace, $owner, $repo);
    }

    public function rest(string $token): PendingRequest
    {
        return $this->client()->withToken($token);
    }

    /** @return array{name: string, email: string}|null */
    public function botIdentity(): ?array
    {
        $slug = (string) self::setting('slug');
        if ($slug === '') {
            return null;
        }
        $login = "{$slug}[bot]";
        $id = Cache::rememberForever("github:bot-id:{$slug}", function () use ($login) {
            try {
                $response = $this->client()->get(self::API.'/users/'.rawurlencode($login));
            } catch (ConnectionException) {
                return null;
            }

            return $response->successful() && is_int($response->json('id')) ? $response->json('id') : null;
        });
        if (! is_int($id)) {
            Cache::forget("github:bot-id:{$slug}");

            return null;
        }

        return ['name' => $login, 'email' => "{$id}+{$login}@users.noreply.github.com"];
    }

    /** @param  'read'|'review'|'write'  $mode */
    private function installationToken(Workspace $workspace, string $owner, string $repo, string $mode): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $installations = $workspace->githubInstallations()
            ->whereRaw('lower(account_login) = ?', [strtolower($owner)])
            ->get();

        foreach ($installations as $installation) {
            $token = $this->repositoryToken($installation, $repo, $mode);
            if ($token !== null) {
                return $token;
            }
        }

        return null;
    }

    public function headCommit(Workspace $workspace, string $owner, string $repo, string $branch): ?string
    {
        $token = $this->tokenFor($workspace, $owner, $repo);
        $client = $token === null ? $this->client() : $this->client()->withToken($token);

        try {
            $response = $client->get(self::API.'/repos/'.rawurlencode($owner).'/'.rawurlencode($repo).'/commits/'.rawurlencode($branch));
        } catch (ConnectionException) {
            return null;
        }
        $sha = $response->json('sha');

        return $response->successful() && is_string($sha) && preg_match('/^[0-9a-f]{40}$/', $sha) === 1 ? $sha : null;
    }

    /**
     * @param  list<array{path: string, mode: string, content: string|null}>  $files
     *
     * @throws RuntimeException
     */
    public function openPullRequest(string $token, string $owner, string $repo, string $base, string $into, string $branch, array $files, string $message, string $title, string $body): string
    {
        $client = $this->client()->timeout(30)->withToken($token);
        $api = self::API.'/repos/'.rawurlencode($owner).'/'.rawurlencode($repo);
        $send = function (string $method, string $path, array $data = []) use ($client, $api): array {
            try {
                $response = $method === 'GET' ? $client->get($api.$path) : $client->post($api.$path, $data);
            } catch (ConnectionException) {
                throw new RuntimeException('GitHub didn’t answer, so no pull request was opened.');
            }
            if (! $response->successful() || ! is_array($response->json())) {
                throw new RuntimeException('GitHub answered '.$response->status().': '.mb_substr((string) ($response->json('message') ?? 'no reason given'), 0, 200));
            }

            return $response->json();
        };

        $tree = $send('GET', "/git/commits/{$base}")['tree']['sha'] ?? null;
        $entries = [];
        foreach ($files as $file) {
            $sha = $file['content'] === null ? null : ($send('POST', '/git/blobs', ['content' => $file['content'], 'encoding' => 'base64'])['sha'] ?? null);
            $entries[] = ['path' => $file['path'], 'mode' => $file['mode'], 'type' => 'blob', 'sha' => $sha];
        }
        $newTree = $send('POST', '/git/trees', ['base_tree' => $tree, 'tree' => $entries])['sha'] ?? null;
        $commit = $send('POST', '/git/commits', ['message' => $message, 'tree' => $newTree, 'parents' => [$base]])['sha'] ?? null;
        $send('POST', '/git/refs', ['ref' => "refs/heads/{$branch}", 'sha' => $commit]);
        $url = $send('POST', '/pulls', ['title' => $title, 'head' => $branch, 'base' => $into, 'body' => $body])['html_url'] ?? null;
        if (! is_string($url) || preg_match('#^https://github\.com/\S+/pull/\d+$#', $url) !== 1) {
            throw new RuntimeException('GitHub opened the pull request but didn’t say where.');
        }

        return $url;
    }

    /**
     * Writes files to a branch and keeps one pull request from it open. The
     * branch starts from the default branch, later runs commit on top of it,
     * and nothing is committed when no file changed. Files on the branch that
     * match $prune and aren't in $files are deleted.
     *
     * @param  array<string, string>  $files  path => content
     * @return array{state: 'opened'|'updated'|'current'|'unchanged', number: int|null, url: string|null, base: string}
     *
     * @throws RuntimeException
     */
    public function syncPullRequest(string $token, string $owner, string $repo, string $branch, array $files, ?string $prune, string $message, string $title, string $body): array
    {
        $client = $this->client()->timeout(30)->withToken($token);
        $api = self::API.'/repos/'.rawurlencode($owner).'/'.rawurlencode($repo);
        $name = "{$owner}/{$repo}";
        $send = function (string $method, string $path, array $data = [], array $allow = []) use ($client, $api, $name): ?array {
            try {
                $response = match ($method) {
                    'GET' => $client->get($api.$path, $data),
                    'PATCH' => $client->patch($api.$path, $data),
                    default => $client->post($api.$path, $data),
                };
            } catch (ConnectionException) {
                throw new RuntimeException(__('GitHub didn’t answer. Try again in a minute.'));
            }
            if (in_array($response->status(), $allow, true)) {
                return null;
            }
            $json = $response->json();
            if (! $response->successful() || ! is_array($json)) {
                throw new RuntimeException(self::failure($response, $name));
            }

            return $json;
        };
        $ref = fn (string $name): string => implode('/', array_map('rawurlencode', explode('/', $name)));

        $default = (string) ($send('GET', '')['default_branch'] ?? '');
        if (strcasecmp($default, $branch) === 0) {
            throw new RuntimeException(__(':branch is the default branch of :repo. Pick another branch, so the files go in through a pull request.', ['branch' => $branch, 'repo' => $name]));
        }
        $existing = $send('GET', '/git/ref/heads/'.$ref($branch), [], [404])['object']['sha'] ?? null;
        $existing = is_string($existing) ? $existing : null;
        $base = $existing ?? ($default === '' ? null : ($send('GET', '/git/ref/heads/'.$ref($default), [], [404, 409])['object']['sha'] ?? null));
        if (! is_string($base)) {
            throw new RuntimeException(__(':repo is empty. Add a first commit on GitHub, then try again.', ['repo' => $name]));
        }
        $tree = $send('GET', '/git/commits/'.$base)['tree']['sha'] ?? null;
        $current = [];
        foreach ((array) ($send('GET', '/git/trees/'.$tree, ['recursive' => '1'])['tree'] ?? []) as $entry) {
            if (is_array($entry) && ($entry['type'] ?? null) === 'blob' && is_string($entry['path'] ?? null)) {
                $current[$entry['path']] = (string) ($entry['sha'] ?? '');
            }
        }

        $entries = [];
        foreach ($files as $path => $content) {
            if (($current[$path] ?? null) !== sha1('blob '.strlen($content)."\0".$content)) {
                $blob = $send('POST', '/git/blobs', ['content' => base64_encode($content), 'encoding' => 'base64'])['sha'] ?? null;
                $entries[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $blob];
            }
        }
        foreach (array_keys($current) as $path) {
            if ($prune !== null && ! isset($files[$path]) && preg_match($prune, $path) === 1) {
                $entries[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null];
            }
        }
        if ($entries !== []) {
            $newTree = $send('POST', '/git/trees', ['base_tree' => $tree, 'tree' => $entries])['sha'] ?? null;
            $commit = $send('POST', '/git/commits', ['message' => $message, 'tree' => $newTree, 'parents' => [$base]])['sha'] ?? null;
            $existing === null
                ? $send('POST', '/git/refs', ['ref' => 'refs/heads/'.$branch, 'sha' => $commit])
                : $send('PATCH', '/git/refs/heads/'.$ref($branch), ['sha' => $commit, 'force' => false]);
        }

        $open = $send('GET', '/pulls', ['head' => $owner.':'.$branch, 'state' => 'open', 'per_page' => 1]) ?? [];
        $pull = is_array($open[0] ?? null) ? $open[0] : null;
        $state = $entries === [] ? 'current' : 'updated';
        if ($pull === null) {
            $pull = $entries === [] && $existing === null ? null
                : $send('POST', '/pulls', ['title' => $title, 'head' => $branch, 'base' => $default, 'body' => $body], [422]);
            $state = $pull === null ? 'unchanged' : 'opened';
        }
        $url = $pull['html_url'] ?? null;
        if ($pull !== null && (! is_string($url) || preg_match('#^https://github\.com/\S+/pull/\d+$#', $url) !== 1 || ! is_int($pull['number'] ?? null))) {
            throw new RuntimeException(__('GitHub opened the pull request but didn’t say where.'));
        }

        return ['state' => $state, 'number' => $pull['number'] ?? null, 'url' => $url, 'base' => $default];
    }

    /** What went wrong, from GitHub's answer, in words for a person. */
    public static function failure(Response $response, string $repo): string
    {
        $message = is_string($response->json('message')) ? $response->json('message') : '';
        if ($response->status() === 429 || ($response->status() === 403 && ($response->header('X-RateLimit-Remaining') === '0' || str_contains(strtolower($message), 'rate limit')))) {
            return __('GitHub’s rate limit was hit. Try again in a few minutes.');
        }

        return match ($response->status()) {
            401, 403 => __('ServerOS’s GitHub App isn’t allowed to do that in :repo. Check what it can reach in Settings › GitHub.', ['repo' => $repo]),
            404 => __('ServerOS can’t find :repo. It may have been renamed or deleted, or taken out of ServerOS’s GitHub App.', ['repo' => $repo]),
            409 => __(':repo is empty. Add a first commit on GitHub, then try again.', ['repo' => $repo]),
            default => __('GitHub answered :status: :message', ['status' => (string) $response->status(), 'message' => mb_substr($message !== '' ? $message : 'no reason given', 0, 200)]),
        };
    }

    public static function signed(string $body, ?string $signature): bool
    {
        $secret = (string) self::setting('webhook_secret');
        if ($secret === '' || ! is_string($signature) || ! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $signature);
    }

    /**
     * The repositories the workspace's GitHub connections share with ServerOS,
     * most recently pushed first, for picking one to deploy. Kept for a minute
     * when every connection answered; a connection changing forgets it.
     *
     * @return list<array{name: string, url: string, private: bool, branch: string, pushed: string, language: string|null}>
     */
    public function repositoriesFor(Workspace $workspace): array
    {
        if (! self::enabled()) {
            return [];
        }

        $list = Cache::remember(self::repositoriesKey($workspace->id), 60, fn (): array => $this->listRepositories($workspace));
        if (! $list['complete']) {
            Cache::forget(self::repositoriesKey($workspace->id));
        }

        return $list['repositories'];
    }

    /** @return array{complete: bool, repositories: list<array{name: string, url: string, private: bool, branch: string, pushed: string, language: string|null}>} */
    private function listRepositories(Workspace $workspace): array
    {
        $found = [];
        $complete = true;
        foreach ($workspace->githubInstallations()->get() as $installation) {
            try {
                $response = $this->asApp()->post(self::API."/app/installations/{$installation->installation_id}/access_tokens", [
                    'permissions' => ['metadata' => 'read'],
                ]);
                if ($response->status() === 404) {
                    $installation->delete();

                    continue;
                }
                $token = $response->json('token');
                $repositories = is_string($token) ? $this->repositories($this->client()->withToken($token), self::API.'/installation/repositories') : null;
            } catch (ConnectionException) {
                $repositories = null;
            }

            if ($repositories === null) {
                $complete = false;

                continue;
            }

            foreach ($repositories as $repository) {
                $name = $repository['full_name'] ?? null;
                if (is_string($name) && $installation->allows((int) ($repository['id'] ?? 0))) {
                    $found[$name] = [
                        'name' => $name,
                        'url' => "https://github.com/{$name}",
                        'private' => ($repository['private'] ?? false) === true,
                        'branch' => (string) ($repository['default_branch'] ?? ''),
                        'pushed' => (string) ($repository['pushed_at'] ?? ''),
                        'language' => is_string($repository['language'] ?? null) ? $repository['language'] : null,
                    ];
                }
            }
        }

        usort($found, fn (array $a, array $b): int => strcmp($b['pushed'], $a['pushed']));

        return ['complete' => $complete, 'repositories' => $found];
    }

    public static function repositoriesKey(int $workspaceId): string
    {
        return "github:repositories:{$workspaceId}";
    }

    /**
     * A repository's branches, with the workspace's token when it's connected.
     * Otherwise the operator's token is used, but only for a public repository,
     * so it never lists the operator's own private ones.
     *
     * @return list<string>|null
     */
    public function branchesFor(Workspace $workspace, string $owner, string $repo): ?array
    {
        $path = self::API.'/repos/'.rawurlencode($owner).'/'.rawurlencode($repo);
        $token = $this->tokenFor($workspace, $owner, $repo);
        $shared = $token === null && filled(config('services.github.token'));
        $client = $this->client()->when(
            $token !== null || $shared,
            fn (PendingRequest $http) => $http->withToken((string) ($token ?? config('services.github.token'))),
        );

        try {
            if ($shared) {
                $found = $client->get($path)->json();
                if (! is_array($found) || ($found['private'] ?? null) !== false || ! RepositoryDetector::isPublic($found)) {
                    return null;
                }
            }

            $names = [];
            // ponytail: up to 500 branches; the dialog adds the current one if it's past that.
            for ($page = 1; $page <= 5; $page++) {
                $response = $client->get("{$path}/branches", ['per_page' => 100, 'page' => $page]);
                $branches = $response->json();
                if (! $response->successful() || ! is_array($branches)) {
                    return $names === [] ? null : $names;
                }
                foreach ($branches as $branch) {
                    if (is_array($branch) && is_string($branch['name'] ?? null)) {
                        $names[] = $branch['name'];
                    }
                }
                if (count($branches) < 100) {
                    break;
                }
            }
        } catch (ConnectionException) {
            return null;
        }

        return $names;
    }

    public static function connected(Workspace $workspace, string $owner): bool
    {
        return $workspace->githubInstallations()->whereRaw('lower(account_login) = ?', [strtolower($owner)])->exists();
    }

    /** @return array<string, mixed>|null */
    public function installation(int $id): ?array
    {
        $response = $this->asApp()->get(self::API."/app/installations/{$id}");

        return $response->successful() && is_array($response->json()) ? $response->json() : null;
    }

    /** @return array{login: string, type: string|null, repository_ids: list<int>|null}|null */
    public function confirmInstaller(string $code, int $installationId): ?array
    {
        try {
            $token = Http::timeout(10)->acceptJson()->post('https://github.com/login/oauth/access_token', [
                'client_id' => self::setting('client_id'),
                'client_secret' => self::setting('client_secret'),
                'code' => $code,
            ])->json('access_token');
            if (! is_string($token) || $token === '') {
                return null;
            }

            $account = $this->installation($installationId)['account'] ?? null;
            if (! is_array($account) || ! is_string($account['login'] ?? null)) {
                return null;
            }
            $login = $account['login'];
            $type = is_string($account['type'] ?? null) ? $account['type'] : null;
            $user = $this->client()->withToken($token);

            if ($type === 'User') {
                $id = $user->get(self::API.'/user')->json('id');

                return is_int($id) && $id === ($account['id'] ?? null)
                    ? ['login' => $login, 'type' => $type, 'repository_ids' => null]
                    : null;
            }

            $membership = $user->get(self::API.'/user/memberships/orgs/'.rawurlencode($login));
            if ($membership->successful() && $membership->json('state') === 'active' && $membership->json('role') === 'admin') {
                return ['login' => $login, 'type' => $type, 'repository_ids' => null];
            }

            $repositories = $this->repositoriesAdministered($user, $installationId);

            return $repositories === null ? null : ['login' => $login, 'type' => $type, 'repository_ids' => $repositories];
        } catch (ConnectionException) {
            return null;
        }
    }

    /** @return list<int>|null */
    private function repositoriesAdministered(PendingRequest $user, int $installationId): ?array
    {
        $theirs = $this->repositories($user, self::API."/user/installations/{$installationId}/repositories");
        $token = $this->asApp()->post(self::API."/app/installations/{$installationId}/access_tokens", [
            'permissions' => ['metadata' => 'read'],
        ])->json('token');
        $all = is_string($token) ? $this->repositories($this->client()->withToken($token), self::API.'/installation/repositories') : null;
        if ($theirs === null || $all === null || $all === []) {
            return null;
        }

        $administered = collect($theirs)
            ->filter(fn (array $repository): bool => ($repository['permissions']['admin'] ?? false) === true)
            ->map(fn (array $repository): int => (int) ($repository['id'] ?? 0))
            ->all();
        $ids = collect($all)->map(fn (array $repository): int => (int) ($repository['id'] ?? 0))->unique()->sort();

        return $ids->every(fn (int $id): bool => $id > 0 && in_array($id, $administered, true)) ? array_values($ids->all()) : null;
    }

    /** @return list<array<string, mixed>>|null */
    private function repositories(PendingRequest $client, string $url): ?array
    {
        $all = [];
        for ($page = 1; $page <= 10; $page++) {
            $response = $client->get($url, ['per_page' => 100, 'page' => $page]);
            $repositories = $response->json('repositories');
            if (! $response->successful() || ! is_array($repositories)) {
                return null;
            }
            foreach ($repositories as $repository) {
                if (is_array($repository)) {
                    $all[] = $repository;
                }
            }
            if (count($repositories) < 100) {
                return $all;
            }
        }

        return null;
    }

    /** @param  'read'|'review'|'write'  $mode */
    private function repositoryToken(GitHubInstallation $installation, string $repo, string $mode = 'read'): ?string
    {
        $write = $mode === 'write';
        $key = 'github:token:'.($mode === 'review' ? 'review:' : '')."{$installation->id}:".strtolower($repo);
        $cached = $write ? null : Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }

        try {
            $response = $this->asApp()->post(self::API."/app/installations/{$installation->installation_id}/access_tokens", [
                'repositories' => [$repo],
                'permissions' => match ($mode) {
                    'write' => ['contents' => 'write', 'pull_requests' => 'write', 'metadata' => 'read'],
                    'review' => ['contents' => 'read', 'pull_requests' => 'read', 'metadata' => 'read'],
                    default => ['contents' => 'read', 'metadata' => 'read'],
                },
            ]);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->status() === 404) {
            $installation->delete();

            return null;
        }

        $token = $response->json('token');
        if (! $response->successful() || ! is_string($token) || ! $this->grantsOnly($installation, $response->json('repositories'))) {
            return null;
        }
        if (! $write) {
            Cache::put($key, $token, self::TOKEN_TTL_SECONDS);
        }

        return $token;
    }

    private function grantsOnly(GitHubInstallation $installation, mixed $repositories): bool
    {
        if ($installation->repository_ids === null) {
            return true;
        }
        if (! is_array($repositories) || $repositories === []) {
            return false;
        }

        return collect($repositories)->every(fn (mixed $repository): bool => is_array($repository) && $installation->allows((int) ($repository['id'] ?? 0)));
    }

    private function asApp(): PendingRequest
    {
        return $this->client()->withToken($this->jwt());
    }

    private function client(): PendingRequest
    {
        return Http::timeout(10)->withHeaders([
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => 'ServerOS',
        ]);
    }

    private function jwt(?string $id = null, ?string $privateKey = null): string
    {
        $key = openssl_pkey_get_private(self::readKey($privateKey ?? (string) self::setting('private_key')));
        if ($key === false) {
            throw new RuntimeException('GITHUB_APP_PRIVATE_KEY isn’t a valid private key.');
        }

        $encode = fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $header = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $encode((string) json_encode([
            'iat' => now()->subMinute()->getTimestamp(),
            'exp' => now()->addMinutes(9)->getTimestamp(),
            'iss' => $id ?? (string) self::setting('id'),
        ]));
        openssl_sign("{$header}.{$payload}", $signature, $key, OPENSSL_ALGO_SHA256);

        return "{$header}.{$payload}.".$encode($signature);
    }

    private static function slug(): string
    {
        $slug = trim((string) self::setting('slug'), " /\t\n");

        return str_contains($slug, '/') ? (string) str($slug)->afterLast('/') : $slug;
    }

    /** A PEM key as GitHub gives it, base64 of one, or one with \n for line breaks. */
    public static function readKey(string $key): string
    {
        $key = trim($key);
        if (! str_contains($key, '-----BEGIN')) {
            $key = (string) base64_decode($key, true);
        }

        return str_replace('\n', "\n", $key);
    }
}
