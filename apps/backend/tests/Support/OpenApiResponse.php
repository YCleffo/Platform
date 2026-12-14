<?php

declare(strict_types=1);

namespace App\Tests\Support;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Constraints\Factory;
use JsonSchema\SchemaStorage;
use JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use Symfony\Component\Yaml\Yaml;

final class OpenApiResponse
{
    public static function see(ApiTester $tester, string $file, string $method, string $path, int $status): void
    {
        $tester->seeResponseCodeIs($status);
        $directory = dirname(__DIR__, 4) . '/contracts/openapi/';
        $contract = Yaml::parseFile($directory . $file);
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
        $storage = new class ($directory) extends SchemaStorage {
            public function __construct(private readonly string $directory)
            {
                parent::__construct();
            }

            public function getSchema(string $id)
            {
                $prefix = self::INTERNAL_PROVIDED_SCHEMA_URI;
                $file = substr($id, strlen($prefix));
                if (!isset($this->schemas[$id]) && str_starts_with($id, $prefix)
                    && preg_match('/\A[a-z0-9-]+\.yaml\z/', $file) === 1
                ) {
                    $this->addSchema($id, $this->withJsonSchemaTypes(Yaml::parseFile($this->directory . $file)));
                }
                return parent::getSchema($id);
            }

            public function withJsonSchemaTypes(array $schema): array
            {
                if (($schema['nullable'] ?? false) === true && is_string($schema['type'] ?? null)) {
                    $schema['type'] = [$schema['type'], 'null'];
                }
                foreach ($schema as &$value) {
                    if (is_array($value)) {
                        $value = $this->withJsonSchemaTypes($value);
                    }
                }
                return $schema;
            }
        };
        $schema = $storage->withJsonSchemaTypes($schema + ['components' => $contract['components']]);
        $body = json_decode($tester->grabResponse(), flags: JSON_THROW_ON_ERROR);
        $validator = new Validator(new Factory($storage));
        $validator->validate($body, $schema, Constraint::CHECK_MODE_VALIDATE_SCHEMA);
        Assert::assertTrue($validator->isValid(), json_encode(
            $validator->getErrors(),
            JSON_THROW_ON_ERROR,
        ));
    }
}
