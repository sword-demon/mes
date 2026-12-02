<?php

use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentMessage;
use App\Modules\Organization\Model\ProductionLine;
use App\Modules\Process\Model\RouteOperation;
use App\Modules\Production\Model\ProcessRecord;
use App\Modules\Production\Model\ProductionOrder;
use App\Modules\Production\Model\ProductionReport;
use App\Modules\Production\Model\ProductionTask;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/**
 * @return array{0: CarbonImmutable, 1: CarbonImmutable}
 */
function oeeWindow(): array
{
    $from = CarbonImmutable::parse('2026-12-02T00:00:00Z');

    return [$from, $from->addHour()];
}

function oeeMessage(Equipment $equipment, CarbonImmutable $at, string $status): void
{
    EquipmentMessage::factory()->create([
        'equipment_id' => $equipment->id,
        'payload' => json_encode([
            'device_code' => $equipment->code,
            'timestamp' => $at->toIso8601String(),
            'status' => $status,
            'temperature' => 40,
            'speed' => 1000,
            'pressure' => 0.6,
            'output' => 1,
        ], JSON_THROW_ON_ERROR),
        'received_at' => $at,
    ]);
}

function oeeReport(
    Equipment $equipment,
    CarbonImmutable $at,
    float $qualified,
    float $defective,
    float $standardHours = 1,
    ?CarbonImmutable $startedAt = null,
    bool $started = true,
): ProductionReport {
    $order = ProductionOrder::factory()->create([
        'status' => ProductionOrder::RELEASED,
        'production_line_id' => $equipment->production_line_id,
    ]);
    $task = ProductionTask::factory()->create([
        'production_order_id' => $order->id,
        'production_line_id' => $equipment->production_line_id,
    ]);
    $operation = RouteOperation::factory()->create([
        'route_id' => $order->route_id,
        'standard_hours' => $standardHours,
    ]);
    ProcessRecord::factory()->create([
        'production_task_id' => $task->id,
        'route_operation_id' => $operation->id,
        'equipment_id' => $equipment->id,
        'status' => ProcessRecord::PROCESSING,
        'started_at' => $started ? ($startedAt ?? $at) : null,
    ]);

    return ProductionReport::factory()->create([
        'production_task_id' => $task->id,
        'route_operation_id' => $operation->id,
        'quantity' => $qualified + $defective,
        'qualified_quantity' => $qualified,
        'defective_quantity' => $defective,
        'reported_at' => $at,
    ]);
}

function getOee(Equipment $equipment, CarbonImmutable $from, CarbonImmutable $to): TestResponse
{
    $actor = userWithPermissions(['equipment.history.index'], 'oee-'.fake()->unique()->numerify('####'));

    return bearer($actor)->getJson('/api/v1/equipments/'.$equipment->id.'/oee?'.http_build_query([
        'from' => $from->toIso8601String(),
        'to' => $to->toIso8601String(),
    ]));
}

it('returns oee above one when output beats the per-piece standard hours', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create(['heartbeat_timeout_seconds' => 3600]);
    oeeMessage($equipment, $from, Equipment::RUNNING);
    oeeReport($equipment, $from->addMinutes(10), 8, 2, 1);

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.loading_seconds', 3600)
        ->assertJsonPath('data.running_seconds', 3600)
        ->assertJsonPath('data.availability', 1)
        ->assertJsonPath('data.performance', 10)
        ->assertJsonPath('data.quality', 0.8)
        ->assertJsonPath('data.oee', 8)
        ->assertJsonPath('data.qualified_quantity', 8)
        ->assertJsonPath('data.defective_quantity', 2);
});

it('keeps idle time in loading time but not in running time', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create(['heartbeat_timeout_seconds' => 1800]);
    oeeMessage($equipment, $from, Equipment::RUNNING);
    oeeMessage($equipment, $from->addMinutes(30), Equipment::IDLE);

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.running_seconds', 1800)
        ->assertJsonPath('data.loading_seconds', 3600)
        ->assertJsonPath('data.availability', 0.5);
});

it('returns zero performance and null quality when the equipment ran without reports', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create(['heartbeat_timeout_seconds' => 3600]);
    oeeMessage($equipment, $from, Equipment::RUNNING);

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.performance', 0)
        ->assertJsonPath('data.quality', null)
        ->assertJsonPath('data.oee', null)
        ->assertJsonPath('data.qualified_quantity', 0)
        ->assertJsonPath('data.defective_quantity', 0);
});

it('returns null rates when the equipment has no loading time', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create();

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.loading_seconds', 0)
        ->assertJsonPath('data.running_seconds', 0)
        ->assertJsonPath('data.availability', null)
        ->assertJsonPath('data.performance', null)
        ->assertJsonPath('data.oee', null);
});

it('returns zero oee when every reported piece is defective', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create(['heartbeat_timeout_seconds' => 3600]);
    oeeMessage($equipment, $from, Equipment::RUNNING);
    oeeReport($equipment, $from->addMinute(), 0, 4, 1);

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.quality', 0)
        ->assertJsonPath('data.performance', 4)
        ->assertJsonPath('data.oee', 0);
});

