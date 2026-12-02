<?php

use App\Modules\Equipment\Model\Equipment;
use App\Modules\Organization\Model\Employee;
use App\Modules\Organization\Model\ProductionLine;
use App\Modules\Organization\Model\Team;
use App\Modules\Process\Model\Process;
use App\Modules\Process\Model\RouteOperation;
use App\Modules\Production\Model\ProcessRecord;
use App\Modules\Production\Model\ProductionOrder;
use App\Modules\Production\Model\ProductionReport;
use App\Modules\Production\Model\ProductionTask;
use App\Modules\Production\Model\ProductSn;
use App\Modules\Production\Service\ProductionTaskService;
use App\Modules\Production\Service\ProductSnService;
use App\Modules\Quality\Model\InspectionItem;
use App\Modules\Quality\Model\InspectionTask;

/**
 * Splits a released order into one task whose route carries one operation per
 * entry in `$requiresInspection`, then returns the task, its executions in
 * route order and an active operator.
 *
 * @param  array<int, bool>  $requiresInspection
 * @param  array<int, int>  $sequences  explicit route sequences, defaulting to 1..n
 * @return array{0: ProductionTask, 1: Collection<int, ProcessRecord>, 2: Employee}
 */
function flowTask(array $requiresInspection = [false, true], array $sequences = []): array
{
    $order = ProductionOrder::factory()->create([
        'status' => ProductionOrder::RELEASED,
        'planned_quantity' => 10,
    ]);

    foreach ($requiresInspection as $index => $requires) {
        RouteOperation::factory()->create([
            'route_id' => $order->route_id,
            'process_id' => Process::factory()->create(['requires_inspection' => $requires])->id,
            'sequence' => $sequences[$index] ?? $index + 1,
        ]);
    }

    $task = app(ProductionTaskService::class)->split($order, ['planned_quantity' => 10]);
    $records = ProcessRecord::query()
        ->where('production_task_id', $task->id)
        ->orderBy('sequence')
        ->get();
    $team = Team::factory()->create();
    $employee = Employee::factory()->create(['team_id' => $team->id]);

    return [$task, $records, $employee];
}

it('creates a pending execution for every route operation when a task is split', function () {
    [$task, $records] = flowTask([false, true, false]);

    expect($records)->toHaveCount(3)
        ->and($records->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($records->pluck('status')->all())->toBe(array_fill(0, 3, ProcessRecord::PENDING))
        ->and($records->pluck('production_task_id')->unique()->all())->toBe([$task->id]);
});

it('starts an operation and records its operator, equipment and SN', function () {
    [$task, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions(['production.flows.start']);
    $record = $records->first();
    $lineId = ProductionOrder::query()->whereKey($task->production_order_id)->value('production_line_id');
    $line = ProductionLine::query()->findOrFail($lineId);
    $equipment = Equipment::factory()->create([
        'production_line_id' => $line->id,
        'workshop_id' => $line->workshop_id,
        'status' => Equipment::RUNNING,
    ]);
    $sn = ProductSn::factory()->create([
        'sn' => 'MES20261115000001',
        'production_order_id' => $task->production_order_id,
    ]);

    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $equipment->id,
        'sn' => $sn->sn,
    ])->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::PROCESSING)
        ->assertJsonPath('data.status_label', '加工中')
        ->assertJsonPath('data.sn', 'MES20261115000001')
        ->assertJsonPath('data.equipment_id', $equipment->id)
        ->assertJsonPath('data.equipment.code', $equipment->code)
        ->assertJsonPath('data.employee.id', $employee->id)
        ->assertJsonPath('data.team.id', $employee->team_id)
        ->assertJsonPath('data.production_task.id', $task->id)
        ->assertJsonPath('data.production_order.id', $task->production_order_id)
        ->assertJsonPath('data.route_operation.sequence', 1)
        ->assertJsonPath('data.route_operation.process.requires_inspection', false);

    expect($record->fresh()->started_at)->not->toBeNull();
});

