<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Question Bank 2.0 responsibilities of the Universal Activity Engine.
 */
final readonly class ActivityQuestionBankService
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
    ) {}

    /** @param array<string, mixed> $query */
    public function listQuestionBank(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.create');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $includeArchived = ($query['archived'] ?? '') === '1';
        $isAdmin = $this->access->isOrgAdmin($identity->accountId);

        $where = 'organization_id = CAST(:org AS uuid)' . ($includeArchived ? ' AND archived_at IS NOT NULL' : ' AND archived_at IS NULL');
        $params = [':org' => $orgId];
        if (!$isAdmin) {
            $where .= ' AND author_person_id = CAST(:person AS uuid)';
            $params[':person'] = $personId;
        }
        if (is_string($query['category'] ?? null) && $query['category'] !== '') {
            $where .= ' AND category = :cat';
            $params[':cat'] = $query['category'];
        }
        if (isset($query['difficulty']) && is_numeric($query['difficulty'])) {
            $where .= ' AND difficulty = :diff';
            $params[':diff'] = (int) $query['difficulty'];
        }
        if (is_string($query['type'] ?? null) && $query['type'] !== '') {
            $where .= ' AND question_type = :qtype';
            $params[':qtype'] = $query['type'];
        }
        $rawQ = $query['q'] ?? $query['search'] ?? null;
        if (is_string($rawQ) && trim($rawQ) !== '') {
            $where .= " AND (content->>'prompt' ILIKE :q OR explanation ILIKE :q)";
            $params[':q'] = '%' . trim($rawQ) . '%';
        }

        $rows = $this->db->createCommand(
            "SELECT id::text, category, tags::text AS \"tagsJson\", difficulty, question_type AS \"questionType\",
                    content::text AS \"contentJson\", answer_key::text AS \"answerKeyJson\", explanation,
                    default_points AS \"defaultPoints\", archived_at::text AS \"archivedAt\", updated_at::text AS \"updatedAt\"
             FROM activity.question_bank WHERE {$where} ORDER BY updated_at DESC LIMIT 200",
            $params,
        )->queryAll();

        foreach ($rows as &$r) {
            $r['tags'] = json_decode((string) ($r['tagsJson'] ?? '[]'), true) ?: [];
            $r['content'] = json_decode((string) ($r['contentJson'] ?? '{}'), true) ?: [];
            $r['answerKey'] = json_decode((string) ($r['answerKeyJson'] ?? 'null'), true);
            unset($r['tagsJson'], $r['contentJson'], $r['answerKeyJson']);
        }
        unset($r);

        return ['items' => $rows];
    }

    /** @param array<string, mixed> $input */
    public function createQuestionBankItem(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.create');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        $qtype = (string) ($input['questionType'] ?? 'single_choice');
        $allowed = ['single_choice', 'multi_choice', 'true_false', 'short_text', 'numeric', 'matching', 'ordering', 'long_text'];
        if (!in_array($qtype, $allowed, true)) {
            throw new HttpError(422, 'invalid_question_type');
        }
        $category = mb_substr(trim((string) ($input['category'] ?? 'general')) ?: 'general', 0, 100);
        $difficulty = max(1, min(3, (int) ($input['difficulty'] ?? 1)));
        $tags = ActivityPayload::stringList($input['tags'] ?? null);
        $content = is_array($input['content'] ?? null) ? $input['content'] : ['prompt' => (string) ($input['prompt'] ?? '')];
        $answerKey = $input['answerKey'] ?? null;
        $explanation = (string) ($input['explanation'] ?? '');
        $points = max(1, min(100, (int) ($input['defaultPoints'] ?? 1)));

        $id = (string) $this->db->createCommand(
            'INSERT INTO activity.question_bank (organization_id, author_person_id, category, tags, difficulty, question_type, content, answer_key, explanation, default_points)
             VALUES (CAST(:org AS uuid), CAST(:person AS uuid), :cat, CAST(:tags AS jsonb), :diff, :qt, CAST(:cnt AS jsonb), CAST(:ak AS jsonb), :exp, :pts)
             RETURNING id::text',
            [
                ':org' => $orgId,
                ':person' => $personId,
                ':cat' => $category,
                ':tags' => json_encode($tags, JSON_THROW_ON_ERROR),
                ':diff' => $difficulty,
                ':qt' => $qtype,
                ':cnt' => $content === [] ? '{}' : json_encode($content, JSON_THROW_ON_ERROR),
                ':ak' => json_encode($answerKey, JSON_THROW_ON_ERROR),
                ':exp' => $explanation,
                ':pts' => $points,
            ],
        )->queryScalar();

        return ['id' => $id, 'questionType' => $qtype, 'category' => $category, 'difficulty' => $difficulty, 'content' => $content, 'answerKey' => $answerKey, 'defaultPoints' => $points];
    }

    public function archiveQuestionBankItem(AuthenticatedIdentity $identity, string $organizationId, string $id, bool $restore = false): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.create');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $qid = RealtimeService::assertUuid($id, 'id');
        $isAdmin = $this->access->isOrgAdmin($identity->accountId);

        $where = 'id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)';
        $params = [':restore' => $restore, ':id' => $qid, ':org' => $orgId];
        if (!$isAdmin) {
            $where .= ' AND author_person_id = CAST(:person AS uuid)';
            $params[':person'] = $personId;
        }

        $affected = $this->db->createCommand(
            "UPDATE activity.question_bank SET archived_at = CASE WHEN :restore THEN NULL ELSE now() END, updated_at = now()
             WHERE {$where}",
            $params,
        )->execute();
        if ($affected === 0) {
            throw new HttpError(404, 'question_bank_item_not_found');
        }
        return ['id' => $qid, 'archived' => !$restore];
    }

    /** @param array<string, mixed> $input */
    public function importQuestionBank(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $items = is_array($input['items'] ?? null) ? $input['items'] : [];
        $imported = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $imported[] = $this->createQuestionBankItem($identity, $organizationId, ActivityPayload::assoc($item));
            }
        }
        return ['importedCount' => count($imported), 'items' => $imported];
    }
}
