<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

/** A module that releases references declares their target types without making Core depend on that module. */
interface ReleasesErasureReferences extends PersonalDataErasureHandler
{
    /** @return list<string> */
    public function referencedResourceTypes(): array;
}
