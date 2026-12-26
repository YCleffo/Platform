<?php

declare(strict_types=1);

namespace App\Chat\Application\Calls;

/** The provider response may contain credentials, so only a stable application error crosses this boundary. */
final class MediaUnavailable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('call_media_unavailable');
    }
}
