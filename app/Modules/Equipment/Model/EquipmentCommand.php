<?php

namespace App\Modules\Equipment\Model;

use Database\Factories\EquipmentCommandFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $request_id
 * @property int $equipment_id
 * @property int $requested_by_id
 * @property string $action
 * @property array<string, float|int>|null $parameters
 * @property string $reason
 * @property string $status
 * @property string|null $result_message
 * @property Carbon $expires_at
 * @property Carbon|null $completed_at
 */
#[Fillable(['request_id', 'equipment_id', 'requested_by_id', 'action', 'parameters', 'reason', 'status', 'result_message', 'expires_at', 'completed_at'])]
#[Table('mes_equipment_commands')]
#[UseFactory(EquipmentCommandFactory::class)]
class EquipmentCommand extends Model
{
    /** @use HasFactory<EquipmentCommandFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['parameters' => 'array', 'expires_at' => 'datetime', 'completed_at' => 'datetime'];
    }
}
