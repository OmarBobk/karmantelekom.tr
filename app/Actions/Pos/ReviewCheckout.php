<?php

declare(strict_types=1);

namespace App\Actions\Pos;

use App\Actions\Network\ReservationGuard;
use App\Actions\Storefront\BranchOrderHolds;
use App\Enums\CheckoutAttemptStatus;
use App\Enums\Currency;
use App\Enums\TrackingMode;
use App\Enums\UnitStatus;
use App\Exceptions\Purchasing\InvalidAmountException;
use App\Models\CheckoutAttempt;
use App\Models\InventoryBalance;
use App\Models\InventoryUnit;
use App\Models\ProductDefinition;
use App\Models\Store;
use App\Models\StorefrontOrder;
use App\Models\User;
use App\Services\Idempotency;
use App\Services\Inventory\RecordedUnitCost;
use App\Services\Purchasing\LocalizedMoney;
use App\Services\Purchasing\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Price and check a cart on the server and persist it as a checkout attempt before payment.
 *
 * A new attempt gets a stable key, and is refused while the cashier has a terminal payment in
 * this store awaiting verification. Reviewing an existing open attempt replaces its cart and
 * advances its revision, but only until a terminal payment is started; after that the
 * reviewed payload is frozen. Availability is read without locks here and checked again under
 * locks when the sale is finalized.
 *
 * The optional customer is part of the reviewed payload: it must be one of the store's active
 * counter customers, choosing another one advances the revision, and it is frozen with the cart.
 *
 * So is the credit amount: the exact part of the total the customer will owe. A positive credit
 * needs a customer and the reviewer's sell_on_credit authority, cannot exceed the total, and
 * records the reviewer as its authorizer.
 */
class ReviewCheckout
{
    public const MAX_LINES = 100;

    public const MAX_QUANTITY = 9999;

    public const MAX_REASON_LENGTH = 500;

    /**
     * @param  array<string, array{definition_id?: mixed, unit_id?: mixed, quantity?: mixed, adjusted_price?: mixed, adjustment_reason?: mixed}>  $cart  Keyed by cart line key.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, Store $store, array $cart, ?string $attemptKey = null, ?int $expectedRevision = null, ?int $customerId = null, ?string $creditAmount = null, ?int $reservationId = null, ?int $storefrontOrderId = null): CheckoutAttempt
    {
        Gate::forUser($actor)->authorize('usePos', $store);

        $existing = $attemptKey === null ? null : self::findAttempt($store, $attemptKey);

        if ($existing !== null) {
            Gate::forUser($actor)->authorize('operate', $existing);
        }

        self::assertCustomerSelectable($store, $customerId);

        $creditMinor = self::parseCredit($creditAmount);

        if ($creditMinor > 0 && $storefrontOrderId !== null) {
            throw ValidationException::withMessages(['credit_amount' => __('storefront.orders.errors.pay_at_pickup')]);
        }

        if ($creditMinor > 0) {
            self::assertCreditAllowed($actor, $store, $customerId);
        }

        $storefrontOrder = $storefrontOrderId === null ? null : StorefrontOrder::query()->where('store_id', $store->id)->with('lines')->find($storefrontOrderId);

        if ($storefrontOrderId !== null && $storefrontOrder === null) {
            throw ValidationException::withMessages(['storefront_order' => __('storefront.orders.errors.link_invalid')]);
        }

        [$lines, $totals] = $this->priceCart($actor, $store, $cart, $storefrontOrder);

        if ($creditMinor > Money::fromDecimal($totals['total'])) {
            throw ValidationException::withMessages(['credit_amount' => __('pos.credit.errors.above_total', ['total' => LocalizedMoney::format(Money::fromDecimal($totals['total']))])]);
        }

        $reservationProblem = ReservationGuard::reviewProblem($store, collect($lines)->pluck('unit_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all(), $reservationId);

        if ($reservationProblem !== null) {
            throw ValidationException::withMessages(['reservation' => $reservationProblem]);
        }

        $orderProblem = BranchOrderHolds::reviewProblem($store->id, $lines, $storefrontOrderId);

        if ($orderProblem !== null) {
            throw ValidationException::withMessages(['storefront_order' => $orderProblem]);
        }

        $payloadHash = self::payloadHash($store, $lines, $customerId, $creditMinor, $reservationId, $storefrontOrderId);
        $credit = [
            'credit_amount' => Money::toDecimal($creditMinor),
            'credit_authorized_by' => $creditMinor > 0 ? $actor->id : null,
        ];

        if ($existing === null) {
            return DB::transaction(function () use ($actor, $store, $lines, $totals, $credit, $payloadHash, $customerId, $reservationId, $storefrontOrderId): CheckoutAttempt {
                $hasPendingTerminalPayment = $store->checkoutAttempts()
                    ->where('user_id', $actor->id)
                    ->pendingTerminalPayment()
                    ->lockForUpdate()
                    ->exists();

                if ($hasPendingTerminalPayment) {
                    throw ValidationException::withMessages(['cart' => __('pos.errors.terminal_payment_pending_elsewhere')]);
                }

                return CheckoutAttempt::query()->create([
                    'key' => (string) Str::uuid(),
                    'store_id' => $store->id,
                    'user_id' => $actor->id,
                    'customer_id' => $customerId,
                    'network_reservation_id' => $reservationId,
                    'storefront_order_id' => $storefrontOrderId,
                    'status' => CheckoutAttemptStatus::OPEN,
                    'revision' => 1,
                    'currency' => Currency::TRY,
                    'lines' => $lines,
                    ...$totals,
                    ...$credit,
                    'payload_hash' => $payloadHash,
                ]);
            });
        }

        return DB::transaction(function () use ($existing, $expectedRevision, $lines, $totals, $credit, $payloadHash, $customerId, $reservationId, $storefrontOrderId): CheckoutAttempt {
            $attempt = CheckoutAttempt::query()->whereKey($existing->id)->lockForUpdate()->firstOrFail();

            self::assertOpen($attempt);

            if ($attempt->isFrozen()) {
                throw ValidationException::withMessages(['attempt' => __('pos.errors.attempt_frozen')]);
            }

            if ($expectedRevision !== null && $attempt->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['attempt' => __('pos.errors.attempt_changed')]);
            }

            if (hash_equals($attempt->payload_hash, $payloadHash)) {
                return $attempt;
            }

            $attempt->update([
                'customer_id' => $customerId,
                'network_reservation_id' => $reservationId,
                'storefront_order_id' => $storefrontOrderId,
                'lines' => $lines,
                ...$totals,
                ...$credit,
                'payload_hash' => $payloadHash,
                'revision' => $attempt->revision + 1,
                'failure_code' => null,
                'failure_message' => null,
                'failed_at' => null,
            ]);

            return $attempt;
        });
    }

    public static function findAttempt(Store $store, string $attemptKey): CheckoutAttempt
    {
        return $store->checkoutAttempts()->where('key', Str::trim($attemptKey))->firstOrFail();
    }

    /**
     * @throws ValidationException
     */
    public static function assertOpen(CheckoutAttempt $attempt): void
    {
        if (! $attempt->isOpen()) {
            throw ValidationException::withMessages(['attempt' => __('pos.errors.attempt_closed', ['status' => $attempt->status->label()])]);
        }
    }

