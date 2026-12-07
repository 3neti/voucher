<?php

namespace LBHurtado\Voucher\Data;

use Spatie\LaravelData\Data;

class ExecutionEventsData extends Data
{
    /**
     * @param  array<int, ExecutionEventSubscriptionData>  $subscriptions
     */
    public function __construct(public array $subscriptions = [])
    {
        foreach ($this->subscriptions as $subscription) {
            if (! $subscription instanceof ExecutionEventSubscriptionData) {
                throw new \InvalidArgumentException('Execution event subscriptions must use the typed subscription data object.');
            }
        }
    }
}
