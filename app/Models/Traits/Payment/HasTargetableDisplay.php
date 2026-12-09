<?php

namespace App\Models\Traits\Payment;

use App\Models\BankProfile;
use App\Models\PurchaseOrder;
use App\Models\RegisteredOrder;

trait HasTargetableDisplay
{
    public function getTargetableDisplay(bool $withDate = false): string
    {
        if (! $this->targetable) {
            return '-';
        }

        $name = match ($this->targetable_type) {
            PurchaseOrder::class, RegisteredOrder::class => $withDate
                ? $this->targetable?->formatted_name
                : $this->targetable?->formatted_name_without_date,

            default => $this->targetable?->id,
        };

        return (string) $name;
    }

    public function getTargetableContracts(): array
    {
        $target = $this->targetable;

        return match (true) {
            $target instanceof RegisteredOrder => [$target->contract_no],
            $target instanceof PurchaseOrder => $target->registeredOrders->pluck('contract_no')->all(),
            $target instanceof BankProfile => [$target->registeredOrder?->contract_no],
            default => [],
        };
    }
}
