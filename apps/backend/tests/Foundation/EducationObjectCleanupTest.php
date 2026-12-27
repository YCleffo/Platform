<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Education\Infrastructure\EducationObjectCleanup;
use App\Education\Infrastructure\S3FileStore;
use App\Environment;
use App\Storage\Infrastructure\S3ClientFactory;
use App\Storage\Infrastructure\S3Config;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class EducationObjectCleanupTest extends TestCase
{
    public function testPendingUploadCannotBlockTheNextQueuedObject(): void
    {
        require_once dirname(__DIR__) . '/bootstrap.php';
        Environment::prepare();
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $cleanup = $container->get(EducationObjectCleanup::class);
        $files = $container->get(S3FileStore::class);
        $s3 = $container->get(S3ClientFactory::class)->internal();
        $bucket = $container->get(S3Config::class)->bucketEducation;
        $staging = 'staging/' . \Symfony\Component\Uid\Uuid::v4()->toRfc4122() . '/' . bin2hex(random_bytes(16));
        $unused = S3FileStore::objectKey(\Symfony\Component\Uid\Uuid::v4()->toRfc4122());
        $transfer = $db->createCommand(<<<'SQL'
            WITH o AS (INSERT INTO core.organizations(code,name) VALUES(:code,'Cleanup QA') RETURNING id),
                 p AS (INSERT INTO core.persons(given_name,family_name) VALUES('Cleanup','QA') RETURNING id),
                 a AS (INSERT INTO core.accounts(person_id,account_type,status,label)
                     SELECT id,'human','active','Cleanup QA' FROM p RETURNING id)
            INSERT INTO education.file_transfers(organization_id,account_id,person_id,kind,name,expected_size,
                expected_sha256,staging_key,final_key)
            SELECT o.id,a.id,p.id,'file','test.txt',1,:hash,:key,uuidv7() FROM o,a,p
            RETURNING id,organization_id,person_id,account_id
            SQL, [':code' => 'cleanup.' . bin2hex(random_bytes(8)), ':key' => $staging, ':hash' => hash('sha256', 'x')])->queryOne();
        self::assertIsArray($transfer);
        try {
            foreach ([$staging, $unused] as $key) {
                $s3->putObject(['Bucket' => $bucket, 'Key' => $key, 'Body' => 'x']);
                $files->queue($key);
            }
            $db->createCommand("UPDATE education.object_cleanup SET queued_at = '2000-01-01' WHERE object_key = :key", [':key' => $staging])->execute();
            $db->createCommand("UPDATE education.object_cleanup SET queued_at = '2000-01-02' WHERE object_key = :key", [':key' => $unused])->execute();
            self::assertSame(0, $cleanup->run(1)['deleted']);
            self::assertSame(1, $cleanup->run(1)['deleted']);
            self::assertTrue($s3->doesObjectExistV2($bucket, $staging));
            self::assertFalse($s3->doesObjectExistV2($bucket, $unused));
            self::assertSame(1, (int) $db->createCommand(
                'SELECT count(*) FROM education.object_cleanup WHERE object_key=:key AND completed_at IS NULL AND attempts=0',
                [':key' => $staging],
            )->queryScalar());
        } finally {
            $db->transaction(static function () use ($db, $transfer, $staging, $unused): void {
                $db->createCommand(
                    'DELETE FROM education.object_cleanup WHERE object_key IN (:staging,:unused)',
                    [':staging' => $staging, ':unused' => $unused],
                )->execute();
                foreach (['education.file_transfers' => 'id', 'core.accounts' => 'account_id',
                    'core.persons' => 'person_id', 'core.organizations' => 'organization_id'] as $table => $field) {
                    $db->createCommand("DELETE FROM $table WHERE id=CAST(:id AS uuid)", [':id' => $transfer[$field]])->execute();
                }
            });
            foreach ([$staging, $unused] as $key) {
                $s3->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
            }
        }
    }
}
