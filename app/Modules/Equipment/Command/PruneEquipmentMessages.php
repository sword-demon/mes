<?php

namespace App\Modules\Equipment\Command;

use App\Modules\Equipment\Model\EquipmentMessage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('mes:prune-equipment-messages {--processed-days= : 已处理消息保留天数} {--failed-days= : 失败消息保留天数}')]
#[Description('清理超过保留期的设备消息')]
class PruneEquipmentMessages extends Command
{
    public function handle(): int
    {
        $processedDays = $this->positiveDays('processed-days', (int) config('equipment.message_processed_retention_days', 7));
        $failedDays = $this->positiveDays('failed-days', (int) config('equipment.message_failed_retention_days', 30));

        if ($processedDays === null || $failedDays === null) {
            return self::INVALID;
        }

        $processed = $this->prune(
            EquipmentMessage::query()
                ->where('status', EquipmentMessage::PROCESSED)
                ->where('processed_at', '<', now()->subDays($processedDays)->utc()),
        );
        $failed = $this->prune(
            EquipmentMessage::query()
                ->where('status', EquipmentMessage::FAILED)
                ->where('failed_at', '<', now()->subDays($failedDays)->utc()),
        );

        $this->info("已清理 {$processed} 条已处理消息、{$failed} 条失败消息");

        return self::SUCCESS;
    }

    private function positiveDays(string $option, int $default): ?int
    {
        $value = $this->option($option);
        $days = $value === null || $value === ''
            ? $default
            : filter_var($value, FILTER_VALIDATE_INT);

        if ($days === false || $days < 1) {
            $this->error("--{$option} 必须为正整数");

            return null;
        }

        return $days;
    }

    /**
     * @param  Builder<EquipmentMessage>  $query
     */
    private function prune(Builder $query): int
    {
        $deleted = 0;

        $query->select('id')->chunkById(1000, function ($rows) use (&$deleted): void {
            $ids = $rows->pluck('id');

            if ($ids->isEmpty()) {
                return;
            }

            $deleted += EquipmentMessage::query()->whereIn('id', $ids)->delete();
        });

        return $deleted;
    }
}
