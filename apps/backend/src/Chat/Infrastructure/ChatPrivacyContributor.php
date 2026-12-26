<?php

declare(strict_types=1);

namespace App\Chat\Infrastructure;

use App\Core\Privacy\Application\ModulePersonalDataContributor;
use App\Core\Privacy\Application\PagedPersonalDataContributor;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataSection;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ChatPrivacyContributor implements PagedPersonalDataContributor, ModulePersonalDataContributor
{
    private const PAGE_SIZE = 200;

    public function __construct(private ConnectionInterface $db) {}

    public function isInstalled(): bool
    {
        return $this->db->createCommand("SELECT to_regnamespace('chat')::text")->queryScalar() === 'chat';
    }

    public function code(): string
    {
        return 'chat.export';
    }

    public function categories(): array
    {
        return ['chat'];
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
        $queries = [
            'membership' => <<<'SQL'
                SELECT room_id::text AS "roomId", organization_id::text AS "organizationId", role, can_write AS "canWrite",
                       last_read_at::text AS "lastReadAt", joined_at::text AS "joinedAt", left_at::text AS "leftAt",
                       draft_updated_at::text AS "draftUpdatedAt", draft_text AS text
                FROM chat.members WHERE person_id = CAST(:subject AS uuid)
                SQL,
            'message' => <<<'SQL'
                SELECT id::text, room_id::text AS "roomId", organization_id::text AS "organizationId", kind,
                       body AS text, media_asset_id::text AS "mediaAssetId", created_at::text AS "createdAt",
                       edited_at::text AS "editedAt", deleted_at::text AS "deletedAt"
                FROM chat.messages WHERE sender_person_id = CAST(:subject AS uuid)
                SQL,
            'reaction' => <<<'SQL'
                SELECT id::text, message_id::text AS "messageId", organization_id::text AS "organizationId",
                       emoji, created_at::text AS "createdAt"
                FROM chat.reactions WHERE person_id = CAST(:subject AS uuid)
                SQL,
            'call' => <<<'SQL'
                SELECT c.id::text, c.room_id::text AS "roomId", c.organization_id::text AS "organizationId",
                       c.kind, c.state, c.initiator_id = cm.person_id AS outgoing, cm.status,
                       c.created_at::text AS "createdAt", cm.joined_at::text AS "joinedAt",
                       cm.left_at::text AS "leftAt", c.ended_at::text AS "endedAt", c.end_reason AS "endReason"
                FROM chat.call_members cm JOIN chat.calls c ON c.id = cm.call_id
                WHERE cm.person_id = CAST(:subject AS uuid)
                SQL,
        ];

        $yielded = false;
        foreach ($queries as $type => $query) {
            $offset = 0;
            do {
                $rows = $this->db->createCommand(
                    $query . "\nORDER BY 1 LIMIT " . self::PAGE_SIZE . ' OFFSET :offset',
                    [':subject' => $context->subjectPersonId, ':offset' => $offset],
                )->queryAll();
                if ($rows === []) {
                    break;
                }
                $records = [];
                /** @var array<string, mixed> $row */
                foreach ($rows as $row) {
                    $text = $row['text'] ?? null;
                    unset($row['text']);
                    $record = ['type' => $type, ...$row];
                    if (is_string($text)) {
                        $record['textParts'] = self::textParts($text);
                    }
                    $records[] = $record;
                }
                $yielded = true;
                yield new PersonalDataSection($this->code(), $this->categories(), $records);
                $offset += count($rows);
            } while (count($rows) === self::PAGE_SIZE);
        }
        if (!$yielded) {
            yield new PersonalDataSection($this->code(), $this->categories(), []);
        }
    }

    /** @return list<string> */
    private static function textParts(string $text): array
    {
        $parts = [];
        for ($offset = 0, $bytes = strlen($text); $offset < $bytes;) {
            $part = mb_strcut($text, $offset, 4096, 'UTF-8');
            if ($part === '') {
                throw new \UnexpectedValueException('Chat data could not be encoded for export.');
            }
            $parts[] = $part;
            $offset += strlen($part);
        }
        return $parts;
    }
}
