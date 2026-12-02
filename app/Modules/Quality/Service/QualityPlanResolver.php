<?php

namespace App\Modules\Quality\Service;

use App\Core\Services\BusinessDay;
use App\Modules\Quality\Model\QualityPlan;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

class QualityPlanResolver
{
    public function resolve(
        int $productId,
        string $inspectionType,
        ?int $processId,
        ?DateTimeInterface $onDate = null,
    ): ?QualityPlan {
        $date = CarbonImmutable::instance($onDate ?? now())
            ->setTimezone(BusinessDay::timezone())
            ->toDateString();

        return QualityPlan::query()
            ->with(['product', 'process', 'items.inspectionItem.standard'])
            ->forScope($productId, $inspectionType, $processId)
            ->where('is_active', true)
            ->whereDate('valid_from', '<=', $date)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('valid_to')
                ->orWhereDate('valid_to', '>=', $date))
            ->orderByDesc('valid_from')
            ->orderByDesc('id')
            ->first();
    }
}
