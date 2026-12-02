<?php

namespace App\Modules\Quality\Model;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $quality_plan_id
 * @property int $inspection_item_id
 * @property int $sort_order
 */
#[Fillable(['quality_plan_id', 'inspection_item_id', 'sort_order'])]
#[Table('mes_quality_plan_items')]
class QualityPlanItem extends Model
{
    /**
     * @return BelongsTo<QualityPlan, $this>
     */
    public function qualityPlan(): BelongsTo
    {
        return $this->belongsTo(QualityPlan::class);
    }

    /**
     * @return BelongsTo<InspectionItem, $this>
     */
    public function inspectionItem(): BelongsTo
    {
        return $this->belongsTo(InspectionItem::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }
}
