<?php

namespace App\Modules\Quality\Model;

use App\Modules\Process\Model\Process;
use App\Modules\Product\Model\Product;
use Database\Factories\QualityPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property int $product_id
 * @property string $inspection_type
 * @property int|null $process_id
 * @property string $version
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to
 * @property bool $is_active
 * @property string|null $remark
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, self> $overlaps
 */
#[Fillable([
    'code',
    'name',
    'product_id',
    'inspection_type',
    'process_id',
    'version',
    'valid_from',
    'valid_to',
    'is_active',
    'remark',
])]
#[Table('mes_quality_plans')]
#[UseFactory(QualityPlanFactory::class)]
class QualityPlan extends Model
{
    /** @use HasFactory<QualityPlanFactory> */
    use HasFactory;

    public const string IPQC = 'ipqc';

    public const string OQC = 'oqc';

    public const array TYPES = [self::IPQC, self::OQC];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Process, $this>
     */
    public function process(): BelongsTo
    {
        return $this->belongsTo(Process::class);
    }

    /**
     * @return HasMany<QualityPlanItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(QualityPlanItem::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function forScope(Builder $query, int $productId, string $inspectionType, ?int $processId): void
    {
        $query->where('product_id', $productId)
            ->where('inspection_type', $inspectionType)
            ->where('process_id', $processId);
    }

    /**
     * @template TPlan of self
     *
     * @param  Collection<int, TPlan>  $plans
     */
    public static function loadOverlappingPlans(Collection $plans): void
    {
        if ($plans->isEmpty()) {
            return;
        }

        $table = (new self)->getTable();
        $overlaps = self::query()
            ->join("{$table} as compared", function (JoinClause $join) use ($table): void {
                $join->on("{$table}.product_id", '=', 'compared.product_id')
                    ->on("{$table}.inspection_type", '=', 'compared.inspection_type')
                    ->where(function (JoinClause $scope) use ($table): void {
                        $scope->whereColumn("{$table}.process_id", 'compared.process_id')
                            ->orWhere(fn (JoinClause $bothNull) => $bothNull
                                ->whereNull("{$table}.process_id")->whereNull('compared.process_id'));
                    })
                    ->on("{$table}.id", '!=', 'compared.id');
            })
            ->whereIn('compared.id', $plans->pluck('id'))
            ->where("{$table}.is_active", true)
            ->where(fn (Builder $query) => $query->whereNull('compared.valid_to')
                ->orWhereColumn("{$table}.valid_from", '<=', 'compared.valid_to'))
            ->where(fn (Builder $query) => $query->whereNull("{$table}.valid_to")
                ->orWhereColumn("{$table}.valid_to", '>=', 'compared.valid_from'))
            ->orderBy("{$table}.valid_from")
            ->orderBy("{$table}.id")
            ->get(["{$table}.*", 'compared.id as overlapping_for_id'])
            ->groupBy('overlapping_for_id');

        foreach ($plans as $plan) {
            $plan->setRelation('overlaps', $overlaps->get($plan->id, collect())->values());
        }
    }

    /** @return Collection<int, self> */
    public function overlappingPlans(): Collection
    {
        self::loadOverlappingPlans(collect([$this]));

        return $this->overlaps;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_to' => 'date',
            'is_active' => 'boolean',
        ];
    }
}
