<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Models\Workspace;

test('an open dashboard can ask which build is live', function (): void {
    $workspace = Workspace::factory()->create();
    $url = $workspace->url().'/panel-version';

    $this->actingAs($workspace->owner)->getJson($url)
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['version' => app(HandleInertiaRequests::class)->version(request())]);

    $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
});
