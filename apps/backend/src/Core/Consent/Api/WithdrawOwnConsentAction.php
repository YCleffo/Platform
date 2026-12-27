<?php

declare(strict_types=1);

namespace App\Core\Consent\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Consent\Application\ConsentService;
use DomainException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class WithdrawOwnConsentAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        ConsentService $consents,
        ResponseFactory $responses,
    ): ResponseInterface {
        try {
            $accountId = AuthenticatedIdentity::fromRequest($request)->accountId;
            $code = (string) $route->getArgument('code');
            $representation = $route->getArgument('representationId');
            if ($representation !== null && (!\App\Core\Privacy\Api\PrivacyRequestInput::uuid($representation)
                || ($request->getParsedBody() ?? []) !== [])) {
                return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
            }
            $withdrawn = $representation === null
                ? $consents->withdraw($accountId, $code)
                : $consents->withdrawForSubject(
                    $accountId,
                    $consents->representedSubject(
                        $accountId,
                        $representation,
                        \App\Core\Privacy\Api\PrivacyRequestInput::childConsent($request->getQueryParams()),
                    ),
                    $code,
                    $representation,
                );
        } catch (DomainException) {
            return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
        }
        return $withdrawn ? $responses->success() : $responses->notFound();
    }
}
