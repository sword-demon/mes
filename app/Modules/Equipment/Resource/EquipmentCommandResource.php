<?php

namespace App\Modules\Equipment\Resource;

use App\Modules\Equipment\Model\EquipmentCommand;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin EquipmentCommand */
class EquipmentCommandResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'request_id' => $this->request_id,
            'action' => $this->action, 'parameters' => $this->parameters,
            'reason' => $this->reason, 'status' => $this->status === 'pending' && $this->expires_at->isPast() ? 'timeout' : $this->status,
            'result_message' => $this->result_message,
            'requested_by_id' => $this->requested_by_id,
            'created_at' => $this->created_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
        ];
    }
}
