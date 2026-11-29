<?php

declare(strict_types=1);

require __DIR__ . '/guard.php';
$pdo = educationFixtureDatabase();
require '/app/src/Shared/Database/MigrationTimeline.php';
(new App\Shared\Database\MigrationTimeline($pdo, '/app/migrations'))->apply(true, adoptEducationFixtureHistory: true);
echo "Local Core and Education migrations applied.\n";
