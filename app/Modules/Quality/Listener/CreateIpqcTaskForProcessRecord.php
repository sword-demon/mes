<?php

namespace App\Modules\Quality\Listener;

use App\Modules\Production\Event\ProcessRecordAwaitingInspection;
use App\Modules\Production\Model\ProcessRecord;
use App\Modules\Quality\Service\InspectionTaskPlanner;

class CreateIpqcTaskForProcessRecord
{
    public function __construct(
        private readonly InspectionTaskPlanner $planner,
    ) {}

    public function handle(ProcessRecordAwaitingInspection $event): void
    {
        $record = ProcessRecord::query()->find($event->processRecordId);

        if ($record === null || $record->status !== ProcessRecord::INSPECTING) {
            return;
        }

        $this->planner->forProcessRecord($record);
    }
}
