<?php

use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentAlarm;
use App\Modules\Equipment\Model\EquipmentCommand;
use App\Modules\Equipment\Service\SimulatorTransport;
use App\Modules\System\Service\AccessControlService;
use Database\Seeders\EquipmentControlPermissionSeeder;
use Illuminate\Support\Str;

use function Pest\Laravel\mock;

beforeEach(function () {
    config(['equipment.simulator_control_enabled' => true, 'equipment.simulator_devices' => ['SIM-01']]);
});

it('records a simulator command and its acknowledgement without rewriting telemetry or closing alarms', function () {
    $actor = userWithPermissions(['equipment.simulator.control', 'equipment.monitor.index']);
    $equipment = Equipment::factory()->create(['code' => 'SIM-01', 'status' => Equipment::FAULT]);
    $alarm = EquipmentAlarm::factory()->create(['equipment_id' => $equipment->id]);
    mock(SimulatorTransport::class)->shouldReceive('execute')->once()->andReturn(['status' => 'succeeded', 'message' => '模拟故障已恢复']);
    $payload = ['request_id' => (string) Str::uuid(), 'action' => 'recover', 'reason' => '排查后恢复'];

    bearer($actor)->postJson("/api/v1/equipments/{$equipment->id}/commands", $payload)
        ->assertOk()->assertJsonPath('data.status', 'succeeded');
    bearer($actor)->postJson("/api/v1/equipments/{$equipment->id}/commands", $payload)->assertOk();

    $this->assertDatabaseCount('mes_equipment_commands', 1);
    $this->assertDatabaseHas('mes_equipment_commands', ['equipment_id' => $equipment->id, 'requested_by_id' => $actor->id, 'reason' => '排查后恢复', 'status' => 'succeeded']);
    expect($equipment->fresh()->status)->toBe(Equipment::FAULT);
    expect($alarm->fresh()->status)->toBe($alarm->status);
    bearer($actor)->getJson("/api/v1/equipments/{$equipment->id}/diagnostics")
        ->assertOk()->assertJsonPath('data.control_supported', true)->assertJsonCount(1, 'data.commands')->assertJsonCount(1, 'data.alarms');
});

it('requires authentication and a dedicated control permission', function () {
    $equipment = Equipment::factory()->create(['code' => 'SIM-01']);
    $this->postJson("/api/v1/equipments/{$equipment->id}/commands", [])->assertUnauthorized();
    bearer(userWithPermissions(['equipment.monitor.index']))->postJson("/api/v1/equipments/{$equipment->id}/commands", [])->assertForbidden();
    $this->assertDatabaseCount('mes_equipment_commands', 0);
});

it('rejects devices outside the actor data scope', function () {
    $equipment = Equipment::factory()->create(['code' => 'SIM-01']);
    $actor = userWithPermissions(['equipment.simulator.control', 'data.scope.self']);
    bearer($actor)->postJson("/api/v1/equipments/{$equipment->id}/commands", ['request_id' => (string) Str::uuid(), 'action' => 'restart', 'reason' => '重启'])->assertForbidden();
    $this->assertDatabaseCount('mes_equipment_commands', 0);
});

it('rejects disabled or unsupported devices', function (bool $enabled, string $code) {
    $equipment = Equipment::factory()->create(['code' => $code, 'enabled' => $enabled]);
    bearer(userWithPermissions(['equipment.simulator.control']))->postJson("/api/v1/equipments/{$equipment->id}/commands", ['request_id' => (string) Str::uuid(), 'action' => 'restart', 'reason' => '重启'])->assertUnprocessable();
    $this->assertDatabaseCount('mes_equipment_commands', 0);
})->with([[false, 'SIM-01'], [true, 'REAL-01']]);

it('validates adjustment limits and the operation reason', function () {
    $equipment = Equipment::factory()->create(['code' => 'SIM-01']);
    bearer(userWithPermissions(['equipment.simulator.control']))->postJson("/api/v1/equipments/{$equipment->id}/commands", [
        'request_id' => (string) Str::uuid(), 'action' => 'adjust', 'parameters' => ['temperature' => 80, 'speed' => 1600, 'pressure' => 1],
    ])->assertUnprocessable()->assertJsonPath('data.errors.reason.0', '请填写操作原因')
        ->assertJsonFragment(['parameters.temperature' => ['温度范围为 20–70 ℃']]);
    $this->assertDatabaseCount('mes_equipment_commands', 0);
});

