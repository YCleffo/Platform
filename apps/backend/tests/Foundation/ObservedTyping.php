<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Education\Application\EducationService;
use App\Education\Application\Scope;

trait ObservedTyping
{
    protected function observeTypingStart(EducationService $service, Scope $scope, string $id, string $text, int $seconds): void
    {
        $service->write('student_save_attempt_state', $scope, [
            'version' => 0, 'state' => ['typedText' => mb_substr($text, 0, 1)],
        ], $id);
        $this->db->createCommand(
            'UPDATE activity.attempts SET typing_started_at=now()-make_interval(secs => :duration) WHERE id=CAST(:id AS uuid)',
            [':id' => $id, ':duration' => $seconds],
        )->execute();
    }
}
