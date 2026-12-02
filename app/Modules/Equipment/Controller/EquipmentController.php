<?php

namespace App\Modules\Equipment\Controller;

use App\Core\DataScope\DataScopeGuard;
use App\Core\Exceptions\ApiException;
use App\Core\Services\EntityService;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Modules\Equipment\FormRequest\StoreEquipmentRequest;
use App\Modules\Equipment\FormRequest\UpdateEquipmentRequest;
use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentData;
use App\Modules\Equipment\Resource\EquipmentResource;
use App\Modules\Equipment\Resource\EquipmentSummaryResource;
use App\Modules\Equipment\Service\EquipmentOeeService;
use App\Modules\Equipment\Service\EquipmentService;
use App\Modules\Organization\Model\Employee as OrganizationEmployee;
use App\Modules\Organization\Model\ProductionLine;
use App\Modules\Organization\Model\Workshop;
use App\Modules\System\Service\AccessControlService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EquipmentController extends Controller
{
    private const array RELATIONS = [
        'workshop',
        'productionLine',
        'owner',
    ];

    public function __construct(
        private readonly EquipmentService $equipments,
        private readonly EquipmentOeeService $oee,
        private readonly EntityService $entities,
        private readonly AccessControlService $access,
        private readonly DataScopeGuard $dataScope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Equipment::query()
            ->with(self::RELATIONS)
            ->inDataScope($this->dataScope->scope());

        return ApiResponse::paginated(
            $this->entities->paginateQuery(
                $query,
                array_filter(
                    $request->only(['workshop_id', 'production_line_id', 'type', 'status', 'connection_status', 'keyword', 'per_page']),
                    static fn (mixed $value): bool => is_scalar($value),
                ),
                ['code', 'name', 'model'],
                filterColumns: ['workshop_id', 'production_line_id', 'type', 'status', 'connection_status'],
            ),
            EquipmentResource::class,
        );
    }

    public function options(): JsonResponse
    {
        // shortcut: one page covers a demo factory's master data; add paging when it grows.
        $workshops = Workshop::query()
            ->where('status', true)
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'code', 'name'])
            ->map(fn (Workshop $workshop): array => $workshop->only(['id', 'code', 'name']));

        $lines = ProductionLine::query()
            ->where('status', true)
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'workshop_id', 'code', 'name'])
            ->map(fn (ProductionLine $line): array => $line->only(['id', 'workshop_id', 'code', 'name']));

        $employees = OrganizationEmployee::query()
            ->where('status', true)
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'employee_no', 'name'])
            ->map(fn (OrganizationEmployee $employee): array => $employee->only(['id', 'employee_no', 'name']));

        $equipments = Equipment::query()
            ->inDataScope($this->dataScope->scope())
            ->with(self::RELATIONS)
            ->available()
            ->orderBy('id')
            ->limit(200)
            ->get();

        return ApiResponse::success([
            'workshops' => $workshops,
            'production_lines' => $lines,
            'employees' => $employees,
            'equipments' => EquipmentResource::collection($equipments)->resolve(),
        ]);
    }

    public function monitor(Request $request): JsonResponse
    {
        $user = $request->user();
        $canMonitor = $user !== null && $this->access->allows($user, 'equipment.monitor.index');

        // 停用设备不参与实时监控，也不计入状态聚合。
        $equipments = Equipment::query()
            ->enabled()
            ->with([...self::RELATIONS, ...($canMonitor ? ['latestData'] : [])])
            ->inDataScope($this->dataScope->scope())
            ->orderBy('id')
            ->get();

        $data = [
            'items' => EquipmentResource::collection($equipments)->resolve(),
            'max_history_seconds' => EquipmentData::MAX_HISTORY_SECONDS,
        ];

        if ($canMonitor) {
            $data['status_counts'] = $this->equipments->statusCounts($this->dataScope->scope());
        }

        return ApiResponse::success($data);
    }

    public function history(Request $request, Equipment $equipment): JsonResponse
    {
        $this->dataScope->ensure($equipment);

        $data = $request->validate([
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
        ], [
            'start_at.required' => '请选择开始时间',
            'end_at.required' => '请选择结束时间',
            'end_at.after' => '结束时间必须晚于开始时间',
        ]);
        $start = CarbonImmutable::parse($data['start_at'])->utc();
        $end = CarbonImmutable::parse($data['end_at'])->utc();

        if ((int) $start->diffInSeconds($end) > EquipmentData::MAX_HISTORY_SECONDS) {
            throw new ApiException('查询时间区间不能超过 '.EquipmentData::MAX_HISTORY_DAYS.' 天', 422);
        }

        $samples = $this->equipments->history($equipment, $start, $end);

        return ApiResponse::success([
            'equipment' => EquipmentSummaryResource::make($equipment)->resolve(),
            'start_at' => $start->toISOString(),
            'end_at' => $end->toISOString(),
            'items' => $samples,
        ]);
    }

    public function oee(Request $request, Equipment $equipment): JsonResponse
    {
        $this->dataScope->ensure($equipment);

        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date'],
        ], [
            'from.required' => '请选择开始时间',
            'to.required' => '请选择结束时间',
        ]);
        $from = CarbonImmutable::parse($data['from'])->utc();
        $to = CarbonImmutable::parse($data['to'])->utc();

        if ($from->greaterThanOrEqualTo($to)) {
            throw new ApiException('结束时间必须晚于开始时间', 422);
        }

        return ApiResponse::success($this->oee->calculate($equipment, $from, $to, $this->dataScope->scope()));
    }

    public function store(StoreEquipmentRequest $request): JsonResponse
    {
        return ApiResponse::success(EquipmentResource::make(
            $this->equipments->create($request->validated())->load(self::RELATIONS),
        ));
    }

    public function update(UpdateEquipmentRequest $request, Equipment $equipment): JsonResponse
    {
        return ApiResponse::success(EquipmentResource::make(
            $this->equipments->update($equipment, $request->validated())->load(self::RELATIONS),
        ));
    }
}
