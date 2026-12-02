<?php

namespace App\Modules\Equipment\Jobs;

use App\Core\Audit\AuditContext;
use App\Core\Queue\QueuedJob;
use App\Modules\Equipment\Model\EquipmentMessage;
use App\Modules\Equipment\Service\EquipmentAlarmService;
use App\Modules\Equipment\Service\EquipmentMessageService;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;
use Throwable;

class ProcessEquipmentMessage extends QueuedJob
{
    public function __construct(
        public int $messageId,
        public int $equipmentId,
    ) {
        parent::__construct();

        $this->onQueue('equipment');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            new WithoutOverlapping('equipment:'.$this->equipmentId, 5, 10),
        ];
    }

    public function handle(EquipmentMessageService $messages, EquipmentAlarmService $alarms): void
    {
        $context = app(AuditContext::class);
        $context->set(AuditContext::SOURCE_SYSTEM);

        try {
            $this->process($messages, $alarms);
        } finally {
            $context->reset();
        }
    }

    private function process(EquipmentMessageService $messages, EquipmentAlarmService $alarms): void
    {
        $message = EquipmentMessage::query()->find($this->messageId);

        if ($message === null || in_array($message->status, [EquipmentMessage::PROCESSED, EquipmentMessage::FAILED], true)) {
            return;
        }

        $message->update([
            'status' => EquipmentMessage::PROCESSING,
            'attempts' => $message->attempts + 1,
        ]);

        try {
            $messages->consume($message->topic, $message->payload);
        } catch (Throwable $exception) {
            $message->update(['last_error' => Str::limit($exception->getMessage(), 2000)]);

            throw $exception;
        }

        $message->update([
            'status' => EquipmentMessage::PROCESSED,
            'processed_at' => now(),
            'last_error' => null,
        ]);

        try {
            $alarms->syncMessageFailureAlarm($message->equipment()->firstOrFail());
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $context = app(AuditContext::class);
        $context->set(AuditContext::SOURCE_SYSTEM);

        try {
            $message = EquipmentMessage::query()->find($this->messageId);

            if ($message === null || $message->status === EquipmentMessage::PROCESSED) {
                return;
            }

            $message->update([
                'status' => EquipmentMessage::FAILED,
                'failed_at' => now(),
                'last_error' => $exception === null
                    ? $message->last_error
                    : Str::limit($exception->getMessage(), 2000),
            ]);

            try {
                $alarms = app(EquipmentAlarmService::class);
                $alarms->syncMessageFailureAlarm($message->equipment()->firstOrFail());
            } catch (Throwable $exception) {
                report($exception);
            }
        } finally {
            $context->reset();
        }
    }
}
