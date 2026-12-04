<?php

declare(strict_types=1);

namespace App\Enums;

enum CustomerRepairPaymentMethod: string
{
    case CASH = 'cash';
    case CARD = 'card';

    public function label(): string
    {
        return __('pos.payment_methods.'.$this->value);
    }
}
