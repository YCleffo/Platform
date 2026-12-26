<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

final readonly class ShopCapabilities
{
    /** @param list<string> $methods */
    public function __construct(
        public bool $test,
        public array $methods,
        public ?string $taxpayerNumber,
        public ?string $cashbox,
    ) {
    }
}
