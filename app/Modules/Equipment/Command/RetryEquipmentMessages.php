<?php

namespace App\Modules\Equipment\Command;

use App\Modules\Equipment\Jobs\ProcessEquipmentMessage;
use App\Modules\Equipment\Model\EquipmentMessage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('mes:equipment-messages:retry {--id=* : 消息 ID} {--equipment= : 设备 ID} {--since= : 失败时间起点} {--limit=100 : 最多重试条数}')]
#[Description('重试失败的设备消息')]
class RetryEquipmentMessages extends Command
{
    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);

        if ($limit === false || $limit < 1) {
            $this->error('--limit 必须为正整数');

            return self::INVALID;
        }

        $query = EquipmentMessage::query()->where('status', EquipmentMessage::FAILED);
        $ids = array_values(array_filter((array) $this->option('id'), static fn (mixed $id): bool => is_scalar($id) && $id !== ''));

        if ($ids !== []) {
            $query->whereIn('id', array_map('intval', $ids));
        }

        if ($this->option('equipment') !== null && $this->option('equipment') !== '') {
            $query->where('equipment_id', (int) $this->option('equipment'));
        }

        if ($this->option('since') !== null && $this->option('since') !== '') {
            try {
                $query->where('failed_at', '>=', CarbonImmutable::parse((string) $this->option('since'))->utc());
            } catch (Throwable) {
                $this->error('--since 不是有效时间');

                return self::INVALID;
            }
        }

        $messages = $query->orderBy('id')->limit($limit)->get();
        $retried = 0;
        $failed = 0;

        foreach ($messages as $message) {
            try {
                $message->update([
                    'status' => EquipmentMessage::PENDING,
                    'attempts' => 0,
                    'last_error' => null,
                    'processed_at' => null,
                    'failed_at' => null,
                ]);
                ProcessEquipmentMessage::dispatch($message->id, $message->equipment_id);
                $retried++;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        $this->info("已重试 {$retried} 条设备消息".($failed > 0 ? "，派发失败 {$failed} 条" : ''));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
