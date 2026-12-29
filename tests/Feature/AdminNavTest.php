<?php

use App\Models\AdminAction;
use App\Models\User;
use App\Support\Admin\AdminPages;
use App\Support\Extensions\AdminNavItem;
use App\Support\Extensions\Extensions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;

/** @return list<array{0: string, 1: list<string>}> */
function adminNavKeys(Extensions $extensions, User $user): array
{
    return array_map(fn (array $group): array => [$group['key'], array_column($group['items'], 'key')], $extensions->adminNavFor($user));
}

test('without the packages, the admin sidebar has only the pages the panel serves itself', function () {
    app()->instance(Extensions::class, $extensions = new Extensions);
    AdminPages::register($extensions);
    $admin = User::factory()->admin()->create();

    expect(adminNavKeys($extensions, $admin))->toBe([
        ['platform', ['pulse']],
    ]);

    Route::middleware('web')->get('admin/nav-test', fn () => Inertia::render('errors/Error'))->name('admin.nav-test');
    $this->actingAs($admin)->get('/oauth/authorize?client_id=none')->assertInertia(fn (Assert $page) => $page->missing('adminNav'));
    $this->actingAs($admin)->get('https://serveros.test/admin/nav-test')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('adminNav.0.key', 'platform')
        ->where('adminNav.0.items.0', [
            'key' => 'pulse', 'label' => 'Pulse', 'icon' => 'heart-pulse', 'href' => '/admin/pulse',
            'components' => [], 'badge' => null, 'external' => true,
        ])
        ->missing('anvilUnread')
        ->missing('supportWaiting'));

    expect($extensions->adminNavFor(User::factory()->create()))->toBe([])
        ->and($extensions->adminNavFor(null))->toBe([]);
});

test('admin sidebar items go where they say, whichever order they were added in', function () {
    $item = fn (string $key, ?string $after = null, ?string $before = null): AdminNavItem => new AdminNavItem(
        key: $key, label: ucfirst($key), icon: 'rocket', path: "/admin/{$key}", group: 'growth', after: $after, before: $before,
    );
    $keys = fn (array $items): array => array_map(fn (AdminNavItem $i): string => $i->key, AdminNavItem::arrange($items));

    expect($keys([$item('reports'), $item('exports'), $item('imports'), $item('jobs'), $item('queues', before: 'reports'), $item('logs', after: 'imports')]))
        ->toBe(['queues', 'reports', 'exports', 'imports', 'logs', 'jobs'])
        ->and($keys([$item('queues', before: 'reports'), $item('logs', after: 'imports'), $item('reports'), $item('exports'), $item('imports'), $item('jobs')]))
        ->toBe(['queues', 'reports', 'exports', 'imports', 'logs', 'jobs'])
        ->and($keys([$item('a'), $item('b'), $item('c', after: 'a', before: 'b'), $item('d', after: 'missing')]))
        ->toBe(['a', 'c', 'b', 'd'])
        ->and($keys([$item('x', after: 'y'), $item('y', after: 'x')]))->toBe(['x', 'y']);

    expect(fn (): AdminNavItem => new AdminNavItem(key: 'k', label: 'K', icon: 'rocket', path: '/k', group: 'nowhere'))
        ->toThrow(InvalidArgumentException::class);
});

test('a package’s models can be what a staff action is about, under the name it gives', function () {
    $extensions = app(Extensions::class);
    $extensions->addAuditTarget('test_admin_user', AdminNavTestModel::class, fn (AdminNavTestModel $m): string => "Model {$m->getKey()}");
    $admin = User::factory()->admin()->create();
    $model = (new AdminNavTestModel)->forceFill(['id' => 7]);

    AdminAction::record($admin, 'test_admin_user.poked', $model);

    $action = AdminAction::query()->sole();
    expect($action->target_type)->toBe('test_admin_user')
        ->and($action->target_id)->toBe(7)
        ->and($action->target_label)->toBe('Model 7')
        ->and(AdminAction::targets())->toMatchArray(['user' => User::class, 'test_admin_user' => AdminNavTestModel::class]);
});

class AdminNavTestModel extends Model
{
    protected $table = 'users';
}
