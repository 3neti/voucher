<?php

namespace LBHurtado\Voucher\Data;

use Spatie\LaravelData\Data;

class ExecutionEventDeliveryData extends Data
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $payload
     */
    public function __construct(
        public string $method = 'POST',
        public string $connection = '',
        public ?int $connection_version = null,
        public ?string $path = null,
        public array $headers = [],
        public array $payload = [],
    ) {
        if (! in_array($this->method, ['POST', 'GET', 'PUT', 'PATCH'], true)) {
            throw new \InvalidArgumentException('Execution event delivery supports POST, GET, PUT, and PATCH only.');
        }

        if ($this->connection === '') {
            throw new \InvalidArgumentException('Execution event delivery requires an integration connection.');
        }

        if ($this->path !== null && ($this->path === '' || $this->path[0] !== '/')) {
            throw new \InvalidArgumentException('Execution event delivery paths must begin with /.');
        }

        if (array_key_exists('authorization', array_change_key_case($this->headers, CASE_LOWER))) {
            throw new \InvalidArgumentException('Authorization headers are managed by the integration connection.');
        }
    }
}
