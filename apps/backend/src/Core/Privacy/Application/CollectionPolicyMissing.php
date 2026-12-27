<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

final class CollectionPolicyMissing extends \DomainException
{
    public function __construct(public readonly string $source)
    {
        parent::__construct('No approved collection policy for source ' . $source . '.');
    }
}
