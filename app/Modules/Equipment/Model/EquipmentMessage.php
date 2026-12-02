<?php

namespace App\Modules\Equipment\Model;

use Database\Factories\EquipmentMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $equipment_id
 * @property string $message_key
 * @property string $topic
 * @property string $payload
 * @property string $status
 * @property int $attempts
 * @property string|null $last_error
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $failed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'equipment_id',
    'message_key',
    'topic',
    'payload',
    'status',
    'attempts',
    'last_error',
    'received_at',
    'processed_at',
    'failed_at',
])]
#[Table('mes_equipment_messages', dateFormat: 'Y-m-d H:i:s.u')]
#[UseFactory(EquipmentMessageFactory::class)]
class EquipmentMessage extends Model
{
    /** @use HasFactory<EquipmentMessageFactory> */
    use HasFactory;

    public const string PENDING = 'pending';

    public const string PROCESSING = 'processing';

    public const string PROCESSED = 'processed';

    public const string FAILED = 'failed';

    public const array STATUSES = [
        self::PENDING,
        self::PROCESSING,
        self::PROCESSED,
        self::FAILED,
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::PENDING,
        'attempts' => 0,
    ];

    /**
     * @return BelongsTo<Equipment, $this>
     */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'failed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
