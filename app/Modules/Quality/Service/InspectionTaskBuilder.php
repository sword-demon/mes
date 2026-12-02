<?php

namespace App\Modules\Quality\Service;

use App\Core\Exceptions\ApiException;
use App\Modules\Process\Model\RouteOperation;
use App\Modules\Production\Model\ProcessRecord;
use App\Modules\Production\Model\ProductionOrder;
use App\Modules\Quality\Model\InspectionItem;
use App\Modules\Quality\Model\InspectionTask;
use App\Modules\Quality\Model\QualityPlan;
use App\Modules\System\Service\OperationLogService;
use App\Modules\System\ValueObject\OperationLogEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InspectionTaskBuilder
{
    public function __construct(
        private readonly OperationLogService $operationLogs,
    ) {}

    /**
     * @param  Collection<int, InspectionItem>  $items
     *
     * @throws ApiException
     */
    public function create(
        ProductionOrder $order,
        ?ProcessRecord $record,
        ?RouteOperation $operation,
        string $type,
        string $source,
        ?QualityPlan $plan,
        Collection $items,
        ?string $remark = null,
    ): InspectionTask {
        if ($items->isEmpty()) {
            throw new ApiException('没有可用的检验项目，不能创建检验任务', 422);
        }

        return DB::transaction(function () use ($order, $record, $operation, $type, $source, $plan, $items, $remark): InspectionTask {
            $task = InspectionTask::query()->create([
                'production_order_id' => $order->id,
                'quality_plan_id' => $plan?->id,
                'process_record_id' => $record?->id,
                'route_operation_id' => $operation?->id,
                'inspection_cycle' => $record === null ? 0 : $record->inspection_cycle,
                'inspection_type' => $type,
                'source' => $source,
                'remark' => $remark,
            ]);

            $sync = [];

            foreach ($items->values() as $item) {
                if ($item->standard === null) {
                    throw new ApiException("检验项目「{$item->name}」未维护标准，不能创建检验任务", 422);
                }

                $sync[$item->id] = [
                    'standard_value' => $item->standard->standard_value,
                    'min_value' => $item->standard->min_value,
                    'max_value' => $item->standard->max_value,
                ];
            }

            $task->requiredItems()->sync($sync);

            $this->operationLogs->record(new OperationLogEntry(
                action: 'quality.inspection.create',
                actionName: '新建检验任务',
                objectType: '检验任务',
                objectId: $task->id,
                objectName: $this->taskLabel($task, $order, $type),
                after: [
                    '检验类型' => InspectionTask::TYPE_LABELS[$type] ?? $type,
                    '来源' => InspectionTask::SOURCE_LABELS[$source] ?? $source,
                    '检验项目数量' => count($sync),
                    ...($plan === null ? [] : ['质检计划' => $plan->code]),
                ],
            ));

            return $task;
        });
    }

    private function taskLabel(InspectionTask $task, ProductionOrder $order, string $type): string
    {
        return $order->code.' '
            .($type === InspectionTask::IPQC ? 'IPQC' : 'OQC')
            .'#'.$task->id;
    }
}
