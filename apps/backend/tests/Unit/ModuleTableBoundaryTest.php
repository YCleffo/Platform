<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ModuleTableBoundaryTest extends TestCase
{
    /** @return array<string, array{string,string}> */
    public static function boundaries(): array
    {
        return [
            'Education reads Activity via projections' => ['Education', 'activity'],
            'DeviceManagement uses Education ports' => ['DeviceManagement', 'education'],
            'Storage uses Education inventory' => ['Storage', 'education'],
        ];
    }

    #[DataProvider('boundaries'), CodeceptionDataProvider('boundaries')]
    public function testModuleDoesNotQueryAnotherOwnersTablesDirectly(string $consumer, string $schema): void
    {
        $root = dirname(__DIR__, 2) . '/src/' . $consumer;
        $pattern = '/\b(?:FROM|JOIN|UPDATE|INTO|TRUNCATE|LOCK\s+TABLE)\s+(?:ONLY\s+)?"?' . preg_quote($schema, '/') . '"?\s*\./i';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        $violations = [];
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            if (preg_match($pattern, $source) === 1) {
                $violations[] = $file->getFilename();
            }
        }

        self::assertSame([], $violations, "Use $schema application ports and tenant-scoped projections in $consumer.");
    }
}
