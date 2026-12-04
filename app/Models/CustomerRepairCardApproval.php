<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CardApprovalStatus;
use App\Enums\Currency;
use App\Services\Purchasing\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Terminal approval recorded against a customer repair before cashless handover.
 *
 * @property int $id
 * @property int $customer_repair_id
 * @property string $terminal_payment_key
 * @property int $store_id
 * @property int $card_terminal_id
 * @property string $reference
 * @property Currency $currency
 * @property string $amount
 * @property CardApprovalStatus $status
 * @property int $recorded_by
 * @property Carbon $recorded_at
 */
class CustomerRepairCardApproval extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'customer_repair_id', 'terminal_payment_key', 'store_id', 'card_terminal_id', 'reference',
        'currency', 'amount', 'status', 'recorded_by', 'recorded_at',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Repair card approvals are append-only.'));
        static::deleting(fn () => throw new LogicException('Repair card approvals are kept.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'status' => CardApprovalStatus::class,
            'recorded_at' => 'datetime',
        ];
    }

    public function amountMinor(): int
    {
        return Money::fromDecimal($this->amount);
    }

    /**
     * @return BelongsTo<CustomerRepair, $this>
     */
    public function repair(): BelongsTo
    {
        return $this->belongsTo(CustomerRepair::class, 'customer_repair_id');
    }

    /**
     * @return BelongsTo<CardTerminal, $this>
     */
    public function terminal(): BelongsTo
    {
        return $this->belongsTo(CardTerminal::class, 'card_terminal_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
