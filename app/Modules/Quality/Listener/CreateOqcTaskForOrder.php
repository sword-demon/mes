<?php

namespace App\Modules\Quality\Listener;

use App\Modules\Production\Event\ProductionOrderCompleted;
use App\Modules\Production\Model\ProductionOrder;
use App\Modules\Quality\Service\InspectionTaskPlanner;
use Illuminate\Support\Facades\Log;
use Throwable;

class CreateOqcTaskForOrder
{
    public function __construct(
        private readonly InspectionTaskPlanner $planner,
    ) {}

    public function handle(ProductionOrderCompleted $event): void
    {
        $order = ProductionOrder::query()->find($event->productionOrderId);

        if ($order === null || $order->status !== ProductionOrder::COMPLETED) {
            return;
        }

        // OQC is an extra quality gate, not a delivery blocker: a broken plan
        // must not undo a completed order. IPQC keeps failing fast because the
        // process record cannot legally move on without its inspection task.
        try {
            $this->planner->forOrder($order);
        } catch (Throwable $exception) {
            Log::warning('自动创建 OQC 任务失败，订单保持完成状态', [
                'production_order_id' => $order->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