it('rejects a serial number that is unknown, voided or from another order', function () {
    [$task, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions(['production.flows.start']);
    $record = $records->first();
    $foreign = ProductSn::factory()->create();
    $voided = ProductSn::factory()->create([
        'production_order_id' => $task->production_order_id,
        'status' => ProductSn::VOIDED,
    ]);
    $url = "/api/v1/production/process-records/{$record->id}/start";

    bearer($actor)->postJson($url, ['employee_id' => $employee->id, 'sn' => $foreign->sn])
        ->assertStatus(422);

    bearer($actor)->postJson($url, ['employee_id' => $employee->id, 'sn' => $voided->sn])
        ->assertStatus(422);

    bearer($actor)->postJson($url, ['employee_id' => $employee->id, 'sn' => 'MES20990101000001'])
        ->assertStatus(422);

    expect($record->fresh()->status)->toBe(ProcessRecord::PENDING);
});

it('rejects starting an operation with unavailable equipment', function () {
    [$task, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions(['production.flows.start']);
    $record = $records->first();
    $equipment = Equipment::factory()->create(['status' => Equipment::OFFLINE]);

    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $equipment->id,
    ])->assertStatus(422)
        ->assertJsonPath('message', '设备不存在或当前不可用，不能开始工序');

    expect($record->fresh()->status)->toBe(ProcessRecord::PENDING);
});

it('rejects starting an operation with equipment from another production line', function () {
    [$task, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions(['production.flows.start']);
    $record = $records->first();
    $foreignLine = ProductionLine::factory()->create();
    $equipment = Equipment::factory()->create([
        'production_line_id' => $foreignLine->id,
        'workshop_id' => $foreignLine->workshop_id,
        'status' => Equipment::RUNNING,
    ]);

    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $equipment->id,
    ])->assertStatus(422)
        ->assertJsonPath('message', '设备不属于该生产任务的产线');

    expect($record->fresh()->status)->toBe(ProcessRecord::PENDING);
});

it('blocks forward flow once the serial number is voided', function () {
    [$task, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions(['production.flows.start', 'production.flows.complete']);
    $record = $records->first();
    $sn = ProductSn::factory()->create(['production_order_id' => $task->production_order_id]);

    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/start", [
        'employee_id' => $employee->id,
        'sn' => $sn->sn,
    ])->assertOk();

    app(ProductSnService::class)->void($sn, '产品报废');

    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/complete")
        ->assertStatus(422)
        ->assertJsonPath('code', 422);
});

