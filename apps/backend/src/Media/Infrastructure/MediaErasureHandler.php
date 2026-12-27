<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Core\Privacy\Infrastructure\SubjectErasureHandler;
use App\Storage\Application\StorageCleanup;
use Closure;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class MediaErasureHandler extends SubjectErasureHandler
{
    /** @param (Closure(string,string):void)|null $detach */
    public function __construct(
        ConnectionInterface $db,
        MediaRetention $inventory,
        private MediaAssetPurger $purger,
        private StorageCleanup $cleanup,
        private ?Closure $detach,
    ) {
        parent::__construct($db, $inventory);
    }

    protected function erase(string $subject): void
    {
        do {
            $assets = $this->db->createCommand(
                'SELECT id::text, organization_id::text FROM media.assets WHERE owner_person_id = :owner
                 ORDER BY id LIMIT 100 FOR UPDATE',
                [':owner' => $subject],
            )->queryAll();
            $keys = [];
            foreach ($assets as $asset) {
                $org = (string) $asset['organization_id'];
                $id = (string) $asset['id'];
                if ($this->detach !== null) {
                    ($this->detach)($org, $id);
                }
                array_push($keys, ...$this->purger->purge($org, $id));
            }
            // The Storage worker checks every remaining reference after the enclosing transaction commits.
            $this->cleanup->queue($keys);
        } while (count($assets) === 100);
    }
}
