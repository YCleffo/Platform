<?php

declare(strict_types=1);

namespace App\Education\Application;

use Psr\Http\Message\UploadedFileInterface;

/**
 * Education file upload, storage lifecycle, download authorization and listing.
 */
final readonly class EducationFileService
{
    public function __construct(
        private EducationStore $store,
        private EducationAccess $access,
        private FileStore $files,
        private Mutation $mutations,
        private EducationLessonService $lessons,
    ) {}

    /** @return array<string,mixed> */
    public function files(Scope $scope, int $offset): array
    {
        return EducationPage::resourcePage($this->access, $scope, $this->store->files($scope, null, $offset), $offset, 'file');
    }

    /** @return array<string,mixed> */
    public function upload(Scope $scope, UploadedFileInterface $upload, ?string $lessonId, bool $avatar): array
    {
        $this->assertFileUpload($scope, $lessonId, $avatar);
        return $this->uploadStored($scope, $this->files->store($upload, $avatar), $lessonId, $avatar);
    }

    public function assertFileUpload(Scope $scope, ?string $lessonId, bool $avatar): void
    {
        if ($lessonId !== null) {
            $lesson = $this->lessons->lesson($scope, Input::uuid($lessonId));
            if ($lesson['status'] === 'cancelled') {
                throw new EducationError(409, 'lesson_cancelled');
            }
        }
        if ($avatar && $lessonId !== null) {
            throw new EducationError(422, 'invalid_file');
        }
    }

    /** @return array<string,mixed> */
    public function uploadStored(Scope $scope, StoredFile $file, ?string $lessonId, bool $avatar): array
    {
        $this->assertFileUpload($scope, $lessonId, $avatar);
        try {
            return $this->mutations->run($scope, 'upload_file', fn(): array =>
            $this->store->createFile($scope, [
                'lessonId' => $lessonId,
                'name' => $file->name,
                'mime' => $file->mime,
                'purpose' => $avatar ? 'avatar' : 'material',
                'sizeBytes' => $file->size,
                'sha256' => $file->sha256,
                'storageKey' => $file->key,
            ]));
        } catch (\Throwable $error) {
            $this->files->remove($file->key);
            throw $error;
        }
    }

    /** @return array<string,mixed> */
    public function deleteFile(Scope $scope, string $id): array
    {
        $staged = null;
        try {
            $result = $this->mutations->run($scope, 'delete_file', function () use ($scope, $id, &$staged): array {
                $this->access->assertResource($scope, 'file', $id);
                $file = $this->store->deleteFile($scope, $id);
                $staged = $this->files->stageRemoval((string) $file['storageKey']);
                return ['id' => (string) $file['id'], 'deleted' => true];
            });
        } catch (\Throwable $error) {
            if ($staged !== null) {
                try {
                    $this->files->restoreRemoval($staged);
                } catch (\Throwable) {
                }
            }
            throw $error;
        }
        try {
            $this->files->purgeRemoval($staged);
        } catch (\Throwable) {
        }
        return $result;
    }

    /** @return array{id:string,lessonId:?string,name:string,mime:string,purpose:string,sizeBytes:int|string,sha256:string,storageKey:string} */
    public function fileForDownload(Scope $scope, string $id): array
    {
        $file = $this->store->file($scope, Input::uuid($id)) ?? throw new EducationError(404, 'not_found');
        $this->access->assertResource($scope, 'file', $id);
        if ($file['lessonId'] !== null) {
            if ($scope->studentId === null) {
                $this->lessons->lesson($scope, $file['lessonId']);
            } else {
                $this->access->assertResource($scope, 'lesson', $file['lessonId']);
            }
        }
        return $file;
    }

    /** @return array{stream:resource,name:string,mime:string,size:int,sha256:string} */
    public function download(Scope $scope, string $id): array
    {
        $file = $this->fileForDownload($scope, $id);
        $stream = $this->files->open($file['storageKey'], (int) $file['sizeBytes'], $file['sha256']);
        if (!is_resource($stream)) {
            throw new EducationError(500, 'file_open_failed');
        }
        return [
            'stream' => $stream,
            'name' => $file['name'],
            'mime' => $file['mime'],
            'size' => (int) $file['sizeBytes'],
            'sha256' => $file['sha256'],
        ];
    }
}
