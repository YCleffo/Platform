<?php

declare(strict_types=1);

namespace App\Tests\Unit\Activity;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class EducationBoundaryTest extends TestCase
{
    public function testEducationDoesNotQueryActivityTablesDirectly(): void
    {
        $root = dirname(__DIR__, 3) . '/src/Education';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        $violations = [];
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            if (preg_match('/\b(?:FROM|JOIN|UPDATE|INTO|TRUNCATE)\s+(?:ONLY\s+)?"?activity"?\s*\./i', $source) === 1) {
                $violations[] = $file->getFilename();
            }
        }

        self::assertSame([], $violations, 'Use Activity application reads and tenant-scoped projections.');
    }
}
