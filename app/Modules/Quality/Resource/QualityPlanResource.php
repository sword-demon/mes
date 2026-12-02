<?php

namespace App\Modules\Quality\Resource;

use App\Modules\Quality\Model\InspectionTask;
use App\Modules\Quality\Model\QualityPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin QualityPlan */
class QualityPlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'product' => $this->whenLoaded('product', fn () => [
                'id' => $this->product->id,
                'code' => $this->product->code,
                'name' => $this->product->name,
            ]),
            'inspection_type' => $this->inspection_type,
            'inspection_type_label' => InspectionTask::TYPE_LABELS[$this->inspection_type] ?? $this->inspection_type,
            'process' => $this->whenLoaded('process', fn () => $this->process === null ? null : [
                'id' => $this->process->id,
                'code' => $this->process->code,
                'name' => $this->process->name,
            ]),
            'version' => $this->version,
            'valid_from' => $this->valid_from->toDateString(),
            'valid_to' => $this->valid_to?->toDateString(),
            'is_active' => $this->is_active,
            'remark' => $this->remark,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'inspection_item_id' => $item->inspection_item_id,
                'code' => $item->inspectionItem?->code,
                'name' => $item->inspectionItem?->name,
                'unit' => $item->inspectionItem?->unit,
                'standard_value' => $item->inspectionItem?->standard?->standard_value,
                'min_value' => $item->inspectionItem?->standard?->min_value,
                'max_value' => $item->inspectionItem?->standard?->max_value,
                'sort_order' => $item->sort_order,
            ])),
            'overlapping_plans' => $this->whenLoaded('overlaps', fn () => $this->overlaps->map(fn (QualityPlan $plan): array => [
                'id' => $plan->id,
                'code' => $plan->code,
                'name' => $plan->name,
                'version' => $plan->version,
                'valid_from' => $plan->valid_from->toDateString(),
                'valid_to' => $plan->valid_to?->toDateString(),
            ])->values()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
