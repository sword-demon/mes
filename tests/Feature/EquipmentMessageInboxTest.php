<?php

use App\Modules\Equipment\Jobs\ProcessEquipmentMessage;
use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentAlarm;
use App\Modules\Equipment\Model\EquipmentMessage;
use App\Modules\Equipment\Service\EquipmentAlarmService;
use App\Modules\Equipment\Service\EquipmentMessageInbox;
use App\Modules\Equipment\Service\EquipmentMessageService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use RuntimeException;

function equipmentMessagePayload(string $deviceCode, array $extra = []): string
{
    return json_encode([
        'device_code' => $deviceCode,
        'timestamp' => now()->utc()->toIso8601String(),
        'status' => Equipment::RUNNING,
        'temperature' => 40,
        'speed' => 1000,
        'pressure' => 0.6,
        'output' => 1,
        ...$extra,
    ], JSON_THROW_ON_ERROR);
}

beforeEach(function () {
    config(['mqtt.factory' => 'F001']);
});

it('stores a validated message and dispatches one processing job', function () {
    Queue::fake();
    $equipment = Equipment::factory()->create(['code' => 'EQ-1']);

    $message = app(EquipmentMessageInbox::class)->accept(
        'mes/F001/EQ-1/data',
        equipmentMessagePayload('EQ-1'),
    );

    expect($message->status)->toBe(EquipmentMessage::PENDING)
        ->and($message->equipment_id)->toBe($equipment->id)
        ->and($message->message_key)->toStartWith('sha256:');

    $this->assertDatabaseCount('mes_equipment_messages', 1);

    $equipment->refresh();

    expect($equipment->connection_status)->toBe(Equipment::CONNECTION_ONLINE)
        ->and($equipment->last_seen_at)->not->toBeNull();

    Queue::assertPushed(ProcessEquipmentMessage::class, 1);
});

it('collapses an identical resend and keeps the device online', function () {
    Queue::fake();
    $equipment = Equipment::factory()->create(['code' => 'EQ-1']);
    $payload = equipmentMessagePayload('EQ-1');
    $inbox = app(EquipmentMessageInbox::class);

    $first = $inbox->accept('mes/F001/EQ-1/data', $payload);
    $this->travel(5)->seconds();
    $second = $inbox->accept('mes/F001/EQ-1/data', $payload);

    expect($second->id)->toBe($first->id)
        ->and($second->wasRecentlyCreated)->toBeFalse();

    $this->assertDatabaseCount('mes_equipment_messages', 1);
    Queue::assertPushed(ProcessEquipmentMessage::class, 1);

    expect($equipment->fresh()->last_seen_at->greaterThan($first->received_at))->toBeTrue();
});

it('uses a device message id as the idempotency key when present', function () {
    Queue::fake();
    Equipment::factory()->create(['code' => 'EQ-1']);
    $inbox = app(EquipmentMessageInbox::class);
    $payload = equipmentMessagePayload('EQ-1', ['message_id' => 'device-msg-1']);

    $first = $inbox->accept('mes/F001/EQ-1/data', $payload);
    $second = $inbox->accept('mes/F001/EQ-1/data', $payload);

    expect($first->message_key)->toBe('id:device-msg-1')
        ->and($second->id)->toBe($first->id);

    $this->assertDatabaseCount('mes_equipment_messages', 1);
});

it('rejects an invalid message without writing the inbox', function () {
    $equipment = Equipment::factory()->create(['code' => 'EQ-1']);
    $inbox = app(EquipmentMessageInbox::class);

    expect(fn () => $inbox->accept('mes/F001/EQ-1/data', '{invalid'))
        ->toThrow(ValidationException::class);

    expect(fn () => $inbox->accept('mes/F001/UNKNOWN/data', equipmentMessagePayload('UNKNOWN')))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseCount('mes_equipment_messages', 0);
    $this->assertDatabaseCount('mes_equipment_data', 0);
    expect($equipment->fresh()->connection_status)->toBe(Equipment::CONNECTION_NEVER_CONNECTED);
});

