<?php

use App\Core\Exceptions\ApiException;
use App\Modules\Organization\Model\Employee;
use App\Modules\Process\Model\Process;
use App\Modules\Process\Model\RouteOperation;
use App\Modules\Production\Event\ProcessRecordAwaitingInspection;
use App\Modules\Production\Model\ProcessRecord;
use App\Modules\Production\Model\ProductionOrder;
use App\Modules\Production\Model\ProductionTask;
use App\Modules\Production\Service\ProcessRecordService;
use App\Modules\Production\Service\ProductionOrderService;
use App\Modules\Quality\Model\InspectionItem;
use App\Modules\Quality\Model\InspectionTask;
use App\Modules\Quality\Model\QualityPlan;
use App\Modules\Quality\Service\InspectionTaskService;
use App\Modules\Quality\Service\QualityPlanResolver;
use Illuminate\Support\Carbon;

/**
 * @return array{0: ProductionOrder, 1: ProcessRecord, 2: Process}
 */
function planCase(bool $requiresInspection = true): array
{
    $process = Process::factory()->create(['requires_inspection' => $requiresInspection]);
    $order = ProductionOrder::factory()->create(['status' => ProductionOrder::IN_PROGRESS]);
    $operation = RouteOperation::factory()->create([
        'route_id' => $order->route_id,
        'process_id' => $process->id,
        'sequence' => 1,
    ]);
    $task = ProductionTask::factory()->create(['production_order_id' => $order->id]);
    $record = ProcessRecord::factory()->create([
        'production_task_id' => $task->id,
        'route_operation_id' => $operation->id,
        'sequence' => 1,
        'status' => ProcessRecord::PENDING,
    ]);

    return [$order, $record, $process];
}

function qualityItem(string $name = '检验项'): InspectionItem
{
    return InspectionItem::factory()->create(['name' => $name]);
}

function planFor(ProductionOrder $order, Process $process, array $itemIds, array $overrides = []): QualityPlan
{
    $plan = QualityPlan::factory()->create([
        'product_id' => $order->product_id,
        'process_id' => $process->id,
        'inspection_type' => QualityPlan::IPQC,
        'valid_from' => now()->subDay()->toDateString(),
        ...$overrides,
    ]);

    foreach ($itemIds as $index => $itemId) {
        $plan->items()->create(['inspection_item_id' => $itemId, 'sort_order' => $index]);
    }

    return $plan;
}

function completeRecord(ProcessRecord $record): ProcessRecord
{
    $employee = Employee::factory()->create();
    $service = app(ProcessRecordService::class);
    $service->start($record->fresh(), ['employee_id' => $employee->id]);

    return $service->complete($record->fresh());
}

it('auto-creates an IPQC task from the effective plan with a standard snapshot', function () {
    [$order, $record, $process] = planCase();
    $planned = qualityItem('计划项');
    $global = qualityItem('全局项');
    $plan = planFor($order, $process, [$planned->id]);

    completeRecord($record);

    $task = InspectionTask::query()->sole();

    expect($task->inspection_type)->toBe(InspectionTask::IPQC)
        ->and($task->source)->toBe(InspectionTask::SOURCE_PLAN)
        ->and($task->quality_plan_id)->toBe($plan->id)
        ->and($task->requiredItems->pluck('id')->all())->toBe([$planned->id]);

    $pivot = $task->requiredItems->first()->pivot;

    expect((float) $pivot->min_value)->toBe(4.8)
        ->and((float) $pivot->max_value)->toBe(5.2);
});

it('falls back to all enabled items when no plan exists', function () {
    [$order, $record] = planCase();
    $first = qualityItem('A');
    $second = qualityItem('B');

    completeRecord($record);

    $task = InspectionTask::query()->sole();

    expect($task->source)->toBe(InspectionTask::SOURCE_FALLBACK)
        ->and($task->quality_plan_id)->toBeNull()
        ->and($task->requiredItems->pluck('id')->sort()->values()->all())
        ->toBe(collect([$first->id, $second->id])->sort()->values()->all());
});

it('rolls completion back when fallback inspection items are unusable', function (bool $missingStandard) {
    [, $record] = planCase();

    if ($missingStandard) {
        qualityItem()->standard()->delete();
    }

    expect(fn () => completeRecord($record))->toThrow(ApiException::class);

    expect($record->fresh()->status)->toBe(ProcessRecord::PROCESSING);
    expect(InspectionTask::query()->count())->toBe(0);
})->with(['no enabled items' => false, 'missing standard' => true]);

