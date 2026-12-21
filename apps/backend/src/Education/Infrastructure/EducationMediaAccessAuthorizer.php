<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Education\Application\HomeworkFileService;
use App\Education\Application\ParentReadService;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Application\MediaError;
use App\Media\Application\MediaScope;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class EducationMediaAccessAuthorizer implements MediaAccessAuthorizer
{
    public function __construct(
        private ConnectionInterface $db,
        private EducationAccess $access,
        private HomeworkFileService $homework,
        private ParentReadService $parents,
    ) {}

    /**
     * @param array<string,string> $assets Storage key by media asset ID in the requested organization.
     * @return array<string,true> Readable media asset IDs.
     */
    public function readableAssets(MediaScope $scope, array $assets): array
    {
        if ($assets === []) {
            return [];
        }
        $files = $this->db->createCommand(
            'SELECT request.key AS asset, file.id::text, file.purpose, file.assignment_id::text
             FROM jsonb_each_text(CAST(:assets AS jsonb)) request
             JOIN LATERAL (
                 SELECT id, purpose, assignment_id FROM education.homework_files
                 WHERE organization_id = :org::uuid
                   AND (id = request.key::uuid OR storage_key = request.value::uuid)
                 ORDER BY storage_key = request.value::uuid DESC
                 LIMIT 1
             ) file ON true',
            [':org' => $scope->organizationId, ':assets' => json_encode($assets, JSON_THROW_ON_ERROR)],
        )->queryAll();
        $allowed = [];
        /** @var array<string,mixed> $file */
        foreach ($files as $file) {
            if ($this->canDownload($scope, $file)) {
                $allowed[(string) $file['asset']] = true;
            }
        }
        return $allowed;
    }

    /** @param array<string,mixed> $file */
    private function canDownload(MediaScope $scope, array $file): bool
    {
        // Use the same assignment, submission and privacy checks as direct downloads.
        try {
            $reader = $this->access->homeworkFileScope($scope->identity, $scope->organizationId);
            $this->homework->fileForDownload($reader, (string) $file['id']);
            return true;
        } catch (EducationError $error) {
            if ($error->status >= 500) {
                throw new MediaError(503, 'media_access_unavailable');
            }
        }

        if ($file['purpose'] !== 'material') {
            return false;
        }
        $children = $this->db->createCommand(
            "SELECT r.student_id::text FROM education.homework_recipients r
             JOIN education.student_guardians g ON g.organization_id = r.organization_id AND g.student_id = r.student_id
             WHERE r.organization_id = :org::uuid AND r.assignment_id = :assignment::uuid
               AND g.guardian_person_id = :person::uuid AND g.status = 'confirmed'",
            [':org' => $scope->organizationId, ':assignment' => $file['assignment_id'], ':person' => $scope->personId],
        )->queryColumn();
        foreach ($children as $studentId) {
            try {
                $parent = $this->access->parentScope($scope->identity, $scope->organizationId, (string) $studentId);
                $this->parents->homeworkMaterialForDownload($parent, (string) $file['id']);
                return true;
            } catch (EducationError $error) {
                if ($error->status >= 500) {
                    throw new MediaError(503, 'media_access_unavailable');
                }
            }
        }
        return false;
    }
}