it('refuses to swap the serial number once an operation has started', function () {
    [$task, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions(['production.flows.start', 'production.flows.rework']);
    $record = $records->first();
    $first = ProductSn::factory()->create(['production_order_id' => $task->production_order_id]);
    $second = ProductSn::factory()->create(['production_order_id' => $task->production_order_id]);
    $url = "/api/v1/production/process-records/{$record->id}";

    bearer($actor)->postJson("{$url}/start", ['employee_id' => $employee->id, 'sn' => $first->sn])
        ->assertOk();
    bearer($actor)->postJson("{$url}/rework", ['reason' => '尺寸超差'])
        ->assertOk();

    bearer($actor)->postJson("{$url}/start", ['employee_id' => $employee->id, 'sn' => $second->sn])
        ->assertStatus(422)
        ->assertJsonPath('code', 422);

    expect($record->fresh()->sn)->toBe($first->sn);
});

it('refuses to use one serial number on a second production task', function () {
    [$task, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions(['production.flows.start']);
    $sn = ProductSn::factory()->create(['production_order_id' => $task->production_order_id]);
    $otherTask = ProductionTask::factory()->create([
        'production_order_id' => $task->production_order_id,
        'route_id' => $task->route_id,
        'status' => ProductionTask::IN_PROGRESS,
    ]);
    $other = ProcessRecord::factory()->create([
        'production_task_id' => $otherTask->id,
        'route_operation_id' => $records->first()->route_operation_id,
        'sequence' => 1,
    ]);

    bearer($actor)->postJson("/api/v1/production/process-records/{$records->first()->id}/start", [
        'employee_id' => $employee->id,
        'sn' => $sn->sn,
    ])->assertOk();

    bearer($actor)->postJson("/api/v1/production/process-records/{$other->id}/start", [
        'employee_id' => $employee->id,
        'sn' => $sn->sn,
    ])->assertStatus(422)
        ->assertJsonPath('code', 422);

    expect($other->fresh()->status)->toBe(ProcessRecord::PENDING);
});

it('refuses to start a later operation before the previous one is transferred', function () {
    [, $records, $employee] = flowTask([false, false]);
    $actor = userWithPermissions([
        'production.flows.start',
        'production.flows.complete',
        'production.flows.receive',
    ]);
    [$first, $second] = [$records[0], $records[1]];

    bearer($actor)->postJson("/api/v1/production/process-records/{$second->id}/start", [
        'employee_id' => $employee->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', '上道工序尚未流转，不能开始本道工序');

    bearer($actor)->postJson("/api/v1/production/process-records/{$first->id}/start", [
        'employee_id' => $employee->id,
    ])->assertOk();
    bearer($actor)->postJson("/api/v1/production/process-records/{$first->id}/complete")
        ->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::PENDING_TRANSFER);

    expect($first->fresh()->submitted_at)->not->toBeNull();

    bearer($actor)->postJson("/api/v1/production/process-records/{$first->id}/receive")
        ->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::TRANSFERRED);

    bearer($actor)->postJson("/api/v1/production/process-records/{$second->id}/start", [
        'employee_id' => $employee->id,
    ])->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::PROCESSING);
});

it('treats the lowest route sequence as the first operation', function () {
    [, $records, $employee] = flowTask([false, false], [10, 20]);
    $actor = userWithPermissions(['production.flows.start']);

    bearer($actor)->postJson("/api/v1/production/process-records/{$records[1]->id}/start", [
        'employee_id' => $employee->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', '上道工序尚未流转，不能开始本道工序');

    bearer($actor)->postJson("/api/v1/production/process-records/{$records[0]->id}/start", [
        'employee_id' => $employee->id,
    ])->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::PROCESSING);
});

it('gates submission of an inspection process behind a passed inspection', function () {
    [, $records, $employee] = flowTask([true]);
    $item = InspectionItem::factory()->create(['code' => 'WELD', 'name' => '焊点强度']);
    $actor = userWithPermissions([
        'production.flows.start',
        'production.flows.complete',
        'production.flows.submit',
        'production.flows.receive',
        'quality.inspections.index',
        'quality.inspections.create',
        'quality.inspections.record',
    ]);
    $record = $records->first();
    $url = "/api/v1/production/process-records/{$record->id}";
    $taskUrl = '/api/v1/quality/inspection-tasks';
    $taskPayload = [
        'production_order_id' => $record->productionTask->production_order_id,
        'inspection_type' => 'ipqc',
        'process_record_id' => $record->id,
    ];

    bearer($actor)->postJson("{$url}/start", ['employee_id' => $employee->id])->assertOk();
    bearer($actor)->postJson("{$url}/complete")
        ->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::INSPECTING);

    bearer($actor)->postJson("{$url}/submit")
        ->assertUnprocessable()
        ->assertJsonPath('message', '需检验工序尚未检验通过，不能提交下道');

    $first = InspectionTask::query()
        ->where('process_record_id', $record->id)
        ->whereNull('result')
        ->sole()
        ->id;
    bearer($actor)->postJson("{$taskUrl}/{$first}/record", [
        'items' => [['inspection_item_id' => $item->id, 'measured_value' => 5.3]],
        'remark' => '焊点虚焊',
    ])->assertOk()->assertJsonPath('data.status', 'failed');

    $record->refresh();

    expect($record->status)->toBe(ProcessRecord::REWORKING)
        ->and($record->rework_reason)->toBe('焊点虚焊')
        ->and($record->rework_count)->toBe(1);

    bearer($actor)->postJson("{$url}/start", ['employee_id' => $employee->id])->assertOk();
    bearer($actor)->postJson("{$url}/complete")->assertOk();

    $second = InspectionTask::query()
        ->where('process_record_id', $record->id)
        ->whereNull('result')
        ->sole()
        ->id;
    bearer($actor)->postJson("{$taskUrl}/{$second}/record", [
        'items' => [['inspection_item_id' => $item->id, 'measured_value' => 5]],
    ])->assertOk()->assertJsonPath('data.status', 'passed');
    bearer($actor)->postJson("{$url}/submit")
        ->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::PENDING_TRANSFER);
    bearer($actor)->postJson("{$url}/receive")
        ->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::TRANSFERRED)
        ->assertJsonPath('data.status_label', '已流转');

    $record->refresh();

    expect($record->inspected_at)->not->toBeNull()
        ->and($record->submitted_at)->not->toBeNull()
        ->and($record->received_at)->not->toBeNull();
});

it('no longer exposes direct inspection without measured values', function () {
    [, $records] = flowTask([true]);

    bearer(superAdmin())->postJson("/api/v1/production/process-records/{$records->first()->id}/inspect", [
        'passed' => true,
    ])->assertNotFound();
});

it('records an exception only when a reason is given', function () {
    [, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions([
        'production.flows.start',
        'production.flows.exception',
    ]);
    $record = $records->first();
    $url = "/api/v1/production/process-records/{$record->id}";

    bearer($actor)->postJson("{$url}/start", ['employee_id' => $employee->id])->assertOk();

    bearer($actor)->postJson("{$url}/exception", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason', 'data.errors');

    bearer($actor)->postJson("{$url}/exception", ['reason' => '设备温度失控'])
        ->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::REWORKING)
        ->assertJsonPath('data.exception_reason', '设备温度失控');

    $record->refresh();

    expect($record->exception_at)->not->toBeNull()
        ->and($record->rework_count)->toBe(0);

    bearer($actor)->postJson("{$url}/start", ['employee_id' => $employee->id])
        ->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::PROCESSING);
});

