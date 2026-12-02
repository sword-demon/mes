<?php

namespace App\Modules\Quality\Service;

use App\Core\Exceptions\ApiException;
use App\Modules\Quality\Model\InspectionItem;
use App\Modules\Quality\Model\InspectionTask;
use App\Modules\Quality\Model\QualityPlan;
use DateTimeInterface;
use Illuminate\Support\Collection;

class InspectionItemSetResolver
{
    public function __construct(
        private readonly QualityPlanResolver $plans,
    ) {}

    /**
     * @return array{plan: QualityPlan|null, items: Collection<int, InspectionItem>, source: string}
     */
    public function forProcess(int $productId, int $processId, ?DateTimeInterface $onDate = null): array
    {
        $plan = $this->plans->resolve($productId, QualityPlan::IPQC, $processId, $onDate);

        if ($plan !== null) {
            return [
                'plan' => $plan,
                'items' => $this->planItems($plan),
                'source' => InspectionTask::SOURCE_PLAN,
            ];
        }

        return [
            'plan' => null,
            'items' => $this->fallbackItems(),
            'source' => InspectionTask::SOURCE_FALLBACK,
        ];
    }

    /**
     * @return array{plan: QualityPlan|null, items: Collection<int, InspectionItem>, source: string}
     */
    public function forOrder(int $productId, bool $allowFallback, ?DateTimeInterface $onDate = null): array
    {
        $plan = $this->plans->resolve($productId, QualityPlan::OQC, null, $onDate);

        if ($plan !== null) {
            return [
                'plan' => $plan,
                'items' => $this->planItems($plan),
                'source' => InspectionTask::SOURCE_PLAN,
            ];
        }

        return [
            'plan' => null,
            'items' => $allowFallback ? $this->fallbackItems() : collect(),
            'source' => InspectionTask::SOURCE_FALLBACK,
        ];
    }

    /**
     * @return Collection<int, InspectionItem>
     *
     * @throws ApiException
     */
    public function planItems(QualityPlan $plan): Collection
    {
        $plan->loadMissing('items.inspectionItem.standard');

        $items = $plan->items
            ->map(fn ($item) => $item->inspectionItem)
            ->filter()
            ->values();

        if ($items->isEmpty()) {
            throw new ApiException("质检计划「{$plan->code}」未配置检验项目，不能创建检验任务", 422);
        }

        $invalid = $items->first(fn (InspectionItem $item): bool => ! $item->status || $item->standard === null);

        if ($invalid !== null) {
            throw new ApiException("质检计划「{$plan->code}」的检验项目「{$invalid->name}」未启用或未维护标准，不能创建检验任务", 422);
        }

        return $items;
    }

    /**
     * @return Collection<int, InspectionItem>
     *
     * @throws ApiException
     */
    public function fallbackItems(): Collection
    {
        $items = InspectionItem::query()
            ->where('status', true)
            ->with('standard')
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            throw new ApiException('没有启用的检验项目，不能创建检验任务', 422);
        }

        $missing = $items->first(fn (InspectionItem $item): bool => $item->standard === null);

        if ($missing !== null) {
            throw new ApiException("检验项目「{$missing->name}」未维护标准，不能创建检验任务", 422);
        }

        return $items;
    }
}