it('excludes a report or message that lands exactly on the window end', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create(['heartbeat_timeout_seconds' => 60]);
    oeeMessage($equipment, $to, Equipment::RUNNING);
    oeeReport($equipment, $to, 5, 0, 1);

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.loading_seconds', 0)
        ->assertJsonPath('data.qualified_quantity', 0);
});

it('carries a pre-window state into the window until its silence threshold', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create(['heartbeat_timeout_seconds' => 3600]);
    oeeMessage($equipment, $from->subSeconds(10), Equipment::RUNNING);

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.running_seconds', 3590);
});

it('stops a state at the current silence threshold', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create(['heartbeat_timeout_seconds' => 600]);
    oeeMessage($equipment, $from, Equipment::RUNNING);

    getOee($equipment, $from, $to)->assertOk()->assertJsonPath('data.running_seconds', 600);

    $equipment->update(['heartbeat_timeout_seconds' => 1200]);

    getOee($equipment, $from, $to)->assertOk()->assertJsonPath('data.running_seconds', 1200);
});

it('ignores an already stored message whose raw status is no longer mapped', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create([
        'heartbeat_timeout_seconds' => 3600,
        'run_value_map' => [['raw' => 'EXECUTE', 'status' => Equipment::RUNNING]],
    ]);
    oeeMessage($equipment, $from, 'EXECUTE');
    oeeMessage($equipment, $from->addMinutes(10), Equipment::IDLE);

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.running_seconds', 3600)
        ->assertJsonPath('data.loading_seconds', 3600);
});

it('excludes reversed reports and reports for an execution that never started', function () {
    [$from, $to] = oeeWindow();
    $equipment = Equipment::factory()->create(['heartbeat_timeout_seconds' => 3600]);
    oeeMessage($equipment, $from, Equipment::RUNNING);
    $counted = oeeReport($equipment, $from->addMinutes(5), 2, 0, 1);
    $reversed = oeeReport($equipment, $from->addMinutes(6), 9, 0, 1);
    $reversed->update(['type' => ProductionReport::REVERSED]);
    oeeReport($equipment, $from->addMinutes(7), 7, 0, 1, started: false);

    getOee($equipment, $from, $to)
        ->assertOk()
        ->assertJsonPath('data.qualified_quantity', 2)
        ->assertJsonPath('data.performance', 2);
    expect($counted->fresh()->qualified_quantity)->toEqual('2.000');
});

it('returns 401 when no token is provided', function () {
    $equipment = Equipment::factory()->create();
    [$from, $to] = oeeWindow();

    $this->getJson('/api/v1/equipments/'.$equipment->id.'/oee?'.http_build_query([
        'from' => $from->toIso8601String(),
        'to' => $to->toIso8601String(),
    ]))->assertUnauthorized();
});

it('returns 403 without the equipment history permission', function () {
    $equipment = Equipment::factory()->create();
    [$from, $to] = oeeWindow();

    bearer(userWithPermissions([]))->getJson('/api/v1/equipments/'.$equipment->id.'/oee?'.http_build_query([
        'from' => $from->toIso8601String(),
        'to' => $to->toIso8601String(),
    ]))->assertForbidden();
});

it('returns 422 when the window ends at or before it starts', function () {
    $equipment = Equipment::factory()->create();
    [$from] = oeeWindow();

    getOee($equipment, $from, $from)
        ->assertUnprocessable()
        ->assertJsonPath('message', '结束时间必须晚于开始时间');
});

it('hides quantities whose task is outside the caller line but still returns availability', function () {
    [$from, $to] = oeeWindow();
    $lineA = ProductionLine::factory()->create();
    $lineB = ProductionLine::factory()->create();
    $equipment = Equipment::factory()->create([
        'production_line_id' => $lineA->id,
        'workshop_id' => $lineA->workshop_id,
        'heartbeat_timeout_seconds' => 3600,
    ]);
    oeeMessage($equipment, $from, Equipment::RUNNING);
    oeeReport($equipment, $from->addMinutes(10), 8, 2, 1);
    $equipment->update([
        'production_line_id' => $lineB->id,
        'workshop_id' => $lineB->workshop_id,
    ]);

    $lineUser = userWithPermissions(['equipment.history.index', 'data.scope.line'], 'oee-line');
    $lineUser->update(['factory_id' => $lineB->workshop->factory_id]);
    $lineUser->productionLines()->sync([$lineB->id]);

    bearer($lineUser)->getJson('/api/v1/equipments/'.$equipment->id.'/oee?'.http_build_query([
        'from' => $from->toIso8601String(),
        'to' => $to->toIso8601String(),
    ]))->assertOk()
        ->assertJsonPath('data.availability', 1)
        ->assertJsonPath('data.qualified_quantity', 0)
        ->assertJsonPath('data.performance', 0)
        ->assertJsonPath('data.quality', null);

    $originalLine = userWithPermissions(['equipment.history.index', 'data.scope.line'], 'oee-origin');
    $originalLine->update(['factory_id' => $lineA->workshop->factory_id]);
    $originalLine->productionLines()->sync([$lineA->id]);

    bearer($originalLine)->getJson('/api/v1/equipments/'.$equipment->id.'/oee?'.http_build_query([
        'from' => $from->toIso8601String(),
        'to' => $to->toIso8601String(),
    ]))->assertForbidden()
        ->assertJsonPath('message', '该数据不在您的数据范围内');
});
