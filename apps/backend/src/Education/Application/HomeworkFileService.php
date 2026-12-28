<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Storage\Application\StorageBudget;
use Psr\Http\Message\UploadedFileInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class HomeworkFileService
{
    public function __construct(
        private ConnectionInterface $db,
        private HomeworkService $homework,
        private FileStore $files,
        private Mutation $mutations,
        private StorageBudget $capacity,
    ) {}

    public function upload(Scope $scope, string $id, UploadedFileInterface $upload): array
    {
        return $this->persistUpload($scope, $id, $upload);
    }

    public function uploadStored(Scope $scope, string $id, StoredFile $file): array
    {
        return $this->persistUpload($scope, $id, $file);
    }

    public function assertUploadAllowed(Scope $scope, string $id): void
    {
        $this->db->transaction(fn(): ?string => $this->editable($scope, Input::uuid($id)));
    }

    private function persistUpload(Scope $scope, string $id, UploadedFileInterface|StoredFile $source): array
    {
        $cleanupKey = null;
        try {
            return $this->mutations->run(
                $scope,
                $scope->studentId === null ? 'homework_upload_material' : 'homework_upload_submission',
                function () use ($scope, $id, $source, &$cleanupKey): array {
                    $prepared = $source instanceof StoredFile ? $source : null;
                    $cleanupKey = $prepared?->key;
                    $recipient = $this->editable($scope, Input::uuid($id), $prepared);
                    $count = (int) $this->db->createCommand(
                        'SELECT count(*) FROM education.homework_files f
                        WHERE assignment_id=CAST(:id AS uuid) AND ((:recipient::uuid IS NULL AND purpose=\'material\')
                        OR EXISTS(SELECT 1 FROM education.homework_draft_files d WHERE d.file_id=f.id AND d.recipient_id=:recipient::uuid))',
                        [':id' => $id, ':recipient' => $recipient],
                    )->queryScalar();
                    if ($count >= 20) {
                        throw new EducationError(422, 'attachment_limit');
                    }
                    if ($source instanceof StoredFile) {
                        $stored = $source;
                    } else {
                        $stored = $this->files->store($source, false);
                        $cleanupKey = $stored->key;
                        $this->capacity->assertPublication($stored->key, $stored->size);
                    }
                    $file = $this->db->createCommand(
                        'INSERT INTO education.homework_files(organization_id,assignment_id,recipient_id,
                        owner_person_id,purpose,name,mime,size_bytes,sha256,storage_key)
                        VALUES(:org::uuid,:assignment::uuid,:recipient::uuid,:person::uuid,:purpose,:name,:mime,:size,:hash,:key::uuid)
                        RETURNING id::text,name,mime,size_bytes AS "sizeBytes",created_at::text AS "createdAt"',
                        [':org' => $scope->organizationId, ':assignment' => $id, ':recipient' => $recipient, ':person' => $scope->personId,
                            ':purpose' => $recipient === null ? 'material' : 'submission', ':name' => $stored->name, ':mime' => $stored->mime,
                            ':size' => $stored->size, ':hash' => $stored->sha256, ':key' => $stored->key],
                    )->queryOne();
                    if (!is_array($file)) {
                        throw new EducationError(503, 'file_store_unavailable');
                    }
                    if ($recipient !== null) {
                        $this->db->createCommand('INSERT INTO education.homework_draft_files(recipient_id,file_id)
                        VALUES(:recipient::uuid,:file::uuid)', [':recipient' => $recipient, ':file' => $file['id']])->execute();
                    }
                    return $file;
                },
            );
        } catch (\Throwable $error) {
            if ($cleanupKey !== null) {
                $this->files->remove($cleanupKey);
            }
            throw $error;
        }
    }

    public function unlink(Scope $scope, string $id, string $fileId): array
    {
        if ($scope->studentId === null) {
            throw new EducationError(403, 'access_denied');
        }
        return $this->mutations->run($scope, 'homework_delete_submission_file', function () use ($scope, $id, $fileId): array {
            $recipient = $this->editable($scope, Input::uuid($id));
            $this->db->createCommand(
                'DELETE FROM education.homework_draft_files WHERE recipient_id=:recipient::uuid AND file_id=:file::uuid',
                [':recipient' => $recipient, ':file' => Input::uuid($fileId)],
            )->execute();
            // Submitted version links and immutable bytes survive removing the draft attachment.
            return $this->homework->readDetail($scope, $id, true);
        });
    }

    public function fileForDownload(Scope $scope, string $fileId): array
    {
        $file = $this->db->createCommand(
            'SELECT * FROM education.homework_files WHERE id=:id::uuid AND organization_id=:org::uuid',
            [':id' => Input::uuid($fileId), ':org' => $scope->organizationId],
        )->queryOne();
        if (!is_array($file)) {
            throw new EducationError(404, 'file_not_found');
        }
        $detail = $this->homework->readDetail($scope, (string) $file['assignment_id'], $scope->studentId !== null);
        if ($file['recipient_id'] !== null) {
            if ($scope->studentId !== null && $file['recipient_id'] !== ($detail['recipient']['id'] ?? null)) {
                throw new EducationError(404, 'file_not_found');
            }
            if ($scope->studentId === null) {
                if ($this->db->createCommand(
                    'SELECT 1 FROM education.homework_version_files WHERE file_id=CAST(:id AS uuid)',
                    [':id' => $fileId],
                )->queryScalar() === false) {
                    throw new EducationError(404, 'file_not_found');
                }
                // Enforce the concrete student's privacy scope, beyond assignment-level authorization.
                $submission = $this->db->createCommand(
                    'SELECT id::text FROM education.homework_submissions WHERE recipient_id=:id::uuid',
                    [':id' => $file['recipient_id']],
                )->queryScalar();
                if (!is_string($submission)) {
                    throw new EducationError(404, 'file_not_found');
                }
                $this->homework->read('teacher_submission_detail', $scope, [], $submission);
            }
        }
        return $file;
    }

    public function download(Scope $scope, string $fileId): array
    {
        $file = $this->fileForDownload($scope, $fileId);
        return ['stream' => $this->files->open((string) $file['storage_key'], (int) $file['size_bytes'], (string) $file['sha256']),
            'name' => (string) $file['name'], 'mime' => (string) $file['mime'], 'size' => (int) $file['size_bytes'], 'sha256' => (string) $file['sha256']];
    }

    private function editable(Scope $scope, string $id, ?StoredFile $publication = null): ?string
    {
        // All file mutations lock the assignment first, matching publish/submit lock order.
        $this->db->createCommand(
            'SELECT id FROM education.homework_assignments WHERE id=:id::uuid AND organization_id=:org::uuid FOR UPDATE',
            [':id' => $id, ':org' => $scope->organizationId],
        )->queryOne();
        // Already stored objects have an exact quota delta. Preserve the storage
        // growth error if the plan expired, then recheck live access before linking.
        if ($publication !== null) {
            $this->capacity->assertPublication($publication->key, $publication->size);
        }
        $detail = $this->homework->readDetail($scope, $id, $scope->studentId !== null);
        if ($scope->studentId === null) {
            if ($detail['assignment']['status'] !== 'DRAFT') {
                throw new EducationError(409, 'materials_locked');
            }
            return null;
        }
        if (!isset($detail['recipient'], $detail['submission']) || $detail['assignment']['status'] !== 'PUBLISHED' || !in_array($detail['submission']['state'], ['NOT_STARTED','IN_PROGRESS','RETURNED'], true)) {
            throw new EducationError(409, 'submission_not_editable');
        }
        if ($detail['submission']['id'] === null) {
            $this->homework->write('save_draft', $scope, ['version' => 0, 'text' => ''], $id);
        }
        $recipient = Input::uuid($detail['recipient']['id']);
        $this->db->createCommand(
            'SELECT id FROM education.homework_submissions WHERE recipient_id=:id::uuid FOR UPDATE',
            [':id' => $recipient],
        )->queryOne();
        return $recipient;
    }
}
