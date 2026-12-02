<?php

use App\Modules\Equipment\Jobs\ProcessEquipmentMessage;
use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentAlarm;
use App\Modules\Equipment\Model\EquipmentMessage;
use App\Modules\Equipment\Service\EquipmentWatchdog;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

function onlineCollector(?DateTimeInterface $at = null): void
{
    $at ??= now();

    Cache::put(
        config('equipment.collector_heartbeat_key'),
        $at->getTimestamp(),
        (int) config('equipment.collector_stale_seconds', 60) * 2,
    );
}

it('marks a silent device, raises one alarm, and closes it on recovery', function () {
    onlineCollector();
    $equipment = Equipment::factory()->create(['code' => 'EQ-SILENT']);
    $equipment->forceFill([
        'connection_status' => Equipment::CONNECTION_ONLINE,
        'last_seen_at' => now()->subMinutes(10),
    ])->save();
    $watchdog = app(EquipmentWatchdog::class);

    $first = $watchdog->sweep(now());

    expect($first['marked_silent'])->toBe(1)
        ->and($equipment->fresh()->connection_status)->toBe(Equipment::CONNECTION_SILENT);

    $alarm = EquipmentAlarm::query()
        ->where('equipment_id', $equipment->id)
        ->where('alarm_code', EquipmentAlarm::ALARM_DEVICE_SILENT)
        ->sole();

    expect($alarm->level)->toBe(EquipmentAlarm::LEVEL_WARNING)
        ->and($alarm->status)->toBe(EquipmentAlarm::PENDING);

    onlineCollector(now()->addMinute());
    $watchdog->sweep(now()->addMinute());

    expect(EquipmentAlarm::query()
        ->where('equipment_id', $equipment->id)
        ->where('alarm_code', EquipmentAlarm::ALARM_DEVICE_SILENT)
        ->count())->toBe(1);

    $equipment->forceFill(['last_seen_at' => now()])->save();
    $recovered = $watchdog->sweep(now());

    expect($recovered['recovered'])->toBe(1)
        ->and($equipment->fresh()->connection_status)->toBe(Equipment::CONNECTION_ONLINE)
        ->and($alarm->fresh()->status)->toBe(EquipmentAlarm::CLOSED);
});

it('does not reopen a manually closed alarm during the same silence episode', function () {
    onlineCollector();
    $equipment = Equipment::factory()->create(['code' => 'EQ-SILENT']);
    $equipment->forceFill([
        'connection_status' => Equipment::CONNECTION_ONLINE,
        'last_seen_at' => now()->subMinutes(10),
    ])->save();
    $watchdog = app(EquipmentWatchdog::class);
    $watchdog->sweep(now());

    EquipmentAlarm::query()
        ->where('equipment_id', $equipment->id)
        ->where('alarm_code', EquipmentAlarm::ALARM_DEVICE_SILENT)
        ->update(['status' => EquipmentAlarm::CLOSED, 'closed_at' => now()]);

    $watchdog->sweep(now()->addMinute());

    expect(EquipmentAlarm::query()
        ->where('equipment_id', $equipment->id)
        ->where('alarm_code', EquipmentAlarm::ALARM_DEVICE_SILENT)
        ->count())->toBe(1);

    $equipment->forceFill(['last_seen_at' => now()->addMinute()])->save();
    onlineCollector(now()->addMinutes(2));
    $watchdog->sweep(now()->addMinutes(2));
    onlineCollector(now()->addMinutes(12));
    $watchdog->sweep(now()->addMinutes(12));

    expect(EquipmentAlarm::query()
        ->where('equipment_id', $equipment->id)
        ->where('alarm_code', EquipmentAlarm::ALARM_DEVICE_SILENT)
        ->count())->toBe(2);
});

