<?php

use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Service\EquipmentMessageService;
use Illuminate\Validation\ValidationException;

it('replaces the default run-value map and stores an empty map as unset', function () {
    $actor = userWithPermissions(['equipment.ledger.update']);
    $equipment = Equipment::factory()->create();

    bearer($actor)->putJson("/api/v1/equipments/{$equipment->id}", [
        'run_value_map' => [
            ['raw' => 'EXECUTE', 'status' => Equipment::RUNNING],
            ['raw' => 'STOPPED', 'status' => Equipment::FAULT],
        ],
    ])->assertOk()
        ->assertJsonPath('data.run_value_map.0.raw', 'EXECUTE')
        ->assertJsonPath('data.run_value_map.1.status', Equipment::FAULT);

    bearer($actor)->putJson("/api/v1/equipments/{$equipment->id}", [
        'run_value_map' => [],
    ])->assertOk()
        ->assertJsonPath('data.run_value_map', null);

    $this->assertDatabaseHas('mes_equipments', [
        'id' => $equipment->id,
        'run_value_map' => null,
    ]);
});

it('returns 422 when a raw value is repeated or the target status is unknown', function () {
    $actor = userWithPermissions(['equipment.ledger.update']);
    $equipment = Equipment::factory()->create();
    $url = "/api/v1/equipments/{$equipment->id}";

    bearer($actor)->putJson($url, [
        'run_value_map' => [
            ['raw' => 'EXECUTE', 'status' => Equipment::RUNNING],
            ['raw' => 'EXECUTE', 'status' => Equipment::IDLE],
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['run_value_map'], 'data.errors');

    bearer($actor)->putJson($url, [
        'run_value_map' => [
            ['raw' => 'EXECUTE', 'status' => 'standby'],
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['run_value_map.0.status'], 'data.errors');
});

it('rejects a message whose raw status is outside the equipment map', function () {
    config(['mqtt.factory' => 'F001']);
    $equipment = Equipment::factory()->create([
        'code' => 'EQ-SMT-01',
        'run_value_map' => [['raw' => 'EXECUTE', 'status' => Equipment::RUNNING]],
    ]);

    $exception = null;

    try {
        app(EquipmentMessageService::class)->consume('mes/F001/EQ-SMT-01/data', json_encode([
            'device_code' => 'EQ-SMT-01',
            'timestamp' => '2026-12-02T00:00:00Z',
            'status' => 'standby',
            'temperature' => 30,
            'speed' => 0,
            'pressure' => 0,
            'output' => 1,
        ], JSON_THROW_ON_ERROR));
    } catch (ValidationException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(ValidationException::class)
        ->and($exception->errors()['status'][0] ?? '')->toBe('运行状态不在该设备的运行值映射中');
    $this->assertDatabaseCount('mes_equipment_messages', 0);

    $sample = app(EquipmentMessageService::class)->consume('mes/F001/EQ-SMT-01/data', json_encode([
        'device_code' => 'EQ-SMT-01',
        'timestamp' => '2026-12-02T00:00:01Z',
        'status' => 'EXECUTE',
        'temperature' => 30,
        'speed' => 0,
        'pressure' => 0,
        'output' => 1,
    ], JSON_THROW_ON_ERROR));

    expect($sample->status)->toBe(Equipment::RUNNING)
        ->and($equipment->fresh()->status)->toBe(Equipment::RUNNING);
});
