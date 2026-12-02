<?php

namespace App\Modules\Quality\Service;

use App\Core\Exceptions\ApiException;
use App\Modules\Process\Model\Process;
use App\Modules\Product\Model\Product;
use App\Modules\Quality\Model\InspectionItem;
use App\Modules\Quality\Model\QualityPlan;
use App\Modules\System\Service\OperationLogService;
use App\Modules\System\ValueObject\OperationLogEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class QualityPlanService
{
    public function __construct(
        private readonly OperationLogService $operationLogs,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ApiException
     */
    public function save(array $data, ?QualityPlan $plan = null): QualityPlan
    {
        $type = (string) ($data['inspection_type'] ?? ($plan === null ? '' : $plan->inspection_type));
        $productId = (int) ($data['product_id'] ?? ($plan === null ? 0 : $plan->product_id));
        $processId = $type === QualityPlan::IPQC
            ? (int) ($data['process_id'] ?? ($plan === null ? 0 : $plan->process_id))
            : null;

        if (! in_array($type, QualityPlan::TYPES, true)) {
            throw new ApiException('检验类型不正确', 422);
        }

        $product = Product::query()->whereKey($productId)->where('status', true)->first();

        if ($product === null) {
            throw new ApiException('产品不存在或已停用', 422);
        }

        $process = null;

        if ($type === QualityPlan::IPQC) {
            $process = Process::query()->whereKey($processId)->where('status', true)->first();

            if ($process === null) {
                throw new ApiException('IPQC 质检计划必须选择启用工序', 422);
            }

            if (! $process->requires_inspection) {
                throw new ApiException('免检工序不能配置 IPQC 质检计划', 422);
            }
        }

        $version = trim((string) ($data['version'] ?? $plan?->version));

        if ($version === '') {
            throw new ApiException('计划版本不能为空', 422);
        }

        $duplicateVersion = QualityPlan::query()
            ->forScope($productId, $type, $processId)
            ->where('version', $version)
            ->when($plan?->exists, fn (Builder $query): Builder => $query->whereKeyNot($plan->id))
            ->exists();

        if ($duplicateVersion) {
            throw new ApiException('同一产品、检验类型和工序下计划版本不能重复', 422);
        }

        $validFrom = CarbonImmutable::parse((string) $data['valid_from'])->startOfDay();
        $validTo = isset($data['valid_to']) && $data['valid_to'] !== ''
            ? CarbonImmutable::parse((string) $data['valid_to'])->startOfDay()
            : null;

        if ($validTo !== null && $validTo->lt($validFrom)) {
            throw new ApiException('失效日期不能早于生效日期', 422);
        }

        $itemIds = collect((array) ($data['items'] ?? []))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($itemIds->isEmpty()) {
            throw new ApiException('质检计划至少需要一个检验项目', 422);
        }

        $items = InspectionItem::query()
            ->whereIn('id', $itemIds)
            ->with('standard')
            ->get()
            ->keyBy('id');

        if ($items->count() !== $itemIds->count()) {
            throw new ApiException('质检计划包含不存在的检验项目', 422);
        }

        $invalid = $items->first(fn (InspectionItem $item): bool => ! $item->status || $item->standard === null);

        if ($invalid !== null) {
            throw new ApiException("检验项目「{$invalid->name}」未启用或未维护标准，不能加入质检计划", 422);
        }

        return DB::transaction(function () use ($data, $plan, $type, $productId, $processId, $version, $validFrom, $validTo, $itemIds): QualityPlan {
            $plan ??= new QualityPlan;
            $before = $plan->exists
                ? $this->snapshot($plan->load(['product', 'process', 'items.inspectionItem']))
                : [];

            $plan->fill([
                ...Arr::only($data, ['code', 'name', 'remark']),
                'product_id' => $productId,
                'inspection_type' => $type,
                'process_id' => $processId,
                'version' => $version,
                'valid_from' => $validFrom->toDateString(),
                'valid_to' => $validTo?->toDateString(),
                'is_active' => (bool) ($data['is_active'] ?? $plan->is_active ?? true),
            ])->save();

            $plan->items()->delete();
            $itemIds->each(fn (int $itemId, int $sortOrder) => $plan->items()->create([
                'inspection_item_id' => $itemId,
                'sort_order' => $sortOrder,
            ]));

            $plan->load(['product', 'process', 'items.inspectionItem.standard']);
            QualityPlan::loadOverlappingPlans(collect([$plan]));

            $this->operationLogs->record(new OperationLogEntry(
                action: 'quality.plan.save',
                actionName: '维护质检计划',
                objectType: '质检计划',
                objectId: $plan->id,
                objectName: $plan->code,
                before: $before,
                after: $this->snapshot($plan),
            ));

            return $plan;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(QualityPlan $plan): array
    {
        return [
            '编码' => $plan->code,
            '名称' => $plan->name,
            '产品' => $plan->product?->name,
            '检验类型' => $plan->inspection_type,
            '工序' => $plan->process?->name,
            '版本' => $plan->version,
            '生效日期' => $plan->valid_from->toDateString(),
            '失效日期' => $plan->valid_to?->toDateString(),
            '启用' => $plan->is_active ? '是' : '否',
            '检验项目' => $plan->items
                ->map(fn ($item) => $item->inspectionItem?->name)
                ->filter()
                ->values()
                ->all(),
        ];
    }
}
