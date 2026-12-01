<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\Currency;
use App\Enums\QuantityCostStatus;
use App\Enums\SaleLineCostStatus;
use App\Models\InventoryBalance;
use App\Models\InventoryUnit;
use App\Services\Purchasing\Money;

/**
 * Read-only known recorded unit-cost floor for POS discount limits (§9.7 / §15.2F).
 *
 * Returns null when cost is unknown — callers must not invent a zero floor.
 */
final class RecordedUnitCost
{
    /**
     * Lowest unit price that does not sell below the known recorded cost for this line.
     *
     * Quantity: ceil(WAC share for the line quantity ÷ line quantity). Device: included
     * acquisition + additional/parts/labor when that basis is known in TRY.
     */
    public static function knownUnitFloorMinor(?InventoryBalance $balance, ?InventoryUnit $unit, int $lineQuantity = 1): ?int
    {
        if ($unit !== null) {
            return self::deviceFloorMinor($unit);
        }

        return self::quantityFloorMinor($balance, $lineQuantity);
    }

    private static function quantityFloorMinor(?InventoryBalance $balance, int $lineQuantity): ?int
    {
        if ($balance === null || $lineQuantity < 1) {
            return null;
        }

        $status = $balance->cost_status instanceof QuantityCostStatus
            ? $balance->cost_status
            : QuantityCostStatus::from((string) ($balance->cost_status ?? QuantityCostStatus::EMPTY->value));

        if ($status !== QuantityCostStatus::KNOWN || $balance->cost_currency !== Currency::TRY->value || $balance->cost_total === null) {
            return null;
        }

        $poolQuantity = (int) $balance->quantity;

        if ($poolQuantity < 1 || $lineQuantity > $poolQuantity) {
            return null;
        }

        $share = QuantityCostPool::shareOutbound(
            Money::fromDecimal((string) $balance->cost_total),
            $poolQuantity,
            $lineQuantity,
        );

        return intdiv($share + $lineQuantity - 1, $lineQuantity);
    }

    private static function deviceFloorMinor(InventoryUnit $unit): ?int
    {
        $snapshot = DeviceSaleCost::snapshot($unit, forUpdate: false);

        return $snapshot['status'] === SaleLineCostStatus::KNOWN ? $snapshot['amount_minor'] : null;
    }
}
