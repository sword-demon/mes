<?php

namespace App\Modules\Quality\Model;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Task-to-item pivot carrying the standard snapshot taken at creation time.
 *
 * @property int $inspection_task_id
 * @property int $inspection_item_id
 * @property string|null $standard_value
 * @property string|null $min_value
 * @property string|null $max_value
 */
class InspectionTaskItem extends Pivot
{
    protected $table = 'mes_inspection_task_items';

    public $incrementing = true;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'standard_value' => 'decimal:3',
            'min_value' => 'decimal:3',
            'max_value' => 'decimal:3',
        ];
    }
}
