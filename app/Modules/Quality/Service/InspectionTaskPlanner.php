<?php

namespace App\Modules\Quality\Service;

use App\Modules\Process\Model\RouteOperation;
use App\Modules\Production\Model\ProcessRecord;
use App\Modules\Production\Model\ProductionOrder;
use App\Modules\Quality\Model\InspectionTask;
use Illuminate\Support\Facades\Log;

class InspectionTaskPlanner
{
    public function __construct(
        private readonly InspectionItemSetResolver $itemSets,
        private readonly InspectionTaskBuilder $builder,
    ) {}

    public function forProcessRecord(ProcessRecord $record): ?InspectionTask
    {
        $record->loadMissing(['productionTask.productionOrder.product', 'routeOperation.process']);

        $existing = InspectionTask::query()
            ->where('process_record_id', $record->id)
            ->where('inspection_cycle', $record->inspection_cycle)
            ->where('inspection_type', InspectionTask::IPQC)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $order = $record->productionTask->productionOrder;
        $resolved = $this->itemSets->forProcess(
            $order->product_id,
            $record->routeOperation->process_id,
            $record->completed_at ?? now(),
        );

        return $this->builder->create(
            $order,
            $record,
            $record->routeOperation,
            InspectionTask::IPQC,
            $resolved['source'],
            $resolved['plan'],
            $resolved['items'],
        );
    }

    public function forOrder(ProductionOrder $order): ?InspectionTask
    {
        $order->loadMissing('route.operations');
        $resolved = $this->itemSets->forOrder($order->product_id, false);
        $plan = $resolved['plan'];

        if ($plan === null) {
            return null;
        }

        $existing = InspectionTask::query()
            ->where('production_order_id', $order->id)
            ->where('inspection_type', InspectionTask::OQC)
            ->where('quality_plan_id', $plan->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        /** @var RouteOperation|null $operation */
        $operation = $order->route->operations->sortByDesc('sequence')->first();

        if ($operation === null) {
            Log::warning('订单工艺路线没有工序，跳过自动 OQC', [
                'production_order_id' => $order->id,
                'quality_plan_id' => $plan->id,
            ]);

            return null;
        }

        return $this->builder->create(
            $order,
            null,
            $operation,
            InspectionTask::OQC,
            $resolved['source'],
            $plan,
            $resolved['items'],
        );
    }
}
