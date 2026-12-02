<?php

namespace App\Modules\Quality;

use App\Modules\Production\Event\ProcessRecordAwaitingInspection;
use App\Modules\Production\Event\ProductionOrderCompleted;
use App\Modules\Quality\Listener\CreateIpqcTaskForProcessRecord;
use App\Modules\Quality\Listener\CreateOqcTaskForOrder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class QualityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(
            ProcessRecordAwaitingInspection::class,
            CreateIpqcTaskForProcessRecord::class,
        );
        Event::listen(
            ProductionOrderCompleted::class,
            CreateOqcTaskForOrder::class,
        );
    }
}