it('processes an inbox message into a sample', function () {
    $equipment = Equipment::factory()->create(['code' => 'EQ-1']);
    $message = EquipmentMessage::factory()->create([
        'equipment_id' => $equipment->id,
        'topic' => 'mes/F001/EQ-1/data',
        'payload' => equipmentMessagePayload('EQ-1'),
    ]);

    (new ProcessEquipmentMessage($message->id, $equipment->id))->handle(
        app(EquipmentMessageService::class),
        app(EquipmentAlarmService::class),
    );

    $message->refresh();

    expect($message->status)->toBe(EquipmentMessage::PROCESSED)
        ->and($message->attempts)->toBe(1)
        ->and($message->processed_at)->not->toBeNull();

    $this->assertDatabaseHas('mes_equipment_data', [
        'equipment_id' => $equipment->id,
        'message_type' => 'data',
    ]);
});

it('processes an accepted message through a real queue worker', function () {
    config(['mqtt.factory' => 'F001', 'queue.default' => 'database']);
    $equipment = Equipment::factory()->create(['code' => 'EQ-1']);

    $message = app(EquipmentMessageInbox::class)->accept(
        'mes/F001/EQ-1/data',
        equipmentMessagePayload('EQ-1'),
    );

    expect($message->status)->toBe(EquipmentMessage::PENDING)
        ->and(DB::table('jobs')->count())->toBe(1);

    Artisan::call('queue:work', [
        '--once' => true,
        '--queue' => 'equipment',
        '--tries' => 1,
    ]);

    expect($message->fresh()->status)->toBe(EquipmentMessage::PROCESSED)
        ->and(DB::table('jobs')->count())->toBe(0);

    $this->assertDatabaseHas('mes_equipment_data', [
        'equipment_id' => $equipment->id,
        'message_type' => 'data',
    ]);
});

it('marks a message failed and raises a critical alarm after processing fails', function () {
    $equipment = Equipment::factory()->create(['code' => 'EQ-1']);
    $message = EquipmentMessage::factory()->create([
        'equipment_id' => $equipment->id,
        'topic' => 'mes/F001/EQ-1/data',
        'payload' => json_encode([
            'device_code' => 'EQ-1',
            'timestamp' => now()->utc()->toIso8601String(),
            'status' => Equipment::RUNNING,
            'speed' => 1000,
            'pressure' => 0.6,
            'output' => 1,
        ], JSON_THROW_ON_ERROR),
    ]);
    $job = new ProcessEquipmentMessage($message->id, $equipment->id);

    expect(fn () => $job->handle(
        app(EquipmentMessageService::class),
        app(EquipmentAlarmService::class),
    ))->toThrow(ValidationException::class);

    expect($message->fresh()->status)->toBe(EquipmentMessage::PROCESSING)
        ->and($message->fresh()->last_error)->not->toBeNull();

    $job->failed(new RuntimeException('boom'));

    expect($message->fresh()->status)->toBe(EquipmentMessage::FAILED)
        ->and($message->fresh()->failed_at)->not->toBeNull();

    $alarm = EquipmentAlarm::query()
        ->where('equipment_id', $equipment->id)
        ->where('alarm_code', EquipmentAlarm::ALARM_MESSAGE_FAILED)
        ->first();

    expect($alarm)->not->toBeNull()
        ->and($alarm->level)->toBe(EquipmentAlarm::LEVEL_CRITICAL)
        ->and($alarm->status)->toBe(EquipmentAlarm::PENDING);
});

it('closes the failure alarm once no failed messages remain', function () {
    $equipment = Equipment::factory()->create(['code' => 'EQ-1']);
    $message = EquipmentMessage::factory()->create([
        'equipment_id' => $equipment->id,
        'topic' => 'mes/F001/EQ-1/data',
        'payload' => equipmentMessagePayload('EQ-1'),
        'status' => EquipmentMessage::FAILED,
        'attempts' => 3,
        'failed_at' => now(),
        'last_error' => 'boom',
    ]);
    (new ProcessEquipmentMessage($message->id, $equipment->id))->failed(new RuntimeException('boom'));

    $alarm = EquipmentAlarm::query()
        ->where('equipment_id', $equipment->id)
        ->where('alarm_code', EquipmentAlarm::ALARM_MESSAGE_FAILED)
        ->sole();

    expect($alarm->status)->toBe(EquipmentAlarm::PENDING);

    $message->update([
        'status' => EquipmentMessage::PENDING,
        'attempts' => 0,
        'failed_at' => null,
        'last_error' => null,
    ]);

    (new ProcessEquipmentMessage($message->id, $equipment->id))->handle(
        app(EquipmentMessageService::class),
        app(EquipmentAlarmService::class),
    );

    expect($alarm->fresh()->status)->toBe(EquipmentAlarm::CLOSED);
});
