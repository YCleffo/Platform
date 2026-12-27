<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

/** The restored snapshot does not hold this resource for the subject: it appeared only after the backup. */
final class RestoredResourceAbsent extends \DomainException {}
