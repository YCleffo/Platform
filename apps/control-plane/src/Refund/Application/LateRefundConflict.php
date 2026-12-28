<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

/** The provider payout has been verified and its discrepancy has been recorded. */
final class LateRefundConflict extends \DomainException
{
}