it('does not create a task when the process does not require inspection', function () {
    [$order, $record] = planCase(requiresInspection: false);
    qualityItem();

    $completed = completeRecord($record);

    expect($completed->status)->toBe(ProcessRecord::PENDING_TRANSFER)
        ->and(InspectionTask::query()->count())->toBe(0);
});

it('rolls the completion back when the effective plan is unusable', function () {
    [$order, $record, $process] = planCase();
    $item = qualityItem('失效项');
    planFor($order, $process, [$item->id]);
    $item->update(['status' => false]);

    expect(fn () => completeRecord($record))->toThrow(ApiException::class);

    expect($record->fresh()->status)->toBe(ProcessRecord::PROCESSING)
        ->and(InspectionTask::query()->count())->toBe(0);
});

it('is idempotent per process record and inspection cycle', function () {
    [$order, $record, $process] = planCase();
    $item = qualityItem();
    planFor($order, $process, [$item->id]);

    completeRecord($record);

    event(new ProcessRecordAwaitingInspection($record->id));

    expect(InspectionTask::query()->count())->toBe(1);
});

it('resolves the most recently effective overlapping plan', function () {
    [$order, , $process] = planCase();
    $older = planFor($order, $process, [qualityItem()->id], [
        'version' => 'V1',
        'valid_from' => now()->subDays(10)->toDateString(),
    ]);
    $newer = planFor($order, $process, [qualityItem()->id], [
        'version' => 'V2',
        'valid_from' => now()->subDays(2)->toDateString(),
    ]);

    $resolved = app(QualityPlanResolver::class)->resolve(
        $order->product_id,
        QualityPlan::IPQC,
        $process->id,
    );

    expect($resolved?->id)->toBe($newer->id)
        ->and($resolved?->id)->not->toBe($older->id);
});

it('ignores inactive, future and expired plans', function () {
    [$order, , $process] = planCase();
    planFor($order, $process, [qualityItem()->id], ['is_active' => false]);
    planFor($order, $process, [qualityItem()->id], ['version' => 'FUTURE', 'valid_from' => now()->addDay()->toDateString()]);
    planFor($order, $process, [qualityItem()->id], [
        'version' => 'EXPIRED',
        'valid_from' => now()->subDays(10)->toDateString(),
        'valid_to' => now()->subDays(2)->toDateString(),
    ]);

    expect(app(QualityPlanResolver::class)->resolve($order->product_id, QualityPlan::IPQC, $process->id))
        ->toBeNull();
});

it('creates an OQC task at order completion and attaches it to the last operation', function () {
    $order = ProductionOrder::factory()->create(['status' => ProductionOrder::IN_PROGRESS]);
    $process = Process::factory()->create();
    $operation = RouteOperation::factory()->create([
        'route_id' => $order->route_id,
        'process_id' => $process->id,
        'sequence' => 3,
    ]);
    $item = qualityItem('出货项');
    $plan = QualityPlan::factory()->oqc()->create([
        'product_id' => $order->product_id,
        'valid_from' => now()->subDay()->toDateString(),
    ]);
    $plan->items()->create(['inspection_item_id' => $item->id, 'sort_order' => 0]);

    app(ProductionOrderService::class)->transition($order, 'complete');

    $task = InspectionTask::query()->sole();

    expect($task->inspection_type)->toBe(InspectionTask::OQC)
        ->and($task->source)->toBe(InspectionTask::SOURCE_PLAN)
        ->and($task->quality_plan_id)->toBe($plan->id)
        ->and($task->route_operation_id)->toBe($operation->id)
        ->and($task->process_record_id)->toBeNull();
});

it('skips automatic OQC without a plan and still completes the order', function () {
    $order = ProductionOrder::factory()->create(['status' => ProductionOrder::IN_PROGRESS]);
    RouteOperation::factory()->create(['route_id' => $order->route_id, 'sequence' => 1]);

    app(ProductionOrderService::class)->transition($order, 'complete');

    expect($order->fresh()->status)->toBe(ProductionOrder::COMPLETED)
        ->and(InspectionTask::query()->count())->toBe(0);
});

