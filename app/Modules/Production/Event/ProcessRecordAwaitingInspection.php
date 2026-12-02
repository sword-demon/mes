<?php

namespace App\Modules\Production\Event;

final class ProcessRecordAwaitingInspection
{
    public function __construct(
        public readonly int $processRecordId,
    ) {}
}