it('refuses an exception on an operation that has not started', function () {
    [, $records, $employee] = flowTask([false, false]);
    $actor = userWithPermissions([
        'production.flows.start',
        'production.flows.exception',
    ]);
    $second = $records[1];

    bearer($actor)->postJson("/api/v1/production/process-records/{$second->id}/exception", [
        'reason' => '想跳过首道工序',
    ])->assertUnprocessable()
        ->assertJsonPath('message', '工序当前状态为「待加工」，不能上报异常');

    bearer($actor)->postJson("/api/v1/production/process-records/{$second->id}/start", [
        'employee_id' => $employee->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', '上道工序尚未流转，不能开始本道工序');
});

it('records a rework reason and counts each rework', function () {
    [, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions([
        'production.flows.start',
        'production.flows.rework',
    ]);
    $record = $records->first();
    $url = "/api/v1/production/process-records/{$record->id}";

    bearer($actor)->postJson("{$url}/start", ['employee_id' => $employee->id])->assertOk();

    bearer($actor)->postJson("{$url}/rework", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason', 'data.errors');

    bearer($actor)->postJson("{$url}/rework", ['reason' => '尺寸超差'])
        ->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::REWORKING)
        ->assertJsonPath('data.rework_reason', '尺寸超差')
        ->assertJsonPath('data.rework_count', 1);

    $record->refresh();

    expect($record->rework_at)->not->toBeNull();
});

it('refuses an operator that does not exist or was disabled', function () {
    [, $records, $employee] = flowTask([false]);
    $actor = userWithPermissions(['production.flows.start']);
    $url = "/api/v1/production/process-records/{$records->first()->id}/start";

    bearer($actor)->postJson($url)->assertUnprocessable()
        ->assertJsonPath('message', '工序执行必须指定操作人员');

    $employee->forceFill(['status' => false])->save();

    bearer($actor)->postJson($url, ['employee_id' => $employee->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', '操作人员不存在或已停用，不能开始工序');
});

it('lists executions filtered by task, order, status and SN', function () {
    [$task, $records] = flowTask([false, false]);
    [$otherTask, $otherRecords] = flowTask([false]);
    $matched = $records->first();
    $matched->update(['sn' => 'SN-FLOW-001']);
    $otherRecords->first()->update(['sn' => 'SN-FLOW-002']);
    $actor = userWithPermissions(['production.flows.index']);

    bearer($actor)->getJson('/api/v1/production/process-records?'.http_build_query([
        'production_task_id' => $task->id,
        'production_order_id' => $task->production_order_id,
        'status' => ProcessRecord::PENDING,
        'sn' => 'SN-FLOW-001',
    ]))->assertOk()
        ->assertJsonPath('data.meta.total', 1)
        ->assertJsonPath('data.items.0.id', $matched->id)
        ->assertJsonPath('data.items.0.sn', 'SN-FLOW-001')
        ->assertJsonPath('data.items.0.status_label', '待加工')
        ->assertJsonPath('data.items.0.production_task.code', $task->code)
        ->assertJsonPath('data.items.0.production_order.code', $task->productionOrder->code)
        ->assertJsonPath('data.items.0.route_operation.process.name', $matched->routeOperation->process->name);

    bearer($actor)->getJson("/api/v1/production/process-records?production_order_id={$otherTask->production_order_id}")
        ->assertOk()
        ->assertJsonPath('data.meta.total', 1);
});

it('requires the matching permission for every flow endpoint', function () {
    [, $records] = flowTask([false]);
    $record = $records->first();
    $actor = userWithPermissions([]);
    $url = "/api/v1/production/process-records/{$record->id}";

    bearer($actor)->getJson('/api/v1/production/process-records')
        ->assertForbidden()
        ->assertJsonPath('code', 403);

    foreach (['start', 'complete', 'submit', 'receive', 'exception', 'rework'] as $action) {
        bearer($actor)->postJson("{$url}/{$action}")
            ->assertForbidden()
            ->assertJsonPath('code', 403);
    }
});

it('rejects starting a second operation on an occupied equipment', function () {
    [$task, $records, $employee] = flowTask([false]);
    $lineId = ProductionOrder::query()->whereKey($task->production_order_id)->value('production_line_id');
    $line = ProductionLine::query()->findOrFail($lineId);
    $equipment = Equipment::factory()->create([
        'production_line_id' => $line->id,
        'workshop_id' => $line->workshop_id,
        'status' => Equipment::RUNNING,
    ]);
    $actor = userWithPermissions(['production.flows.start']);
    bearer($actor)->postJson("/api/v1/production/process-records/{$records->first()->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $equipment->id,
    ])->assertOk();

    $order = ProductionOrder::factory()->create([
        'status' => ProductionOrder::RELEASED,
        'production_line_id' => $line->id,
        'planned_quantity' => 10,
    ]);
    RouteOperation::factory()->create(['route_id' => $order->route_id, 'sequence' => 1]);
    $second = app(ProductionTaskService::class)->split($order, ['planned_quantity' => 10]);
    $other = ProcessRecord::query()->where('production_task_id', $second->id)->firstOrFail();

    bearer($actor)->postJson("/api/v1/production/process-records/{$other->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $equipment->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', '该设备已有加工中或返工中的工序');
});

it('lets the occupying operation enter rework and rejects another operation that tries to', function () {
    [$task, $records, $employee] = flowTask([false]);
    $lineId = ProductionOrder::query()->whereKey($task->production_order_id)->value('production_line_id');
    $line = ProductionLine::query()->findOrFail($lineId);
    $equipment = Equipment::factory()->create([
        'production_line_id' => $line->id,
        'workshop_id' => $line->workshop_id,
        'status' => Equipment::RUNNING,
    ]);
    $actor = userWithPermissions(['production.flows.start', 'production.flows.exception', 'production.flows.rework']);
    $first = $records->first();
    bearer($actor)->postJson("/api/v1/production/process-records/{$first->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $equipment->id,
    ])->assertOk();

    $order = ProductionOrder::factory()->create([
        'status' => ProductionOrder::RELEASED,
        'production_line_id' => $line->id,
        'planned_quantity' => 10,
    ]);
    RouteOperation::factory()->create(['route_id' => $order->route_id, 'sequence' => 1]);
    $secondTask = app(ProductionTaskService::class)->split($order, ['planned_quantity' => 10]);
    $second = ProcessRecord::query()->where('production_task_id', $secondTask->id)->firstOrFail();
    $second->update([
        'status' => ProcessRecord::INSPECTING,
        'equipment_id' => $equipment->id,
        'started_at' => now(),
    ]);

    bearer($actor)->postJson("/api/v1/production/process-records/{$second->id}/exception", [
        'reason' => '尺寸超差',
    ])->assertUnprocessable()
        ->assertJsonPath('message', '该设备已有加工中或返工中的工序');

    bearer($actor)->postJson("/api/v1/production/process-records/{$first->id}/exception", [
        'reason' => '设备报警',
    ])->assertOk()
        ->assertJsonPath('data.status', ProcessRecord::REWORKING);

    bearer($actor)->postJson("/api/v1/production/process-records/{$second->id}/rework", [
        'reason' => '仍被占用',
    ])->assertUnprocessable()
        ->assertJsonPath('message', '该设备已有加工中或返工中的工序');
});

it('freezes the equipment after an effective report and releases it once that report is reversed', function () {
    [$task, $records, $employee] = flowTask([false]);
    $lineId = ProductionOrder::query()->whereKey($task->production_order_id)->value('production_line_id');
    $line = ProductionLine::query()->findOrFail($lineId);
    $equipment = Equipment::factory()->create([
        'production_line_id' => $line->id,
        'workshop_id' => $line->workshop_id,
        'status' => Equipment::RUNNING,
    ]);
    $replacement = Equipment::factory()->create([
        'production_line_id' => $line->id,
        'workshop_id' => $line->workshop_id,
        'status' => Equipment::RUNNING,
    ]);
    $actor = userWithPermissions(['production.flows.start', 'production.flows.exception']);
    $record = $records->first();
    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $equipment->id,
    ])->assertOk();
    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/exception", [
        'reason' => '等待换机',
    ])->assertOk();
    $report = ProductionReport::factory()->create([
        'production_task_id' => $task->id,
        'route_operation_id' => $record->route_operation_id,
        'quantity' => 1,
        'qualified_quantity' => 1,
        'defective_quantity' => 0,
    ]);

    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $replacement->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', '已有有效报工，不能更换设备');

    $report->update(['type' => ProductionReport::REVERSED]);

    bearer($actor)->postJson("/api/v1/production/process-records/{$record->id}/start", [
        'employee_id' => $employee->id,
        'equipment_id' => $replacement->id,
    ])->assertOk()
        ->assertJsonPath('data.equipment_id', $replacement->id);
});
