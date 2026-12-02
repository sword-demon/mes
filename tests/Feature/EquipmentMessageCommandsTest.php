<?php

use App\Modules\Equipment\Jobs\ProcessEquipmentMessage;
use App\Modules\Equipment\Model\EquipmentMessage;
use Illuminate\Support\Facades\Queue;

it('retries failed messages and resets their attempts', function () {
    Queue::fake();
    $message = EquipmentMessage::factory()->create([
        'status' => EquipmentMessage::FAILED,
        'attempts' => 3,
        'last_error' => 'boom',
        'failed_at' => now(),
    ]);

    $this->artisan('mes:equipment-messages:retry', ['--id' => [(string) $message->id]])
        ->expectsOutputToContain('已重试 1 条设备消息')
        ->assertSuccessful();

    $message->refresh();

    expect($message->status)->toBe(EquipmentMessage::PENDING)
        ->and($message->attempts)->toBe(0)
        ->and($message->last_error)->toBeNull()
        ->and($message->failed_at)->toBeNull();

    Queue::assertPushed(ProcessEquipmentMessage::class, 1);
});

it('prunes processed and failed messages according to their retention windows', function () {
    $oldProcessed = EquipmentMessage::factory()->create([
        'status' => EquipmentMessage::PROCESSED,
        'processed_at' => now()->subDays(8),
    ]);
    $oldFailed = EquipmentMessage::factory()->create([
        'status' => EquipmentMessage::FAILED,
        'failed_at' => now()->subDays(31),
    ]);
    $recentProcessed = EquipmentMessage::factory()->create([
        'status' => EquipmentMessage::PROCESSED,
        'processed_at' => now()->subDays(2),
    ]);
    $recentFailed = EquipmentMessage::factory()->create([
        'status' => EquipmentMessage::FAILED,
        'failed_at' => now()->subDays(2),
    ]);

    $this->artisan('mes:prune-equipment-messages')
        ->expectsOutputToContain('已清理 1 条已处理消息、1 条失败消息')
        ->assertSuccessful();

    $this->assertDatabaseMissing('mes_equipment_messages', ['id' => $oldProcessed->id]);
    $this->assertDatabaseMissing('mes_equipment_messages', ['id' => $oldFailed->id]);
    $this->assertDatabaseHas('mes_equipment_messages', ['id' => $recentProcessed->id]);
    $this->assertDatabaseHas('mes_equipment_messages', ['id' => $recentFailed->id]);
});

it('rejects a non-positive retry limit', function () {
    $this->artisan('mes:equipment-messages:retry', ['--limit' => '0'])
        ->expectsOutput('--limit 必须为正整数')
        ->assertExitCode(2);
});
