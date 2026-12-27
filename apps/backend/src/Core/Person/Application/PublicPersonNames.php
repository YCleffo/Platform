<?php

declare(strict_types=1);

namespace App\Core\Person\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Display names for people already visible to the caller through an authorized resource.
 * Historical authors may no longer be active. Never substitute an account label.
 */
final class PublicPersonNames
{
    public const string SQL = 'SELECT id, public_name FROM core.persons';

    public static function find(ConnectionInterface $db, string $personId): string
    {
        $name = $db->createCommand(
            'SELECT public_name FROM (' . self::SQL . ') names WHERE id = CAST(:person AS uuid)',
            [':person' => $personId],
        )->queryScalar();
        return is_string($name) ? $name : '';
    }
}