it('blocks concurrent commands and conflicting idempotency keys', function () {
    $equipment = Equipment::factory()->create(['code' => 'SIM-01']);
    $actor = userWithPermissions(['equipment.simulator.control']);
    $command = EquipmentCommand::factory()->create(['equipment_id' => $equipment->id, 'requested_by_id' => $actor->id]);
    bearer($actor)->postJson("/api/v1/equipments/{$equipment->id}/commands", ['request_id' => (string) Str::uuid(), 'action' => 'restart', 'reason' => '重启'])->assertConflict();
    bearer($actor)->postJson("/api/v1/equipments/{$equipment->id}/commands", ['request_id' => $command->request_id, 'action' => 'recover', 'reason' => '恢复'])->assertConflict();
    $this->assertDatabaseCount('mes_equipment_commands', 1);
});

it('persists an unknown outcome when communication fails', function () {
    $equipment = Equipment::factory()->create(['code' => 'SIM-01']);
    mock(SimulatorTransport::class)->shouldReceive('execute')->once()->andThrow(new RuntimeException('offline'));
    bearer(userWithPermissions(['equipment.simulator.control']))->postJson("/api/v1/equipments/{$equipment->id}/commands", ['request_id' => (string) Str::uuid(), 'action' => 'restart', 'reason' => '重启'])
        ->assertOk()->assertJsonPath('data.status', 'timeout');
    $this->assertDatabaseHas('mes_equipment_commands', ['status' => 'timeout']);
});

it('receives a real simulator acknowledgement over MQTT', function () {
    config(['mqtt.host' => '127.0.0.1', 'mqtt.port' => 11883, 'mqtt.factory' => 'F001']);
    $command = EquipmentCommand::factory()->make(['action' => 'restart']);
    $result = app(SimulatorTransport::class)->execute($command, 'EQ-SMT-01');
    expect($result['status'])->toBe('succeeded');
    expect($result['message'])->toContain('待机');
})->skip(fn () => ! getenv('MES_SIMULATOR_INTEGRATION'), '需要本地 EMQX 与设备模拟器');

it('registers simulator control permission without changing existing role grants', function () {
    $actor = userWithPermissions(['equipment.monitor.index'], 'equipment_manager');
    $this->seed(EquipmentControlPermissionSeeder::class);
    $this->seed(EquipmentControlPermissionSeeder::class);
    $permissions = app(AccessControlService::class)->permissionCodes($actor->fresh());
    expect($permissions)->toContain('equipment.monitor.index', 'equipment.simulator.control');
});

it('accepts valid adjustment parameters and records a device rejection', function () {
    $equipment = Equipment::factory()->create(['code' => 'SIM-01']);
    mock(SimulatorTransport::class)->shouldReceive('execute')->once()->withArgs(function (EquipmentCommand $command, string $code): bool {
        return $code === 'SIM-01' && $command->parameters['speed'] === 900;
    })->andReturn(['status' => 'failed', 'message' => '模拟器拒绝执行']);
    bearer(userWithPermissions(['equipment.simulator.control']))->postJson("/api/v1/equipments/{$equipment->id}/commands", [
        'request_id' => (string) Str::uuid(), 'action' => 'adjust', 'reason' => '降低负载',
        'parameters' => ['temperature' => 35, 'speed' => 900, 'pressure' => 0.4],
    ])->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.parameters.speed', 900);
    $this->assertDatabaseHas('mes_equipment_commands', ['status' => 'failed', 'result_message' => '模拟器拒绝执行']);
});

it('expires abandoned commands in diagnostics and permits a later command', function () {
    $this->freezeTime();
    $equipment = Equipment::factory()->create(['code' => 'SIM-01']);
    $actor = userWithPermissions(['equipment.monitor.index', 'equipment.simulator.control']);
    $old = EquipmentCommand::factory()->create(['equipment_id' => $equipment->id, 'expires_at' => now()->subSecond()]);
    bearer($actor)->getJson("/api/v1/equipments/{$equipment->id}/diagnostics")->assertOk()->assertJsonPath('data.commands.0.status', 'timeout');
    mock(SimulatorTransport::class)->shouldReceive('execute')->once()->andReturn(['status' => 'succeeded', 'message' => '已执行']);
    bearer($actor)->postJson("/api/v1/equipments/{$equipment->id}/commands", ['request_id' => (string) Str::uuid(), 'action' => 'restart', 'reason' => '重试'])->assertOk();
    expect($old->fresh()->status)->toBe('timeout');
});
