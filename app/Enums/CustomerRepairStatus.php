<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Custody status of a customer-owned phone left for repair. Ready → handed over requires fee collection.
 */
enum CustomerRepairStatus: string
{
    case RECEIVED = 'received';
    case IN_PROGRESS = 'in_progress';
    case READY = 'ready';
    case HANDED_OVER = 'handed_over';
    case RETURNED_UNREPAIRED = 'returned_unrepaired';

    public function label(): string
    {
        return __('pos.repairs.statuses.'.$this->value);
    }

    public function isOpen(): bool
    {
        return match ($this) {
            self::RECEIVED, self::IN_PROGRESS, self::READY => true,
            self::HANDED_OVER, self::RETURNED_UNREPAIRED => false,
        };
    }

    public function isClosed(): bool
    {
        return ! $this->isOpen();
    }

    /**
     * The primary next step for an open job, or null when closed.
     */
    public function nextAction(): ?self
    {
        return match ($this) {
            self::RECEIVED => self::IN_PROGRESS,
            self::IN_PROGRESS => self::READY,
            self::READY => self::HANDED_OVER,
            self::HANDED_OVER, self::RETURNED_UNREPAIRED => null,
        };
    }

    public function nextActionLabel(): string
    {
        return match ($this) {
            self::RECEIVED => __('pos.repairs.actions.start'),
            self::IN_PROGRESS => __('pos.repairs.actions.mark_ready'),
            self::READY => __('pos.repairs.actions.collect_and_hand_over'),
            self::HANDED_OVER, self::RETURNED_UNREPAIRED => __('pos.repairs.actions.closed'),
        };
    }
}
