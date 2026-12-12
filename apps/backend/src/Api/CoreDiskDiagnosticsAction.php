<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Http\Status;

final readonly class CoreDiskDiagnosticsAction
{
    public function __invoke(
        ServerRequestInterface $request,
        ResponseFactory $responses,
        Aliases $aliases,
    ): ResponseInterface {
        if (!AuthenticatedIdentity::fromRequest($request)->hasRole('core.superadmin')) {
            return $responses->error(ApiMessage::AUTH_PERMISSION_DENIED, httpCode: Status::FORBIDDEN);
        }

        $path = $aliases->get('@runtime');
        // The path comes from Core configuration. A mount may become inaccessible during the read.
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if ($free === false || $total === false || $free < 0 || $total <= 0 || $free > $total
            || $total >= PHP_INT_MAX) {
            return $responses->error(ApiMessage::HTTP_SERVICE_UNAVAILABLE, httpCode: Status::SERVICE_UNAVAILABLE);
        }

        return $responses->success(['freeBytes' => (int) $free, 'totalBytes' => (int) $total]);
    }
}
