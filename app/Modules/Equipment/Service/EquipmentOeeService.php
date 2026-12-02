<?php

namespace App\Modules\Equipment\Service;

use App\Core\DataScope\DataScope;
use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentMessage;
use App\Modules\Production\Model\ProductionReport;
use Carbon\CarbonImmutable;
use JsonException;

/**
 * Calculates one equipment's OEE for a half-open window.
 *
 * State intervals are interpreted from the inbox at read time. Report quantities
 * stay inside the caller's existing task data scope.
 */
final class EquipmentOeeService
{
    /**
     * @var list<string>
     */
    private const array LOADING_STATUSES = [
        Equipment::RUNNING,
        Equipment::IDLE,
        Equipment::FAULT,
        Equipment::REPAIR,
    ];

    /**
     * @return array{
     *     availability: float|null,
     *     performance: float|null,
     *     quality: float|null,
     *     oee: float|null,
     *     loading_seconds: int,
     *     running_seconds: int,
     *     qualified_quantity: float,
     *     defective_quantity: float
     * }
     */
    public function calculate(Equipment $equipment, CarbonImmutable $from, CarbonImmutable $to, DataScope $scope): array
    {
        [$loadingSeconds, $runningSeconds] = $this->durations($equipment, $from, $to);
        $totals = $this->totals($equipment, $from, $to, $scope);
        $qualified = $totals['qualified'];
        $defective = $totals['defective'];
        $quantity = $qualified + $defective;
        $availability = $loadingSeconds === 0 ? null : round($runningSeconds / $loadingSeconds, 6);
        $performance = $runningSeconds === 0
            ? null
            : ($quantity === 0.0 ? 0.0 : round($totals['standard_hours'] / ($runningSeconds / 3600), 6));
        $quality = $quantity === 0.0 ? null : round($qualified / $quantity, 6);
        $oee = ($availability === null || $performance === null || $quality === null)
            ? null
            : round($availability * $performance * $quality, 6);

        return [
            'availability' => $availability,
            'performance' => $performance,
            'quality' => $quality,
            'oee' => $oee,
            'loading_seconds' => $loadingSeconds,
            'running_seconds' => $runningSeconds,
            'qualified_quantity' => $qualified,
            'defective_quantity' => $defective,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function durations(Equipment $equipment, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to->getTimestamp();
        $threshold = $equipment->heartbeatTimeoutSeconds();
        $map = RunValueMap::resolve($equipment->run_value_map);
        $previous = null;
        $events = [];

        $messages = EquipmentMessage::query()
            ->where('equipment_id', $equipment->id)
            ->where('received_at', '<', $to)
            ->orderBy('received_at')
            ->orderBy('id')
            ->get(['payload', 'received_at']);

        foreach ($messages as $message) {
            $status = $this->canonicalStatus($message->payload, $map);

            if ($status === null) {
                continue;
            }

            $at = $message->received_at->getTimestamp();

            if ($at < $fromTs) {
                $previous = ['at' => $at, 'status' => $status];

                continue;
            }

            $events[] = ['at' => $at, 'status' => $status];
        }

        $loading = 0;
        $running = 0;
        $segmentStart = $fromTs;
        $activeStatus = null;
        $activeSilence = null;

        if ($previous !== null && $fromTs < $previous['at'] + $threshold) {
            $activeStatus = $previous['status'];
            $activeSilence = $previous['at'] + $threshold;
        }

        foreach ($events as $event) {
            if ($activeStatus !== null) {
                $this->accumulate($activeStatus, $segmentStart, min($activeSilence, $event['at']), $fromTs, $toTs, $loading, $running);
            }

            $segmentStart = $event['at'];
            $activeStatus = $event['status'];
            $activeSilence = $event['at'] + $threshold;
        }

        if ($activeStatus !== null && $activeSilence !== null) {
            $this->accumulate($activeStatus, $segmentStart, min($activeSilence, $toTs), $fromTs, $toTs, $loading, $running);
        }

        return [$loading, $running];
    }

    /**
     * @param  array<string, string>  $map
     */
    private function canonicalStatus(string $payload, array $map): ?string
    {
        try {
            $decoded = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ! is_string($decoded['status'] ?? null)) {
            return null;
        }

        return $map[$decoded['status']] ?? null;
    }

    private function accumulate(
        string $status,
        int $start,
        int $end,
        int $fromTs,
        int $toTs,
        int &$loading,
        int &$running,
    ): void {
        $start = max($start, $fromTs);
        $end = min($end, $toTs);

        if ($end <= $start || ! in_array($status, self::LOADING_STATUSES, true)) {
            return;
        }

        $seconds = $end - $start;
        $loading += $seconds;

        if ($status === Equipment::RUNNING) {
            $running += $seconds;
        }
    }

    /**
     * @return array{qualified: float, defective: float, standard_hours: float}
     */
    private function totals(Equipment $equipment, CarbonImmutable $from, CarbonImmutable $to, DataScope $scope): array
    {
        $row = ProductionReport::query()
            ->inDataScope($scope)
            ->where('mes_production_reports.type', '!=', ProductionReport::REVERSED)
            ->where('mes_production_reports.reported_at', '>=', $from)
            ->where('mes_production_reports.reported_at', '<', $to)
            ->whereExists(function ($query) use ($equipment): void {
                $query->selectRaw('1')
                    ->from('mes_process_records')
                    ->whereColumn('mes_process_records.production_task_id', 'mes_production_reports.production_task_id')
                    ->whereColumn('mes_process_records.route_operation_id', 'mes_production_reports.route_operation_id')
                    ->where('mes_process_records.equipment_id', $equipment->id)
                    ->whereNotNull('mes_process_records.started_at');
            })
            ->join(
                'mes_route_operations',
                'mes_route_operations.id',
                '=',
                'mes_production_reports.route_operation_id',
            )
            ->selectRaw(<<<'SQL'
                COALESCE(SUM(mes_production_reports.qualified_quantity), 0) as qualified_quantity,
                COALESCE(SUM(mes_production_reports.defective_quantity), 0) as defective_quantity,
                COALESCE(SUM((mes_production_reports.qualified_quantity + mes_production_reports.defective_quantity) * mes_route_operations.standard_hours), 0) as standard_hours
            SQL)
            ->first();

        return [
            'qualified' => round((float) ($row->qualified_quantity ?? 0), 3),
            'defective' => round((float) ($row->defective_quantity ?? 0), 3),
            'standard_hours' => (float) ($row->standard_hours ?? 0),
        ];
    }
}
