<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CustomerRepairStatus;
use App\Services\Purchasing\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A customer-owned phone left at a branch for repair. Tracks custody, optional estimate/costs,
 * and fee collection at handover. Never writes inventory rows.
 *
 * @property int $id
 * @property int $store_id
 * @property int $customer_id
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $contact_phone_normalized
 * @property int $sequence
 * @property string $reference
 * @property string $phone_model
 * @property string|null $imei
 * @property string $reported_fault
 * @property string $physical_condition
 * @property string|null $accessories_received
 * @property CustomerRepairStatus $status
 * @property string|null $estimated_amount
 * @property string|null $parts_cost
 * @property string|null $technician_cost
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
 * @property string|null $terminal_payment_key
 * @property string|null $terminal_payment_request_key
 * @property string|null $terminal_payment_cleared_key
 * @property int|null $terminal_payment_terminal_id
 * @property string|null $terminal_payment_amount
 * @property int|null $terminal_payment_started_by
 * @property Carbon|null $terminal_payment_started_at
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
        'store_id', 'customer_id', 'contact_name', 'contact_phone', 'contact_phone_normalized', 'sequence', 'reference', 'phone_model', 'imei', 'reported_fault',
        'physical_condition', 'accessories_received', 'status', 'estimated_amount', 'parts_cost',
        'technician_cost', 'revision', 'request_key', 'request_fingerprint', 'received_by', 'received_at',
        'started_by', 'started_at', 'ready_by', 'ready_at', 'closed_by', 'closed_at',
        'terminal_payment_key', 'terminal_payment_request_key', 'terminal_payment_cleared_key',
        'terminal_payment_terminal_id', 'terminal_payment_amount', 'terminal_payment_started_by',
        'terminal_payment_started_at',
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
            'terminal_payment_started_at' => 'datetime',
        ];
    }

    public static function formatReference(Store $store, int $sequence): string
    {
        return sprintf('%s-CR-%06d', $store->code, $sequence);
    }

    /**
     * The customer name for this job: the corrected one, else the linked customer's.
     */
    public function contactName(): string
    {
        return $this->contact_name ?? (string) $this->customer?->name;
    }

    /**
     * The masked phone for this job: the corrected one, else the linked customer's.
     */
    public function maskedContactPhone(): string
    {
        $digits = (string) ($this->contact_phone_normalized ?? $this->customer?->phone_normalized);

        return $digits === '' ? '' : '••• '.substr($digits, -4);
    }

    public function estimatedAmountMinor(): ?int
    {
        return $this->estimated_amount === null ? null : Money::fromDecimal($this->estimated_amount);
    }

    public function partsCostMinor(): ?int
    {
        return $this->parts_cost === null ? null : Money::fromDecimal($this->parts_cost);
    }

    public function technicianCostMinor(): ?int
    {
        return $this->technician_cost === null ? null : Money::fromDecimal($this->technician_cost);
    }

    /**
     * Final fee minus recorded direct costs, or null when either cost is still unknown.
     */
    public function directProfitMinor(?int $feeMinor = null): ?int
    {
        $parts = $this->partsCostMinor();
        $technician = $this->technicianCostMinor();

        if ($parts === null || $technician === null) {
            return null;
        }

        $fee = $feeMinor ?? $this->payment?->effectiveAmountMinor();

        if ($fee === null) {
            return null;
        }

        return $fee - $parts - $technician;
    }

    /**
     * Paid handed-over jobs may still receive missing cost values; already-recorded costs stay fixed.
     */
    public function canCompleteDirectCosts(): bool
    {
        return $this->status === CustomerRepairStatus::HANDED_OVER
            && $this->payment !== null
            && ($this->parts_cost === null || $this->technician_cost === null);
    }

    /**
     * Paid handed-over jobs may receive an owner-only correction of recorded costs and fee.
     */
    public function canCorrectSettlement(): bool
    {
        return $this->status === CustomerRepairStatus::HANDED_OVER && $this->payment !== null;
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    public function hasStartedTerminalPayment(): bool
    {
        return $this->terminal_payment_started_at !== null;
    }

    public function terminalPaymentAmountMinor(): ?int
    {
        return $this->terminal_payment_amount === null ? null : Money::fromDecimal($this->terminal_payment_amount);
    }

    public function clearTerminalPaymentStart(?string $clearedKey = null): void
    {
        $this->forceFill([
            'terminal_payment_cleared_key' => $clearedKey ?? $this->terminal_payment_key,
            'terminal_payment_key' => null,
            'terminal_payment_request_key' => null,
            'terminal_payment_terminal_id' => null,
            'terminal_payment_amount' => null,
            'terminal_payment_started_by' => null,
            'terminal_payment_started_at' => null,
        ])->save();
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

    /**
     * @return BelongsTo<CardTerminal, $this>
     */
    public function terminalPaymentTerminal(): BelongsTo
    {
        return $this->belongsTo(CardTerminal::class, 'terminal_payment_terminal_id');
    }

    /**
     * @return HasOne<CustomerRepairPayment, $this>
     */
    public function payment(): HasOne
    {
        return $this->hasOne(CustomerRepairPayment::class);
    }

    /**
     * @return HasOne<CustomerRepairCardApproval, $this>
     */
    public function cardApproval(): HasOne
    {
        return $this->hasOne(CustomerRepairCardApproval::class);
    }

    public function lockCardApproval(): ?CustomerRepairCardApproval
    {
        return CustomerRepairCardApproval::query()
            ->where('customer_repair_id', $this->id)
            ->lockForUpdate()
            ->first();
    }
}
