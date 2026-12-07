<?php

namespace LBHurtado\Voucher\Data;

use Spatie\LaravelData\Data;

class ExecutionEventSubscriptionData extends Data
{
    public function __construct(
        public string $event,
        public ExecutionEventDeliveryData $delivery,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_.-]{0,119}$/', $this->event)) {
            throw new \InvalidArgumentException('Execution event names must be lowercase dotted identifiers.');
        }
    }
}
