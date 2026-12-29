<?php

use App\Models\Integration;
use App\Models\Workspace;
use App\Models\WorkspaceAiKey;
use App\Support\Integrations\IntegrationProviders;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\FakeOpenBao;

beforeEach(function () {
    Sleep::fake();
    $this->withoutDefer();
    $this->withoutVite();
    // Pages that load from the provider's API get a refusal, not a request
    // leaving the test: the page still renders with its "couldn't be reached"
    // note, which is all the layout prop test needs.
    Http::fake(['*' => Http::response([], 503)]);
});

/** An account of $provider with the least the page needs to render, and its Inertia props. */
function layoutPage(Workspace $workspace, string $provider): array
{
    $credentials = $provider === 'openbao'
        ? ['url' => 'https://bao.example.com:8200', 'secret' => FakeOpenBao::TOKEN, 'mount' => 'secret', 'namespace' => '']
        : ['token' => 'fake-token-0123456789abcdef'];
    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => $provider,
        'label' => $provider,
        'fingerprint' => Integration::fingerprintOf($provider, $credentials),
        'credentials' => $credentials,
        'meta' => $provider === 'openbao' ? ['address' => $credentials['url'], 'mount' => 'secret', 'kv' => 2, 'auth' => 'token'] : [],
        'status' => Integration::CONNECTED,
    ]);

    $response = test()->actingAs($workspace->owner)->get($workspace->url('/integrations/'.$integration->id));
    $integration->delete();

    return $response->assertOk()->viewData('page')['props'];
}

test('the account page shows the details column for OpenBao and its own panels for every other provider', function () {
    $workspace = Workspace::factory()->create();
    // AI accounts keep their key in the workspace, not on the account row: an
    // account with none is treated as gone and 404s.
    foreach (['anthropic', 'openai', 'openrouter', 'ollama'] as $ai) {
        WorkspaceAiKey::query()->create(['workspace_id' => $workspace->id, 'provider' => $ai, 'key' => 'fake-ai-key-0123456789', 'hint' => '…6789']);
    }

    $providers = array_keys(app(IntegrationProviders::class)->all());
    expect($providers)->toContain('openbao', 'hetzner');

    foreach ($providers as $key) {
        $props = layoutPage($workspace, $key);
        expect($props['hasOwnPanels'])->toBe($key !== 'openbao', "{$key} should ".($key === 'openbao' ? 'not ' : '').'have panels of its own');
    }
});
