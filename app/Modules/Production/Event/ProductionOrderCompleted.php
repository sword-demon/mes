<?php

namespace App\Modules\Production\Event;

final class ProductionOrderCompleted
{
    public function __construct(
        public readonly int $productionOrderId,
    ) {}
}