    /**
     * The sale's customer, when it has one, must be an active customer of the store. Checked at
     * review, again when payment starts, and at completion until payment has started; an
     * attempt frozen by a started payment completes with the customer it was reviewed for.
     *
     * @throws ValidationException
     */
    public static function assertCustomerSelectable(Store $store, ?int $customerId): void
    {
        if ($customerId === null) {
            return;
        }

        $customer = $store->customers()->find($customerId);

        if ($customer === null) {
            throw ValidationException::withMessages(['customer' => __('pos.customer.errors.unavailable')]);
        }

        if ($customer->isArchived()) {
            throw ValidationException::withMessages(['customer' => __('pos.customer.errors.archived_selected', ['name' => $customer->name])]);
        }
    }

    /**
     * A positive credit needs a store customer and the reviewer's current credit authority.
     *
     * @throws ValidationException
     */
    public static function assertCreditAllowed(User $actor, Store $store, ?int $customerId): void
    {
        if ($customerId === null || ! $store->customers()->whereKey($customerId)->exists()) {
            throw ValidationException::withMessages(['credit_amount' => __('pos.credit.errors.customer_required')]);
        }

        if (Gate::forUser($actor)->denies('sellOnCredit', $store)) {
            throw ValidationException::withMessages(['credit_amount' => __('pos.credit.errors.not_allowed')]);
        }
    }