it('keeps the order completed when the OQC plan is unusable', function () {
    $order = ProductionOrder::factory()->create(['status' => ProductionOrder::IN_PROGRESS]);
    RouteOperation::factory()->create(['route_id' => $order->route_id, 'sequence' => 1]);
    $item = qualityItem('出货失效项');
    $plan = QualityPlan::factory()->oqc()->create([
        'product_id' => $order->product_id,
        'valid_from' => now()->subDay()->toDateString(),
    ]);
    $plan->items()->create(['inspection_item_id' => $item->id, 'sort_order' => 0]);
    $item->update(['status' => false]);

    app(ProductionOrderService::class)->transition($order, 'complete');

    expect($order->fresh()->status)->toBe(ProductionOrder::COMPLETED)
        ->and(InspectionTask::query()->count())->toBe(0);
});

it('uses the plan when a manual task is created', function () {
    [$order, $record, $process] = planCase();
    $planned = qualityItem('计划项');
    $global = qualityItem('全局项');
    $plan = planFor($order, $process, [$planned->id]);
    $record->update(['status' => ProcessRecord::INSPECTING, 'completed_at' => now()]);

    $task = app(InspectionTaskService::class)->create([
        'production_order_id' => $order->id,
        'inspection_type' => 'ipqc',
        'process_record_id' => $record->id,
    ]);

    expect($task->source)->toBe(InspectionTask::SOURCE_MANUAL)
        ->and($task->quality_plan_id)->toBe($plan->id)
        ->and($task->requiredItems->pluck('id')->all())->toBe([$planned->id]);
});

it('flags overlapping active plans in the plan resource', function () {
    [$order, , $process] = planCase();
    $first = planFor($order, $process, [qualityItem()->id], [
        'version' => 'V1',
        'valid_from' => now()->subDays(10)->toDateString(),
    ]);
    $second = planFor($order, $process, [qualityItem()->id], [
        'version' => 'V2',
        'valid_from' => now()->subDays(2)->toDateString(),
    ]);

    $overlaps = $first->fresh()->overlappingPlans();

    expect($overlaps->pluck('id')->all())->toBe([$second->id]);
});

it('batches overlaps by scope and inclusive validity dates including OQC null processes', function () {
    $first = QualityPlan::factory()->create(['valid_from' => '2026-12-01', 'valid_to' => '2026-12-10']);
    $scope = ['product_id' => $first->product_id, 'process_id' => $first->process_id];
    $boundary = QualityPlan::factory()->create([
        ...$scope, 'version' => 'V2', 'valid_from' => '2026-12-10', 'valid_to' => null,
    ]);
    QualityPlan::factory()->create([
        ...$scope, 'version' => 'OLD', 'valid_from' => '2026-11-01', 'valid_to' => '2026-11-30',
    ]);
    QualityPlan::factory()->create([
        ...$scope, 'version' => 'INACTIVE', 'valid_from' => '2026-12-01', 'is_active' => false,
    ]);
    QualityPlan::factory()->create(['valid_from' => '2026-12-01']);
    $oqc = QualityPlan::factory()->oqc()->create([
        'product_id' => $first->product_id, 'valid_from' => '2026-12-01',
    ]);
    $oqcNew = QualityPlan::factory()->oqc()->create([
        'product_id' => $first->product_id, 'version' => 'V2', 'valid_from' => '2026-12-02',
    ]);

    QualityPlan::loadOverlappingPlans(collect([$first, $oqc]));

    expect($first->overlaps->pluck('id')->all())->toBe([$boundary->id]);
    expect($oqc->overlaps->pluck('id')->all())->toBe([$oqcNew->id]);
});

it('resolves plans on the Shanghai business date', function () {
    [$order, , $process] = planCase();
    $plan = planFor($order, $process, [qualityItem()->id], [
        'valid_from' => '2026-11-16',
    ]);

    $resolver = app(QualityPlanResolver::class);

    expect($resolver->resolve($order->product_id, QualityPlan::IPQC, $process->id, Carbon::parse('2026-11-16 00:30:00', 'Asia/Shanghai'))?->id)
        ->toBe($plan->id)
        ->and($resolver->resolve($order->product_id, QualityPlan::IPQC, $process->id, Carbon::parse('2026-11-15 15:59:59', 'UTC')))
        ->toBeNull();
});
