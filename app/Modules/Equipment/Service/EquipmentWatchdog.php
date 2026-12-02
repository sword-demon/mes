<?php

namespace App\Modules\Equipment\Service;

use App\Core\Audit\AuditContext;
use App\Modules\Equipment\Jobs\ProcessEquipmentMessage;
use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentAlarm;
use App\Modules\Equipment\Model\EquipmentMessage;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class EquipmentWatchdog
{
    public function __construct(
        private readonly EquipmentAlarmService $alarms,
    ) {}

    /**
     * @return array{collector_online: bool, marked_silent: int, recovered: int, requeued: int, failed: int}
     */
    public function sweep(?DateTimeInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $collectorOnline = $this->isCollectorOnline($now);
        $markedSilent = 0;
        $recovered = 0;

        if ($collectorOnline) {
            Equipment::query()
                ->where('enabled', true)
                ->whereNotNull('last_seen_at')
                ->get()
                ->each(function (Equipment $equipment) use ($now, &$markedSilent, &$recovered): void {
                    $timeout = $equipment->heartbeatTimeoutSeconds();
                    $isSilent = $equipment->last_seen_at->lt($now->copy()->subSeconds($timeout));

                    if ($isSilent) {
                        if ($equipment->connection_status !== Equipment::CONNECTION_SILENT) {
                            Equipment::query()
                                ->whereKey($equipment->id)
                                ->update(['connection_status' => Equipment::CONNECTION_SILENT]);
                            $markedSilent++;
                        }

                        $this->alarms->syncSilentAlarm($equipment, $timeout);

                        return;
                    }

                    if ($equipment->connection_status === Equipment::CONNECTION_SILENT) {
                        Equipment::query()
                            ->whereKey($equipment->id)
                            ->update(['connection_status' => Equipment::CONNECTION_ONLINE]);
                        $this->alarms->closeSilentAlarms($equipment);
                        $recovered++;
                    }
                });
        } else {
            Log::critical('设备采集器心跳超时，跳过本轮失联判定', [
                'stale_seconds' => (int) config('equipment.collector_stale_seconds', 60),
            ]);
        }

        [$requeued, $failed] = $this->requeueStaleMessages($now);

        $context = app(AuditContext::class);
        $context->set(AuditContext::SOURCE_SYSTEM);

        try {
            EquipmentAlarm::query()
                ->where('alarm_code', EquipmentAlarm::ALARM_MESSAGE_FAILED)
                ->whereIn('status', EquipmentAlarm::OPEN_STATUSES)
                ->with('equipment')
                ->get()
                ->each(function (EquipmentAlarm $alarm): void {
                    if ($alarm->equipment !== null) {
                        $this->alarms->syncMessageFailureAlarm($alarm->equipment);
                    }
                });
        } finally {
            $context->reset();
        }

        return [
            'collector_online' => $collectorOnline,
            'marked_silent' => $markedSilent,
            'recovered' => $recovered,
            'requeued' => $requeued,
            'failed' => $failed,
        ];
    }

    public function isCollectorOnline(?DateTimeInterface $now = null): bool
    {
        $heartbeat = Cache::get(config('equipment.collector_heartbeat_key', 'mes:equipment:collector-heartbeat'));

        if (! is_numeric($heartbeat)) {
            return false;
        }

        $now = CarbonImmutable::instance($now ?? now());

        return ($now->getTimestamp() - (int) $heartbeat) <= (int) config('equipment.collector_stale_seconds', 60);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function requeueStaleMessages(CarbonImmutable $now): array
    {
        $requeued = 0;
        $failed = 0;
        $pendingBefore = $now->copy()->subSeconds((int) config('equipment.message_pending_requeue_seconds', 300));
        $processingBefore = $now->copy()->subSeconds((int) config('equipment.message_processing_requeue_seconds', 600));

        EquipmentMessage::query()
            ->where('status', EquipmentMessage::PENDING)
            ->where('updated_at', '<', $pendingBefore)
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (EquipmentMessage $message) use (&$requeued, &$failed): void {
                if ($message->attempts >= 3) {
                    $this->markFailed($message, '队列任务超过最大重试次数');
                    $failed++;

                    return;
                }

                $message->touch();
                ProcessEquipmentMessage::dispatch($message->id, $message->equipment_id);
                $requeued++;
            });

        EquipmentMessage::query()
            ->where('status', EquipmentMessage::PROCESSING)
            ->where('updated_at', '<', $processingBefore)
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (EquipmentMessage $message) use (&$requeued, &$failed): void {
                if ($message->attempts >= 3) {
                    $this->markFailed($message, '消息处理超时且超过最大重试次数');
                    $failed++;

                    return;
                }

                $message->update(['status' => EquipmentMessage::PENDING]);
                ProcessEquipmentMessage::dispatch($message->id, $message->equipment_id);
                $requeued++;
            });

        return [$requeued, $failed];
    }

    private function markFailed(EquipmentMessage $message, string $reason): void
    {
        $context = app(AuditContext::class);
        $context->set(AuditContext::SOURCE_SYSTEM);

        try {
            $message->update([
                'status' => EquipmentMessage::FAILED,
                'failed_at' => now(),
                'last_error' => $reason,
            ]);

            $equipment = $message->equipment;

            if ($equipment !== null) {
                $this->alarms->syncMessageFailureAlarm($equipment);
            }
        } finally {
            $context->reset();
        }
    }
}
