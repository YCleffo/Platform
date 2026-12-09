<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Yaml\Yaml;

final class OpenApiResponse
{
    public static function see(ApiTester $tester, string $file, string $method, string $path, int $status): void
    {
        $tester->seeResponseCodeIs($status);
        $contract = Yaml::parseFile(dirname(__DIR__, 4) . '/contracts/openapi/' . $file);
        $response = $contract['paths'][$path][$method]['responses'][$status] ?? null;
        Assert::assertIsArray($response, "Undocumented response: $method $path ($status)");

        if (isset($response['$ref'])) {
            $prefix = '#/components/responses/';
            Assert::assertStringStartsWith($prefix, $response['$ref']);
            $response = $contract['components']['responses'][substr($response['$ref'], strlen($prefix))] ?? null;
            Assert::assertIsArray($response);
        }

        $schema = $response['content']['application/json']['schema'] ?? null;
        Assert::assertIsArray($schema, "Missing JSON schema: $method $path ($status)");
        $tester->seeResponseIsValidOnJsonSchemaString(json_encode(
            $schema + ['components' => $contract['components']],
            JSON_THROW_ON_ERROR,
        ));
    }
}
