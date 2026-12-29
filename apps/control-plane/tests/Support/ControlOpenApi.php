<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Yaml\Yaml;

final class ControlOpenApi
{
    /** @return array<string, mixed> */
    public static function read(): array
    {
        $path = getenv('CONTROL_OPENAPI_FILE') ?: '/contracts/control-plane.yaml';
        if (!is_file($path)) {
            $path = dirname(__DIR__, 4) . '/contracts/openapi/control-plane.yaml';
        }
        Assert::assertFileExists($path, 'The repository OpenAPI contract must be available to parity tests.');
        $contract = Yaml::parseFile($path);
        Assert::assertIsArray($contract);

        return $contract;
    }
}
