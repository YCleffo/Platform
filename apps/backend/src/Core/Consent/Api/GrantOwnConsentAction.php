<?php

declare(strict_types=1);

namespace App\Core\Consent\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Client\Domain\ClientContext;
use App\Core\Consent\Application\ConsentService;
use App\Core\Consent\Application\ConsentReviewMismatchException;
use App\Core\Consent\Application\UnknownConsentException;
use DomainException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class GrantOwnConsentAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        ConsentService $consents,
        ResponseFactory $responses,
    ): ResponseInterface {
        $input = $request->getParsedBody();
        $reviewedVersion = null;
        $reviewedHash = null;
        $representation = $route->getArgument('representationId');
        if ($representation !== null && !\App\Core\Privacy\Api\PrivacyRequestInput::uuid($representation)) {
            return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
        }
        if ($route->getArgument('review') === 'required' || ($input !== null && $input !== [])) {
            if (!is_array($input) || count($input) !== 2) {
                return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
            }
            $version = $input['document_version'] ?? null;
            $hash = $input['document_sha256'] ?? null;
            if (!is_string($version) || $version === '' || !is_string($hash)
                || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
            }
            $reviewedVersion = $version;
            $reviewedHash = $hash;
        }
        $context = ClientContext::fromRequest($request);
        try {
            $accountId = AuthenticatedIdentity::fromRequest($request)->accountId;
            $code = (string) $route->getArgument('code');
            $locale = $context->locale->locale->tag;
            $result = $representation === null
                ? $consents->grant($accountId, $code, $locale, $context->requestId, $reviewedVersion, $reviewedHash)
                : $consents->grantForSubject(
                    $accountId,
                    $consents->representedSubject($accountId, $representation),
                    $code,
                    $locale,
                    $context->requestId,
                    $representation,
                    $reviewedVersion,
                    $reviewedHash,
                );
        } catch (ConsentReviewMismatchException) {
            return $responses->error(ApiMessage::HTTP_CONFLICT, httpCode: Status::CONFLICT);
        } catch (UnknownConsentException) {
            return $responses->error(ApiMessage::HTTP_NOT_FOUND, httpCode: Status::NOT_FOUND);
        } catch (DomainException) {
            return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
        }
        return $responses->success($result);
    }
}