it('honours the per-device silence threshold', function () {
    onlineCollector();
    $short = Equipment::factory()->create(['code' => 'EQ-SHORT', 'heartbeat_timeout_seconds' => 60]);
    $short->forceFill([
        'connection_status' => Equipment::CONNECTION_ONLINE,
        'last_seen_at' => now()->subMinutes(2),
    ])->save();
    $long = Equipment::factory()->create(['code' => 'EQ-LONG', 'heartbeat_timeout_seconds' => 600]);
    $long->forceFill([
        'connection_status' => Equipment::CONNECTION_ONLINE,
        'last_seen_at' => now()->subMinutes(2),
    ])->save();

    app(EquipmentWatchdog::class)->sweep(now());

    expect($short->fresh()->connection_status)->toBe(Equipment::CONNECTION_SILENT)
        ->and($long->fresh()->connection_status)->toBe(Equipment::CONNECTION_ONLINE);
});

it('skips disabled and never-connected devices', function () {
    onlineCollector();
    $disabled = Equipment::factory()->create(['code' => 'EQ-DISABLED', 'enabled' => false]);
    $disabled->forceFill([
        'connection_status' => Equipment::CONNECTION_ONLINE,
        'last_seen_at' => now()->subDays(1),
    ])->save();
    $never = Equipment::factory()->create(['code' => 'EQ-NEVER']);

    $result = app(EquipmentWatchdog::class)->sweep(now());

    expect($result['marked_silent'])->toBe(0)
        ->and($disabled->fresh()->connection_status)->toBe(Equipment::CONNECTION_ONLINE)
        ->and($never->fresh()->connection_status)->toBe(Equipment::CONNECTION_NEVER_CONNECTED)
        ->and(EquipmentAlarm::query()->count())->toBe(0);
});

it('suppresses device silence when the collector heartbeat is stale', function () {
    Cache::forget(config('equipment.collector_heartbeat_key'));
    Log::spy();
    $equipment = Equipment::factory()->create(['code' => 'EQ-SILENT']);
    $equipment->forceFill([
        'connection_status' => Equipment::CONNECTION_ONLINE,
        'last_seen_at' => now()->subMinutes(10),
    ])->save();

    $result = app(EquipmentWatchdog::class)->sweep(now());

    expect($result['collector_online'])->toBeFalse()
        ->and($result['marked_silent'])->toBe(0)
        ->and($equipment->fresh()->connection_status)->toBe(Equipment::CONNECTION_ONLINE);

    Log::shouldHaveReceived('critical')->once();
});

it('requeues stale pending and processing messages and fails exhausted ones', function () {
    onlineCollector();
    Queue::fake();
    $pending = EquipmentMessage::factory()->create([
        'status' => EquipmentMessage::PENDING,
        'attempts' => 0,
        'received_at' => now()->subMinutes(10),
    ]);
    DB::table('mes_equipment_messages')
        ->where('id', $pending->id)
        ->update(['updated_at' => now()->subMinutes(10)]);
    $processing = EquipmentMessage::factory()->create([
        'status' => EquipmentMessage::PROCESSING,
        'attempts' => 1,
        'received_at' => now()->subMinutes(20),
    ]);
    DB::table('mes_equipment_messages')
        ->where('id', $processing->id)
        ->update(['updated_at' => now()->subMinutes(15)]);
    $exhausted = EquipmentMessage::factory()->create([
        'status' => EquipmentMessage::PENDING,
        'attempts' => 3,
        'received_at' => now()->subMinutes(10),
    ]);
    DB::table('mes_equipment_messages')
        ->where('id', $exhausted->id)
        ->update(['updated_at' => now()->subMinutes(10)]);

    $result = app(EquipmentWatchdog::class)->sweep(now());

    expect($result['requeued'])->toBe(2)
        ->and($result['failed'])->toBe(1)
        ->and($pending->fresh()->status)->toBe(EquipmentMessage::PENDING)
        ->and($processing->fresh()->status)->toBe(EquipmentMessage::PENDING)
        ->and($exhausted->fresh()->status)->toBe(EquipmentMessage::FAILED);

    Queue::assertPushed(ProcessEquipmentMessage::class, 2);
    expect(EquipmentAlarm::query()
        ->where('alarm_code', EquipmentAlarm::ALARM_MESSAGE_FAILED)
        ->count())->toBe(1);
});
