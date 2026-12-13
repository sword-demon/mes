<?php

use App\Modules\System\Model\Permission;
use Illuminate\Support\Facades\DB;

it('resolves roles once while authorizing and scoping a dashboard request', function () {
    $actor = userWithPermissions(['dashboard.overview']);
    $request = bearer($actor);
    DB::enableQueryLog();
    DB::flushQueryLog();

    $request->getJson('/api/v1/dashboard/today')->assertOk();

    $roleQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], '"sys_roles"'));
    DB::disableQueryLog();
    expect($roleQueries->count())->toBeLessThanOrEqual(2);
});

it('refreshes permission decisions after a role grant is revoked between requests', function () {
    $actor = userWithPermissions(['dashboard.overview']);
    bearer($actor)->getJson('/api/v1/dashboard/today')->assertOk();
    $permission = Permission::query()->where('code', 'dashboard.overview')->firstOrFail();
    $actor->roles()->firstOrFail()->permissions()->detach($permission);

    bearer($actor)->getJson('/api/v1/dashboard/today')->assertForbidden();
});
