<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Activity\Infrastructure\Plugins\AssessmentActivityPlugin;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Workspace\Application\SearchSqlHelper;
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

    private function assertAvailable(string $organizationId, bool $forWrite = false): void
    {
        $codes = array_intersect(['platform-assessment', 'platform-quiz'], $this->access->availability->enabledCodes($organizationId));
        if ($codes === []) {
            throw new HttpError(404, 'module_unavailable');
        }
        if ($forWrite) {
            $this->access->availability->lockEnabled($organizationId, reset($codes));
        }
    }

    /** @param array<string, mixed> $query */
    public function listQuestionBank(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.create');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $this->assertAvailable($orgId);
        [$offset, $limit] = ActivityPayload::pagination($query);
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
            $where .= " AND (content->>'prompt' ILIKE :q ESCAPE '!' OR explanation ILIKE :q ESCAPE '!')";
            $params[':q'] = SearchSqlHelper::escapeLike(trim($rawQ));
        }

        $rows = $this->db->createCommand(
            "SELECT id::text, category, tags::text AS \"tagsJson\", difficulty, question_type AS \"questionType\",
                    content::text AS \"contentJson\", answer_key::text AS \"answerKeyJson\", explanation,
                    default_points AS \"defaultPoints\", archived_at::text AS \"archivedAt\", updated_at::text AS \"updatedAt\"
             FROM activity.question_bank WHERE {$where} ORDER BY updated_at DESC, id DESC LIMIT :limit OFFSET :offset",
            $params + [':limit' => $limit + 1, ':offset' => $offset],
        )->queryAll();

        $nextOffset = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $nextOffset = $offset + $limit;
        }
        foreach ($rows as &$r) {
            $r['tags'] = json_decode((string) ($r['tagsJson'] ?? '[]'), true) ?: [];
            $r['content'] = json_decode((string) ($r['contentJson'] ?? '{}'), true) ?: [];
            $r['answerKey'] = json_decode((string) ($r['answerKeyJson'] ?? 'null'), true);
            unset($r['tagsJson'], $r['contentJson'], $r['answerKeyJson']);
        }
        unset($r);

        return ['items' => $rows, 'offset' => $offset, 'limit' => $limit, 'nextOffset' => $nextOffset];
    }

    /** @param array<string, mixed> $input */
    public function createQuestionBankItem(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.create');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        return $this->insertQuestions($orgId, $personId, [$this->normalizeQuestion($input)], false)[0];
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed>
     */
    private function normalizeQuestion(array $input): array
    {
        $qtype = $input['questionType'] ?? 'single_choice';
        if (!in_array($qtype, AssessmentActivityPlugin::QUESTION_TYPES, true)) {
            throw new HttpError(422, 'invalid_question_type');
        }
        $category = $input['category'] ?? 'general';
        $tags = $input['tags'] ?? [];
        $content = $input['content'] ?? ['prompt' => $input['prompt'] ?? ''];
        $explanation = $input['explanation'] ?? '';
        $points = $input['defaultPoints'] ?? 1;
        $difficulty = $input['difficulty'] ?? 1;
        if (!is_string($category) || mb_strlen(trim($category)) > 100 || !is_string($explanation)
            || !is_int($difficulty) || $difficulty < 1 || $difficulty > 3
            || !is_int($points) || $points < 1 || $points > 100
            || !is_array($tags) || !array_is_list($tags) || ActivityPayload::stringList($tags) !== $tags
            || !is_array($content) || array_is_list($content)) {
            throw new HttpError(422, 'invalid_question_structure');
        }
        $question = [
            'questionType' => $qtype, 'category' => trim($category) ?: 'general', 'tags' => $tags,
            'difficulty' => $difficulty, 'defaultPoints' => $points, 'content' => $content,
            'explanation' => $explanation, 'answerKey' => $input['answerKey'] ?? null,
        ];
        $this->validateQuestion($question);
        return $question;
    }

    /**
     * A retry after a lost response must also see rows that were archived since the first import.
     * PostgreSQL jsonb compares object keys independently of their order and preserves list order.
     *
     * @param list<array<string, mixed>> $questions
     * @return list<array<string, mixed>>
     */
    private function insertQuestions(string $org, string $person, array $questions, bool $import): array
    {
        try {
            $payload = json_encode($questions, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(422, 'invalid_question_structure');
        }
        // PostgreSQL jsonb cannot represent U+0000, including in keys or nested fields.
        if (str_contains(str_replace('\\\\', '', $payload), '\\u0000')) {
            throw new HttpError(422, 'invalid_question_structure');
        }
        return $this->db->transaction(function () use ($org, $person, $questions, $import, $payload): array {
            $this->assertAvailable($org, true);
            // Acquire before reading the bank so a waiter takes a fresh READ COMMITTED snapshot.
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
                [':key' => 'activity.bank:' . $org . ':' . strtolower($person)],
            )->execute();
            $rows = $this->db->createCommand(<<<'SQL'
WITH batch AS (
    SELECT item, min(position) AS pos
    FROM jsonb_array_elements(CAST(:items AS jsonb)) WITH ORDINALITY AS source(item, position)
    GROUP BY item
), pending AS MATERIALIZED (
    SELECT uuidv7() AS id, pos, item FROM batch
    WHERE NOT CAST(:import AS boolean) OR NOT EXISTS (
        SELECT 1 FROM activity.question_bank q
        WHERE q.organization_id = CAST(:org AS uuid) AND q.author_person_id = CAST(:person AS uuid)
          AND q.category = item->>'category' AND q.tags = item->'tags'
          AND q.difficulty = (item->>'difficulty')::integer AND q.question_type = item->>'questionType'
          AND q.content = item->'content' AND q.answer_key = item->'answerKey'
          AND q.explanation = item->>'explanation' AND q.default_points = (item->>'defaultPoints')::integer
    )
    ORDER BY pos
), added AS (
    INSERT INTO activity.question_bank (id, organization_id, author_person_id, category, tags, difficulty, question_type, content, answer_key, explanation, default_points)
    SELECT id, CAST(:org AS uuid), CAST(:person AS uuid), item->>'category', item->'tags',
        (item->>'difficulty')::integer, item->>'questionType', item->'content', item->'answerKey',
        item->>'explanation', (item->>'defaultPoints')::integer FROM pending
    RETURNING id
)
SELECT id::text, pos FROM pending JOIN added USING (id) ORDER BY pos
SQL, [':org' => $org, ':person' => $person, ':items' => $payload, ':import' => $import])->queryAll();
            $added = [];
            foreach ($rows as $row) {
                $added[] = ['id' => $row['id']] + $questions[(int) $row['pos'] - 1];
            }
            return $added;
        });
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

        $affected = $this->db->transaction(function () use ($orgId, $where, $params): int {
            $this->assertAvailable($orgId, true);
            return $this->db->createCommand(
                "UPDATE activity.question_bank SET archived_at = CASE WHEN :restore THEN NULL ELSE now() END, updated_at = now()
                 WHERE {$where}",
                $params,
            )->execute();
        });
        if ($affected === 0) {
            throw new HttpError(404, 'question_bank_item_not_found');
        }
        return ['id' => $qid, 'archived' => !$restore];
    }

    /** @param array<string, mixed> $input */
    public function importQuestionBank(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.create');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $items = $input['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 200) {
            throw new HttpError(422, 'invalid_question_batch');
        }
        $questions = [];
        foreach ($items as $index => $item) {
            try {
                if (!is_array($item) || array_is_list($item)) {
                    throw new HttpError(422, 'invalid_question_structure');
                }
                $questions[] = $this->normalizeQuestion(ActivityPayload::assoc($item));
            } catch (HttpError $error) {
                throw new HttpError($error->status, $error->reason, meta: ['itemNumber' => $index + 1]);
            }
        }
        $imported = $this->insertQuestions($orgId, $personId, $questions, true);
        return ['importedCount' => count($imported), 'skippedCount' => count($items) - count($imported), 'items' => $imported];
    }

    /** @param array<string, mixed> $question */
    private function validateQuestion(array $question): void
    {
        $content = ActivityPayload::assoc($question['content']);
        $answer = $question['answerKey'];
        $type = $question['questionType'];
        if (isset($content['tolerance']) && !is_float($content['tolerance']) && !is_int($content['tolerance'])) {
            throw new HttpError(422, 'invalid_numeric_tolerance');
        }
        foreach (['options', 'pairs', 'items'] as $key) {
            if (isset($content[$key]) && (!is_array($content[$key]) || !array_is_list($content[$key]))) {
                throw new HttpError(422, 'invalid_question_structure');
            }
        }
        foreach ($content['options'] ?? [] as $option) {
            $option = ActivityPayload::assoc($option);
            $id = $option['id'] ?? null;
            if (!is_string($id) || trim($id) !== $id || !is_string($option['label'] ?? null)) {
                throw new HttpError(422, 'invalid_option_structure');
            }
        }
        foreach ($content['pairs'] ?? [] as $pair) {
            $pair = ActivityPayload::assoc($pair);
            $left = $pair['left'] ?? null;
            $right = $pair['right'] ?? null;
            if (!is_array($answer) || !is_string($left) || !is_string($right) || ($answer[trim($left)] ?? null) !== trim($right)) {
                throw new HttpError(422, 'invalid_matching_pair');
            }
        }
        if (($type === 'true_false' && !is_bool($answer))
            || ($type === 'short_text' && !is_string($answer))
            || ($type === 'long_text' && $answer !== null && !is_string($answer))
            || ($type === 'multi_choice' && (!is_array($answer) || !array_is_list($answer)))
            || ($type === 'ordering' && $answer !== ($content['items'] ?? null))) {
            throw new HttpError(422, 'invalid_answer_key');
        }
        AssessmentActivityPlugin::validateQuestions([['id' => 'bank'] + $question]);
    }
}
