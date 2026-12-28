<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

/** The request expired or a concurrent update made it ineligible before the transport ran. */
final class RefundDispatchSkipped extends \RuntimeException
{
}
