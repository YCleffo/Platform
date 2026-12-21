<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use DomainException;

final class ExternalSessionUnavailableException extends DomainException {}
