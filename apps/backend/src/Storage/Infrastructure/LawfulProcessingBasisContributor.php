<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure;

use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\SubjectLifecycle;
use App\Core\Privacy\Application\SubjectLifecycleBasis;

final readonly class LawfulProcessingBasisContributor extends SubjectLifecycleBasis
{
    public function __construct(SubjectLifecycle $subjects, ProcessingPurposeRegistry $purposes)
    {
        parent::__construct($subjects, $purposes, 'storage.space', 'storage');
    }
}
