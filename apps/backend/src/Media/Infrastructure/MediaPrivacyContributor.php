<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Core\Privacy\Application\PagedPersonalDataContributor;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataSection;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Only subject-owned metadata. Storage keys, upload sessions and playback credentials stay internal. */
final readonly class MediaPrivacyContributor implements PagedPersonalDataContributor
{
    public function __construct(private ConnectionInterface $db) {}

    public function code(): string
    {
        return 'media.export';
    }

    public function categories(): array
    {
        return ['media'];
    }

    public function collect(PersonalDataExportContext $context): PersonalDataSection
    {
        $records = [];
        foreach ($this->pages($context) as $page) {
            array_push($records, ...$page->records);
        }
        return new PersonalDataSection($this->code(), $this->categories(), $records);
    }

    public function pages(PersonalDataExportContext $context): iterable
    {
        $after = null;
        do {
            /** @var list<array<string, mixed>> $rows */
            $rows = $this->db->createCommand(<<<'SQL'
                SELECT id::text, organization_id::text AS "organizationId", kind, original_name AS "originalName",
                    original_mime AS "originalMime", size_bytes AS "sizeBytes", status, created_at::text AS "createdAt",
                    deleted_at::text AS "deletedAt"
                FROM media.assets WHERE owner_person_id = CAST(:subject AS uuid)
                  AND (CAST(:after AS uuid) IS NULL OR id > CAST(:after AS uuid))
                ORDER BY id LIMIT 200
                SQL, [':subject' => $context->subjectPersonId, ':after' => $after])->queryAll();
            if ($rows === [] && $after !== null) {
                return;
            }
            yield new PersonalDataSection($this->code(), $this->categories(), $rows);
            if ($rows === []) {
                return;
            }
            $after = (string) $rows[array_key_last($rows)]['id'];
        } while (count($rows) === 200);
    }
}
