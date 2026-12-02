<?php

use App\Modules\Process\Model\Process;
use App\Modules\Product\Model\Product;
use App\Modules\Quality\Model\InspectionItem;
use App\Modules\Quality\Model\QualityPlan;
use Illuminate\Support\Facades\DB;

/** @param array<string, mixed> $overrides */
function planPayload(array $overrides = []): array
{
    $product = Product::factory()->create();
    $process = Process::factory()->create(['requires_inspection' => true]);
    $item = InspectionItem::factory()->create();

    return [
        'code' => 'QP-'.fake()->unique()->numerify('####'),
        'name' => '装配过程检验',
        'product_id' => $product->id,
        'inspection_type' => 'ipqc',
        'process_id' => $process->id,
        'version' => 'V1',
        'valid_from' => now()->subDay()->toDateString(),
        'valid_to' => null,
        'is_active' => true,
        'items' => [$item->id],
        ...$overrides,
    ];
}

it('creates a plan and returns its item snapshot data', function () {
    $actor = userWithPermissions(['quality.plans.index', 'quality.plans.create']);
    $payload = planPayload();

    bearer($actor)->postJson('/api/v1/quality/quality-plans', $payload)
        ->assertOk()
        ->assertJsonPath('data.code', $payload['code'])
        ->assertJsonPath('data.inspection_type', 'ipqc')
        ->assertJsonPath('data.process.id', $payload['process_id'])
        ->assertJsonPath('data.items.0.inspection_item_id', $payload['items'][0])
        ->assertJsonPath('data.overlapping_plans', []);
});

it('requires a process for IPQC and rejects a duplicate version in the same scope', function () {
    $actor = userWithPermissions(['quality.plans.index', 'quality.plans.create']);
    $payload = planPayload();

    bearer($actor)->postJson('/api/v1/quality/quality-plans', [...$payload, 'process_id' => null])
        ->assertStatus(422);

    bearer($actor)->postJson('/api/v1/quality/quality-plans', $payload)->assertOk();

    bearer($actor)->postJson('/api/v1/quality/quality-plans', [...$payload, 'code' => 'QP-DUP-VERSION'])
        ->assertStatus(422)
        ->assertJsonPath('message', '同一产品、检验类型和工序下计划版本不能重复');
});

it('forces OQC plans to have no process and lists them by type', function () {
    $actor = userWithPermissions(['quality.plans.index', 'quality.plans.create']);
    $payload = planPayload(['inspection_type' => 'oqc', 'process_id' => null]);

    bearer($actor)->postJson('/api/v1/quality/quality-plans', $payload)
        ->assertOk()
        ->assertJsonPath('data.process', null);

    bearer($actor)->getJson('/api/v1/quality/quality-plans?inspection_type=oqc')
        ->assertOk()
        ->assertJsonPath('data.meta.total', 1)
        ->assertJsonPath('data.items.0.inspection_type', 'oqc');
});

it('reports overlapping active plans and allows disabling one', function () {
    $actor = userWithPermissions(['quality.plans.index', 'quality.plans.create', 'quality.plans.update']);
    $first = planPayload(['code' => 'QP-OLD', 'version' => 'V1', 'valid_from' => now()->subDays(10)->toDateString()]);
    $second = planPayload([
        'code' => 'QP-NEW',
        'version' => 'V2',
        'valid_from' => now()->subDays(2)->toDateString(),
        'product_id' => $first['product_id'],
        'process_id' => $first['process_id'],
        'items' => $first['items'],
    ]);

    $firstId = (int) bearer($actor)->postJson('/api/v1/quality/quality-plans', $first)->json('data.id');
    bearer($actor)->postJson('/api/v1/quality/quality-plans', $second)
        ->assertOk()
        ->assertJsonPath('data.overlapping_plans.0.code', 'QP-OLD');

    bearer($actor)->putJson("/api/v1/quality/quality-plans/{$firstId}", [...$first, 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    expect(QualityPlan::query()->whereKey($firstId)->value('is_active'))->toBeFalse();
});

it('filters plans by a boolean is_active query string', function () {
    $actor = userWithPermissions(['quality.plans.index', 'quality.plans.create']);
    $active = planPayload(['code' => 'QP-ACTIVE']);
    $inactive = planPayload([
        'code' => 'QP-INACTIVE',
        'product_id' => $active['product_id'],
        'process_id' => $active['process_id'],
        'items' => $active['items'],
        'version' => 'V2',
        'is_active' => false,
    ]);

    bearer($actor)->postJson('/api/v1/quality/quality-plans', $active)->assertOk();
    bearer($actor)->postJson('/api/v1/quality/quality-plans', $inactive)->assertOk();

    bearer($actor)->getJson('/api/v1/quality/quality-plans?is_active=true')
        ->assertOk()
        ->assertJsonPath('data.meta.total', 1)
        ->assertJsonPath('data.items.0.code', 'QP-ACTIVE');

    bearer($actor)->getJson('/api/v1/quality/quality-plans?is_active=false')
        ->assertOk()
        ->assertJsonPath('data.meta.total', 1)
        ->assertJsonPath('data.items.0.code', 'QP-INACTIVE');
});

it('denies plan maintenance without the permission', function () {
    $reader = userWithPermissions(['quality.plans.index']);

    bearer($reader)->getJson('/api/v1/quality/quality-plans')->assertOk();
    bearer($reader)->postJson('/api/v1/quality/quality-plans', planPayload())->assertForbidden();
});

it('rejects IPQC plans for processes that do not require inspection', function () {
    $actor = userWithPermissions(['quality.plans.create']);
    $payload = planPayload();
    Process::query()->findOrFail($payload['process_id'])->update(['requires_inspection' => false]);

    bearer($actor)->postJson('/api/v1/quality/quality-plans', $payload)->assertUnprocessable();

    expect(QualityPlan::query()->count())->toBe(0);
});

it('rejects moving an IPQC plan to a process that does not require inspection', function () {
    $actor = userWithPermissions(['quality.plans.create', 'quality.plans.update']);
    $payload = planPayload();
    $planId = bearer($actor)->postJson('/api/v1/quality/quality-plans', $payload)
        ->assertOk()->json('data.id');
    $exemptProcess = Process::factory()->create(['requires_inspection' => false]);

    bearer($actor)->putJson("/api/v1/quality/quality-plans/{$planId}", [
        ...$payload,
        'process_id' => $exemptProcess->id,
    ])->assertUnprocessable();

    expect(QualityPlan::query()->findOrFail($planId)->process_id)->toBe($payload['process_id']);
});

it('lists overlapping plans without increasing queries for every row', function () {
    $actor = userWithPermissions(['quality.plans.index']);
    $first = QualityPlan::factory()->create();
    QualityPlan::factory()->create([
        'product_id' => $first->product_id,
        'inspection_type' => $first->inspection_type,
        'process_id' => $first->process_id,
        'version' => 'V2',
    ]);

    $connection = DB::connection();
    $connection->enableQueryLog();

    try {
        $connection->flushQueryLog();
        bearer($actor)->getJson('/api/v1/quality/quality-plans?per_page=1')
            ->assertOk()->assertJsonCount(1, 'data.items.0.overlapping_plans');
        $singleCount = count($connection->getQueryLog());
        $connection->flushQueryLog();
        bearer($actor)->getJson('/api/v1/quality/quality-plans?per_page=2')
            ->assertOk()->assertJsonCount(1, 'data.items.0.overlapping_plans')
            ->assertJsonCount(1, 'data.items.1.overlapping_plans');

        expect(count($connection->getQueryLog()))->toBeLessThanOrEqual($singleCount);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});
