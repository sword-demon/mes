<?php

namespace App\Modules\Equipment\Command;

use App\Modules\Equipment\Service\EquipmentWatchdog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mes:equipment-watchdog')]
#[Description('检测设备失联、重投积压消息并收敛设备告警')]
class EquipmentWatchdogCommand extends Command
{
    public function handle(EquipmentWatchdog $watchdog): int
    {
        $result = $watchdog->sweep();

        $this->info(sprintf(
            '采集器%s，失联 %d 台，恢复 %d 台，重投 %d 条，失败 %d 条',
            $result['collector_online'] ? '正常' : '异常',
            $result['marked_silent'],
            $result['recovered'],
            $result['requeued'],
            $result['failed'],
        ));

        return self::SUCCESS;
    }
}
