<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Enums\CustomerRepairPaymentMethod;
use App\Services\Purchasing\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Fee collected when a ready customer repair is handed over. One payment per repair; append-only.
 *
 * @property int $id
 * @property int $store_id
 * @property int $customer_repair_id
 * @property Currency $currency
 * @property string $amount
 * @property CustomerRepairPaymentMethod $method
 * @property int|null $card_terminal_id
 * @property string|null $terminal_reference
 * @property int|null $cash_intake_id
 * @property int $received_by
 * @property Carbon $received_at
 * @property string $request_key
 * @property string $request_fingerprint
 */
class CustomerRepairPayment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'store_id', 'customer_repair_id', 'currency', 'amount', 'method', 'card_terminal_id',
        'terminal_reference', 'cash_intake_id', 'received_by', 'received_at', 'request_key', 'request_fingerprint',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['request_fingerprint'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Customer repair payments are append-only.'));
        static::deleting(fn () => throw new LogicException('Customer repair payments are kept permanently.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'method' => CustomerRepairPaymentMethod::class,
            'received_at' => 'datetime',
        ];
    }

    public function amountMinor(): int
    {
        return Money::fromDecimal($this->amount);
    }

    /**
     * The fee used by views and summaries: latest settlement correction, else the original amount.
     */
    public function effectiveAmountMinor(): int
    {
        $latest = $this->relationLoaded('latestSettlementCorrection')
            ? $this->latestSettlementCorrection
            : $this->latestSettlementCorrection()->first();

        return $latest === null ? $this->amountMinor() : $latest->newAmountMinor();
    }

    public function effectiveAmountDecimal(): string
    {
        return Money::toDecimal($this->effectiveAmountMinor());
    }

    /**
     * @return HasMany<CustomerRepairSettlementCorrection, $this>
     */
    public function settlementCorrections(): HasMany
    {
        return $this->hasMany(CustomerRepairSettlementCorrection::class);
    }

    /**
     * @return HasOne<CustomerRepairSettlementCorrection, $this>
     */
    public function latestSettlementCorrection(): HasOne
    {
        return $this->hasOne(CustomerRepairSettlementCorrection::class)->latestOfMany();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisibleTo(Builder $query, User $user, Store $store): Builder
    {
        $query->where('store_id', $store->id);

        if (! $user->can('viewAllSales', $store)) {
            $query->where('received_by', $user->id);
        }

        return $query;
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
     * @return BelongsTo<User, $this>
     */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * @return BelongsTo<CardTerminal, $this>
     */
    public function terminal(): BelongsTo
    {
        return $this->belongsTo(CardTerminal::class, 'card_terminal_id');
    }

    /**
     * @return BelongsTo<CashIntake, $this>
     */
    public function cashIntake(): BelongsTo
    {
        return $this->belongsTo(CashIntake::class);
    }
}
