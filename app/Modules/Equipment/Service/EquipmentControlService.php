<?php

namespace App\Modules\Equipment\Service;

use App\Core\DataScope\DataScopeGuard;
use App\Core\Exceptions\ApiException;
use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentCommand;
use App\Modules\System\Model\User;
use App\Modules\System\Service\OperationLogService;
use App\Modules\System\ValueObject\OperationLogEntry;
use Illuminate\Support\Facades\DB;
use Throwable;

class EquipmentControlService
{
    public function __construct(
        private readonly DataScopeGuard $scope,
        private readonly SimulatorTransport $transport,
        private readonly OperationLogService $logs,
    ) {}

    public function supported(Equipment $equipment): bool
    {
        return (bool) config('equipment.simulator_control_enabled')
            && in_array($equipment->code, config('equipment.simulator_devices', []), true);
    }

    /** @param array{request_id: string, action: string, reason: string, parameters?: array<string, float|int>} $data */
    public function execute(Equipment $equipment, User $actor, array $data): EquipmentCommand
    {
        $this->scope->ensure($equipment);
        if (! $this->supported($equipment)) {
            throw new ApiException('该设备未启用模拟器控制', 422);
        }
        $command = DB::transaction(function () use ($equipment, $actor, $data): EquipmentCommand {
            $locked = Equipment::query()->lockForUpdate()->findOrFail($equipment->id);
            $existing = EquipmentCommand::query()->where('request_id', $data['request_id'])->first();
            if ($existing !== null) {
                if ($existing->equipment_id !== $equipment->id || $existing->requested_by_id !== $actor->id
                    || $existing->action !== $data['action'] || $existing->reason !== $data['reason']
                    || ($existing->parameters ?? []) != ($data['parameters'] ?? [])) {
                    throw new ApiException('请求标识已用于其他操作', 409);
                }

                return $existing;
            }
            if (! $locked->enabled) {
                throw new ApiException('停用设备不能执行控制操作', 422);
            }
            $pendingCommand = EquipmentCommand::query()->where('equipment_id', $locked->id)->where('status', 'pending');
            $expiredCount = (clone $pendingCommand)->where('expires_at', '<=', now())
                ->update(['status' => 'timeout', 'result_message' => '指令超时，执行结果未知']);
            if ($expiredCount < 1 && $pendingCommand->exists()) {
                throw new ApiException('该设备有执行中的指令，请稍后重试', 409);
            }
            $command = EquipmentCommand::query()->create([
                ...$data, 'equipment_id' => $locked->id, 'requested_by_id' => $actor->id,
                'status' => 'pending', 'expires_at' => now()->addSeconds(15),
            ]);
            $this->logs->record(new OperationLogEntry(
                action: 'equipment.simulator.control', actionName: '控制设备模拟器',
                objectType: '设备', objectId: $locked->id, objectName: $locked->code,
                after: ['指令' => $command->action, '原因' => $command->reason, '请求标识' => $command->request_id, '参数' => $command->parameters],
            ));

            return $command;
        });
        if (! $command->wasRecentlyCreated) {
            return $command;
        }
        try {
            $result = $this->transport->execute($command, $equipment->code);
        } catch (Throwable $exception) {
            report($exception);
            $result = ['status' => 'timeout', 'message' => '通信异常，执行结果未知，请检查 MQTT 和模拟器及最新采集数据'];
        }
        $command->update(['status' => $result['status'], 'result_message' => $result['message'], 'completed_at' => now()]);

        return $command;
    }
}
