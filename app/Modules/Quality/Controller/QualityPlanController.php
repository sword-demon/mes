<?php

namespace App\Modules\Quality\Controller;

use App\Core\Services\EntityService;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Modules\Process\Model\Process;
use App\Modules\Product\Model\Product;
use App\Modules\Quality\FormRequest\StoreQualityPlanRequest;
use App\Modules\Quality\FormRequest\UpdateQualityPlanRequest;
use App\Modules\Quality\Model\InspectionItem;
use App\Modules\Quality\Model\QualityPlan;
use App\Modules\Quality\Resource\QualityPlanResource;
use App\Modules\Quality\Service\QualityPlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QualityPlanController extends Controller
{
    public function __construct(
        private readonly EntityService $entities,
        private readonly QualityPlanService $plans,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = QualityPlan::query()
            ->with(['product', 'process', 'items.inspectionItem.standard'])
            ->orderByDesc('id');
        // A query string sends "true"/"false", and MySQL would cast those to 0
        // if they reached the column directly, so parse the flag here.
        // filter_var(null) reads as "false", so only parse a flag that was sent.
        $isActive = $request->has('is_active')
            ? filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
        $query->when($isActive !== null, fn ($query) => $query->where('is_active', $isActive));

        $plans = $this->entities->paginateQuery(
            $query,
            array_filter(
                $request->only(['product_id', 'inspection_type', 'process_id', 'keyword', 'per_page']),
                static fn (mixed $value): bool => is_scalar($value),
            ),
            ['code', 'name'],
            filterColumns: ['product_id', 'inspection_type', 'process_id'],
        );
        QualityPlan::loadOverlappingPlans($plans->getCollection());

        return ApiResponse::paginated(
            $plans,
            QualityPlanResource::class,
        );
    }

    public function options(): JsonResponse
    {
        // shortcut: the demo master data fits in one page; add paging when it grows.
        $products = Product::query()
            ->where('status', true)
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'code', 'name'])
            ->map(fn (Product $product): array => $product->only(['id', 'code', 'name']));

        $processes = Process::query()
            ->where('status', true)
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'code', 'name', 'requires_inspection'])
            ->map(fn (Process $process): array => [
                'id' => $process->id,
                'code' => $process->code,
                'name' => $process->name,
                'requires_inspection' => (bool) $process->requires_inspection,
            ]);

        $items = InspectionItem::query()
            ->where('status', true)
            ->with('standard')
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->filter(fn (InspectionItem $item): bool => $item->standard !== null)
            ->map(fn (InspectionItem $item): array => [
                'id' => $item->id,
                'code' => $item->code,
                'name' => $item->name,
                'unit' => $item->unit,
                'standard_value' => $item->standard?->standard_value,
                'min_value' => $item->standard?->min_value,
                'max_value' => $item->standard?->max_value,
            ])
            ->values();

        return ApiResponse::success([
            'products' => $products,
            'processes' => $processes,
            'inspection_items' => $items,
        ]);
    }

    public function store(StoreQualityPlanRequest $request): JsonResponse
    {
        return ApiResponse::success(
            QualityPlanResource::make($this->plans->save($request->validated())),
        );
    }

    public function update(UpdateQualityPlanRequest $request, QualityPlan $plan): JsonResponse
    {
        return ApiResponse::success(
            QualityPlanResource::make($this->plans->save($request->validated(), $plan)),
        );
    }
}
