<?php

namespace App\Modules\Equipment\Model;

use App\Core\DataScope\DataScope;
use App\Core\DataScope\DataScopeQuery;
use App\Core\DataScope\HasDataScope;
use App\Core\Models\Concerns\HasStatusLabels;
use App\Modules\Organization\Model\Employee;
use App\Modules\Organization\Model\ProductionLine;
use App\Modules\Organization\Model\Workshop;
use Database\Factories\EquipmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $type
 * @property int $workshop_id
 * @property int $production_line_id
 * @property string $model
 * @property string $status
 * @property string $connection_status
 * @property Carbon|null $last_seen_at
 * @property int|null $heartbeat_timeout_seconds
 * @property array<int, array{raw: string, status: string}>|null $run_value_map
 * @property bool $enabled
 * @property int|null $owner_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['code', 'name', 'type', 'workshop_id', 'production_line_id', 'model', 'status', 'enabled', 'owner_id', 'heartbeat_timeout_seconds', 'run_value_map'])]
#[Table('mes_equipments')]
#[UseFactory(EquipmentFactory::class)]
class Equipment extends Model implements HasDataScope
{
    /** @use HasFactory<EquipmentFactory> */
    use HasFactory, HasStatusLabels;

    public const string RUNNING = 'running';

    public const string IDLE = 'idle';

    public const string FAULT = 'fault';

    public const string REPAIR = 'repair';

    public const string OFFLINE = 'offline';

    public const string CONNECTION_NEVER_CONNECTED = 'never_connected';

    public const string CONNECTION_ONLINE = 'online';

    public const string CONNECTION_SILENT = 'silent';

    public const array STATUSES = [
        self::RUNNING,
        self::IDLE,
        self::FAULT,
        self::REPAIR,
        self::OFFLINE,
    ];

    public const array STATUS_LABELS = [
        self::RUNNING => '运行',
        self::IDLE => '待机',
        self::FAULT => '故障',
        self::REPAIR => '维修',
        self::OFFLINE => '离线',
    ];

    public const array CONNECTION_STATUSES = [
        self::CONNECTION_NEVER_CONNECTED,
        self::CONNECTION_ONLINE,
        self::CONNECTION_SILENT,
    ];

    public const array CONNECTION_STATUS_LABELS = [
        self::CONNECTION_NEVER_CONNECTED => '未连接',
        self::CONNECTION_ONLINE => '在线',
        self::CONNECTION_SILENT => '失联',
    ];

    public const array TYPES = [
        'SMT 贴片机',
        '回流焊设备',
        'CNC 加工中心',
        '自动组装设备',
        '功能测试设备',
    ];

    /**
     * Mirrors the column default so freshly built models expose it.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::IDLE,
        'connection_status' => self::CONNECTION_NEVER_CONNECTED,
        'enabled' => true,
    ];

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->enabled()->whereIn('status', [self::RUNNING, self::IDLE]);
    }

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true);
    }

    /**
     * @return BelongsTo<Workshop, $this>
     */
    public function workshop(): BelongsTo
    {
        return $this->belongsTo(Workshop::class, 'workshop_id');
    }

    /**
     * @return BelongsTo<ProductionLine, $this>
     */
    public function productionLine(): BelongsTo
    {
        return $this->belongsTo(ProductionLine::class, 'production_line_id');
    }

    /**
     * Equipment sits on exactly one production line (required column), so the
     * row filter is direct.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInDataScope(Builder $query, DataScope $scope): void
    {
        DataScopeQuery::applyLineScope($query, $scope, function (array $lineIds) use ($query): void {
            $query->whereIn($this->getTable().'.production_line_id', $lineIds);
        });
    }

    public function dataScopeProductionLineId(): ?int
    {
        return $this->production_line_id;
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'owner_id');
    }

    /**
     * @return HasOne<EquipmentData, $this>
     */
    public function latestData(): HasOne
    {
        return $this->hasOne(EquipmentData::class)
            ->ofMany(
                ['recorded_at' => 'max'],
                fn (Builder $query) => $query->where('message_type', EquipmentData::TYPE_DATA),
            );
    }

    /**
     * The effective silence threshold: the per-device override, or the global default.
     */
    public function heartbeatTimeoutSeconds(): int
    {
        return max(1, (int) ($this->heartbeat_timeout_seconds ?? config('equipment.silence_timeout_seconds', 300)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'owner_id' => 'integer',
            'last_seen_at' => 'datetime',
            'heartbeat_timeout_seconds' => 'integer',
            'run_value_map' => 'array',
        ];
    }
}
