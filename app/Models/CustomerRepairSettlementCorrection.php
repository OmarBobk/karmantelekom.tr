<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Purchasing\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Owner correction of a paid handed-over repair's direct costs and/or received fee. The original
 * payment row stays immutable; this append-only row carries the corrected amount used by views
 * and revenue summaries.
 *
 * @property int $id
 * @property int $store_id
 * @property int $customer_repair_id
 * @property int $customer_repair_payment_id
 * @property string|null $previous_parts_cost
 * @property string|null $new_parts_cost
 * @property string|null $previous_technician_cost
 * @property string|null $new_technician_cost
 * @property string $previous_amount
 * @property string $new_amount
 * @property string $reason
 * @property int $adjusted_by
 * @property Carbon $adjusted_at
 * @property string $request_key
 * @property string $request_fingerprint
 */
class CustomerRepairSettlementCorrection extends Model
{
    public const MAX_REASON_LENGTH = 500;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'store_id', 'customer_repair_id', 'customer_repair_payment_id', 'previous_parts_cost', 'new_parts_cost',
        'previous_technician_cost', 'new_technician_cost', 'previous_amount', 'new_amount', 'reason',
        'adjusted_by', 'adjusted_at', 'request_key', 'request_fingerprint',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['request_fingerprint'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Repair settlement corrections are append-only.'));
        static::deleting(fn () => throw new LogicException('Repair settlement corrections are kept permanently.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'adjusted_at' => 'datetime',
        ];
    }

    public function previousAmountMinor(): int
    {
        return Money::fromDecimal($this->previous_amount);
    }

    public function newAmountMinor(): int
    {
        return Money::fromDecimal($this->new_amount);
    }

    public function amountChanged(): bool
    {
        return $this->previous_amount !== $this->new_amount;
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return BelongsTo<CustomerRepair, $this>
     */
    public function repair(): BelongsTo
    {
        return $this->belongsTo(CustomerRepair::class, 'customer_repair_id');
    }

    /**
     * @return BelongsTo<CustomerRepairPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(CustomerRepairPayment::class, 'customer_repair_payment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function adjuster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }

    /**
     * @return HasOne<CashMovement, $this>
     */
    public function cashMovement(): HasOne
    {
        return $this->hasOne(CashMovement::class, 'customer_repair_settlement_correction_id');
    }
}
