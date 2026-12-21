<?php

declare(strict_types=1);

use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Db\Pgsql\Driver;

if (getenv('CLASSROOM_TEST_DATABASE') !== 'classroom02_test') {
    throw new RuntimeException('An explicit opt-in to the isolated classroom02_test database is required.');
}
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '5432';
$driver = new Driver("pgsql:host=$host;port=$port;dbname=classroom02_test", getenv('DB_USER') ?: '', getenv('DB_PASSWORD') ?: '');
$connection = new Connection($driver, new SchemaCache(new ArrayCache()));
if ($connection->createCommand('SELECT current_database()')->queryScalar() !== 'classroom02_test') {
    throw new RuntimeException('Unexpected database for the classroom tests.');
}

return $connection;
