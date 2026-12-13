<?php

namespace App\Modules\Equipment\Controller;

use App\Core\DataScope\DataScopeGuard;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Modules\Equipment\FormRequest\EquipmentCommandRequest;
use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentAlarm;
use App\Modules\Equipment\Model\EquipmentCommand;
use App\Modules\Equipment\Resource\EquipmentAlarmResource;
use App\Modules\Equipment\Resource\EquipmentCommandResource;
use App\Modules\Equipment\Resource\EquipmentResource;
use App\Modules\Equipment\Service\EquipmentControlService;
use Illuminate\Http\JsonResponse;

class EquipmentControlController extends Controller
{
    public function __construct(private readonly DataScopeGuard $scope, private readonly EquipmentControlService $controls) {}

    public function show(Equipment $equipment): JsonResponse
    {
        $this->scope->ensure($equipment);
        $alarms = EquipmentAlarm::query()->where('equipment_id', $equipment->id)
            ->whereIn('status', EquipmentAlarm::OPEN_STATUSES)->with(EquipmentAlarm::RELATIONS)->latest('id')->limit(30)->get();
        $commands = EquipmentCommand::query()->where('equipment_id', $equipment->id)->latest('id')->limit(20)->get();

        return ApiResponse::success([
            'equipment' => EquipmentResource::make($equipment->load('latestData'))->resolve(),
            'alarms' => EquipmentAlarmResource::collection($alarms)->resolve(),
            'commands' => EquipmentCommandResource::collection($commands)->resolve(),
            'control_supported' => $this->controls->supported($equipment),
        ]);
    }

    public function store(EquipmentCommandRequest $request, Equipment $equipment): JsonResponse
    {
        return ApiResponse::success(EquipmentCommandResource::make(
            $this->controls->execute($equipment, $request->user(), $request->commandData()),
        )->resolve());
    }
}
