<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CustomerRepairStatus;
use App\Services\Purchasing\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A customer-owned phone left at a branch for repair. Tracks custody and an optional TRY estimate.
 * Payment and spare parts are separate batches; this never writes inventory or cashbox rows.
 *
 * @property int $id
 * @property int $store_id
 * @property int $customer_id
 * @property int $sequence
 * @property string $reference
 * @property string $phone_model
 * @property string|null $imei
 * @property string $reported_fault
 * @property string $physical_condition
 * @property string|null $accessories_received
 * @property CustomerRepairStatus $status
 * @property string|null $estimated_amount
 * @property int $revision
 * @property string $request_key
 * @property string $request_fingerprint
 * @property int $received_by
 * @property Carbon $received_at
 * @property int|null $started_by
 * @property Carbon|null $started_at
 * @property int|null $ready_by
 * @property Carbon|null $ready_at
 * @property int|null $closed_by
 * @property Carbon|null $closed_at
 */
class CustomerRepair extends Model
{
    public const MAX_MODEL_LENGTH = 120;

    public const MAX_IMEI_LENGTH = 32;

    public const MAX_FAULT_LENGTH = 1000;

    public const MAX_CONDITION_LENGTH = 500;

    public const MAX_ACCESSORIES_LENGTH = 500;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'store_id', 'customer_id', 'sequence', 'reference', 'phone_model', 'imei', 'reported_fault',
        'physical_condition', 'accessories_received', 'status', 'estimated_amount', 'revision',
        'request_key', 'request_fingerprint', 'received_by', 'received_at', 'started_by', 'started_at',
        'ready_by', 'ready_at', 'closed_by', 'closed_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['request_fingerprint'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Customer repairs are kept permanently.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CustomerRepairStatus::class,
            'sequence' => 'integer',
            'revision' => 'integer',
            'received_at' => 'datetime',
            'started_at' => 'datetime',
            'ready_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public static function formatReference(Store $store, int $sequence): string
    {
        return sprintf('%s-CR-%06d', $store->code, $sequence);
    }

    public function estimatedAmountMinor(): ?int
    {
        return $this->estimated_amount === null ? null : Money::fromDecimal($this->estimated_amount);
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function readyBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ready_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