    /**
     * Canonical decimal credit to minor units; blank means no credit.
     *
     * @throws ValidationException
     */
    private static function parseCredit(?string $creditAmount): int
    {
        if (Str::trim((string) $creditAmount) === '') {
            return 0;
        }

        try {
            return Money::parse((string) $creditAmount, Money::MAX_TOTAL_AMOUNT, allowZero: true);
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['credit_amount' => __('pos.credit.errors.invalid')]);
        }
    }

    /**
     * Fingerprint of everything the cashier reviewed: items, revisions, quantities, prices, and
     * the discount limit each discounted line was checked against, the customer when one was
     * chosen, and the credit when there is one. A walk-in or fully paid payload hashes exactly as
     * it did before customers and credit existed.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public static function payloadHash(Store $store, array $lines, ?int $customerId = null, int $creditMinor = 0, ?int $reservationId = null, ?int $storefrontOrderId = null): string
    {
        $payload = [
            'store_id' => $store->id,
            'lines' => array_map(function (array $line): array {
                $fingerprint = [
                    $line['key'], $line['definition_id'], $line['unit_id'], $line['unit_revision'],
                    $line['quantity'], $line['list_unit_price'], $line['unit_price'], $line['adjustment_reason'],
                    $line['discount_limit'] ?? null, $line['discount_basis_points'] ?? null,
                    $line['lowest_unit_price'] ?? null, $line['discounted_by'] ?? null,
                ];

                // Only when true so ordinary discounts keep the pre-§9.7 hash shape.
                if (! empty($line['below_floor_confirmed'])) {
                    $fingerprint[] = true;
                }

                return $fingerprint;
            }, $lines),
        ];

        if ($customerId !== null) {
            $payload['customer_id'] = $customerId;
        }

        if ($creditMinor > 0) {
            $payload['credit_minor'] = $creditMinor;
        }

        if ($reservationId !== null) {
            $payload['network_reservation_id'] = $reservationId;
        }

        if ($storefrontOrderId !== null) {
            $payload['storefront_order_id'] = $storefrontOrderId;
        }

        return Idempotency::fingerprint($payload);
    }

    /**
     * @param  array<string, mixed>  $cart
     * @return array{0: list<array<string, mixed>>, 1: array{subtotal: string, discount_total: string, total: string}}
     *
     * @throws ValidationException
     */
    private function priceCart(User $actor, Store $store, array $cart, ?StorefrontOrder $storefrontOrder = null): array
    {
        if ($cart === []) {
            throw ValidationException::withMessages(['cart' => __('pos.errors.cart_empty')]);
        }

        if (count($cart) > self::MAX_LINES) {
            throw ValidationException::withMessages(['cart' => __('pos.errors.too_many_lines', ['max' => self::MAX_LINES])]);
        }

        ksort($cart, SORT_STRING);
        $authority = DiscountAuthority::for($actor, $store);

        $definitionIds = collect($cart)->pluck('definition_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $unitIds = collect($cart)->pluck('unit_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        /** @var Collection<int, ProductDefinition> $definitions */
        $definitions = ProductDefinition::query()->whereKey($definitionIds)->get()->keyBy('id');
        /** @var Collection<int, InventoryUnit> $units */
        $units = $store->units()->whereKey($unitIds)->with('identifiers')->get()->keyBy('id');
        /** @var Collection<int, InventoryBalance> $balances */
        $balances = $store->inventoryBalances()->whereIn('product_definition_id', $definitionIds)->get()->keyBy('product_definition_id');
        $held = BranchOrderHolds::heldQuantities($store->id, $definitionIds, $storefrontOrder?->id);
        $agreedPrices = $storefrontOrder === null ? [] : BranchOrderHolds::agreedPrices($storefrontOrder);

        $errors = [];
        $lines = [];

        foreach ($cart as $key => $input) {
            $key = (string) $key;
            $field = "lines.{$key}";
            $definition = $definitions->get((int) ($input['definition_id'] ?? 0));

            if ($definition === null || ! $definition->is_active) {
                $errors["{$field}.item"] = __('pos.errors.item_unavailable');

                continue;
            }

            $unit = null;
            $quantity = 1;
            $balance = $balances->get($definition->id);

            if ($definition->tracking_mode === TrackingMode::QUANTITY) {
                $quantity = filter_var($input['quantity'] ?? null, FILTER_VALIDATE_INT);

                if ($quantity === false || $quantity < 1 || $quantity > self::MAX_QUANTITY || ($input['unit_id'] ?? null) !== null) {
                    $errors["{$field}.quantity"] = __('pos.errors.quantity_invalid', ['max' => self::MAX_QUANTITY]);

                    continue;
                }

                $sellable = (int) ($balance?->quantity ?? 0) - ($held[$definition->id] ?? 0);

                if ($sellable < $quantity) {
                    $errors["{$field}.quantity"] = __('pos.errors.insufficient_stock', ['available' => max(0, $sellable)]);

                    continue;
                }
            } else {
                $unit = $units->get((int) ($input['unit_id'] ?? 0));

                if ($unit === null || $unit->product_definition_id !== $definition->id) {
                    $errors["{$field}.item"] = __('pos.errors.unit_not_in_store');

                    continue;
                }

                if ($unit->status !== UnitStatus::AVAILABLE) {
                    $errors["{$field}.item"] = __('pos.errors.unit_unavailable', ['status' => $unit->status->label()]);

                    continue;
                }
            }

            $listPrice = $agreedPrices[$unit === null ? 'd'.$definition->id : 'u'.$unit->id] ?? SellingPrice::listPriceMinor($definition, $unit);

            if ($listPrice === null) {
                $errors["{$field}.price"] = __('pos.errors.not_priced');

                continue;
            }

            $costFloor = RecordedUnitCost::knownUnitFloorMinor($unit === null ? $balance : null, $unit, $quantity);
            [$unitPrice, $reason, $discount, $belowCostConfirmed, $lineErrors] = $this->discount(
                $input,
                $listPrice,
                $unit,
                $authority,
                $field,
                $costFloor,
            );

            if ($lineErrors !== []) {
                $errors += $lineErrors;

                continue;
            }

            try {
                $gross = Money::multiply($quantity, $listPrice);
                $lineTotal = Money::multiply($quantity, $unitPrice);
            } catch (InvalidAmountException) {
                $errors["{$field}.quantity"] = __('pos.errors.amount_too_large');

                continue;
            }

            $lines[] = [
                'key' => $key,
                'definition_id' => $definition->id,
                'unit_id' => $unit?->id,
                'unit_revision' => $unit?->lifecycle_revision,
                'tracking_mode' => $definition->tracking_mode->value,
                'name' => $definition->name,
                'model' => $definition->model,
                'sku' => $definition->sku,
                'barcode' => $definition->barcode,
                'unit_identifier' => $unit?->primaryIdentifierValue(),
                'unit_condition' => $unit?->condition->value,
                'quantity' => $quantity,
                'list_unit_price' => $listPrice,
                'unit_price' => $unitPrice,
                'gross' => $gross,
                'discount' => $gross - $lineTotal,
                'line_total' => $lineTotal,
                'adjustment_reason' => $reason,
                'discount_limit' => $discount['limit'] ?? null,
                'discount_basis_points' => $discount['basis_points'] ?? null,
                'lowest_unit_price' => $discount['lowest'] ?? null,
                'discounted_by' => $discount === null ? null : $actor->id,
                'below_floor_confirmed' => $belowCostConfirmed,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        try {
            $subtotal = Money::sum(array_column($lines, 'gross'));
            $discount = Money::sum(array_column($lines, 'discount'));
        } catch (InvalidAmountException) {
            throw ValidationException::withMessages(['cart' => __('pos.errors.amount_too_large')]);
        }

        return [$lines, [
            'subtotal' => Money::toDecimal($subtotal),
            'discount_total' => Money::toDecimal($discount),
            'total' => Money::toDecimal($subtotal - $discount),
        ]];
    }

    /**
     * A lower final unit price for one line within the actor's discount limit, which always
     * needs a reason. The limit is snapshotted so finalization can check it is still current.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: int, 1: ?string, 2: array{limit: string, lowest: int, basis_points: int|null}|null, 3: bool, 4: array<string, string>}
     */
    private function discount(
        array $input,
        int $listPrice,
        ?InventoryUnit $unit,
        DiscountAuthority $authority,
        string $field,
        ?int $recordedCostFloorMinor,
    ): array {
        $rawPrice = is_scalar($input['adjusted_price'] ?? null) ? Str::trim((string) $input['adjusted_price']) : '';
        $reason = is_scalar($input['adjustment_reason'] ?? null) ? Str::trim((string) $input['adjustment_reason']) : '';
        $allowBelowCost = filter_var($input['below_floor_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($rawPrice === '') {
            return [$listPrice, null, null, false, []];
        }

        if (! $authority->canDiscount()) {
            return [$listPrice, null, null, false, ["{$field}.adjusted_price" => __('pos.errors.discount_not_allowed')]];
        }

        try {
            $price = Money::parse($rawPrice, Money::MAX_UNIT_AMOUNT);
        } catch (InvalidAmountException) {
            return [$listPrice, null, null, false, ["{$field}.adjusted_price" => __('pos.errors.price_invalid', ['max' => LocalizedMoney::format(Money::MAX_UNIT_AMOUNT)])]];
        }

        if ($price === $listPrice) {
            return [$listPrice, null, null, false, []];
        }

        $refusal = $authority->refusal($listPrice, $price, $unit, $recordedCostFloorMinor, $allowBelowCost);

        if ($refusal !== null) {
            return [$listPrice, null, null, false, ["{$field}.adjusted_price" => $refusal]];
        }

        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            return [$listPrice, null, null, false, ["{$field}.adjustment_reason" => __('pos.errors.adjustment_reason_required', ['max' => self::MAX_REASON_LENGTH])]];
        }

        $costFloor = $recordedCostFloorMinor !== null && $recordedCostFloorMinor > 0
            ? min($recordedCostFloorMinor, $listPrice)
            : null;
        $confirmedBelowCost = $authority->isOwner && $allowBelowCost && $costFloor !== null && $price < $costFloor;

        return [$price, $reason, $authority->limitFor($listPrice, $unit, $recordedCostFloorMinor), $confirmedBelowCost, []];
    }
}
