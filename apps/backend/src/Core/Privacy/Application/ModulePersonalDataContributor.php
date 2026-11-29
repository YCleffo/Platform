<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

interface ModulePersonalDataContributor extends PersonalDataContributor
{
    public function isInstalled(): bool;
}
