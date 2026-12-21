<?php

declare(strict_types=1);

namespace App\Api\Shared;

use App\Shared\Application\HttpError;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The endpoint selects which sources may supply its organization. All explicit
 * values must agree, including values in sources that cannot grant a scope.
 */
enum OrganizationInput
{
    case Request;
    case Header;
    case PlatformHeader;

    public function resolve(ServerRequestInterface $request, bool $required = true, mixed ...$additionalIds): string
    {
        $body = $request->getParsedBody();
        $platform = $request->getHeaderLine('X-Platform-Organization');
        $education = $request->getHeaderLine('X-Education-Organization');
        $values = [
            ...explode(',', $platform),
            ...explode(',', $education),
            is_array($body) ? ($body['organizationId'] ?? null) : null,
            $request->getQueryParams()['organizationId'] ?? null,
            ...$additionalIds,
        ];

        $organization = '';
        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }
            if (!is_string($value)) {
                throw new HttpError(400, 'invalid_organization_context');
            }
            $id = strtolower(trim($value));
            if ($id === '') {
                continue;
            }
            if ($organization !== '' && $organization !== $id) {
                throw new HttpError(400, 'conflicting_organization_context');
            }
            $organization = $id;
        }

        if ($this !== self::Request && trim($platform, " \t,") === ''
            && ($this === self::PlatformHeader || trim($education, " \t,") === '')) {
            $organization = '';
        }
        if ($required && $organization === '') {
            throw new HttpError(400, 'missing_organization_header');
        }
        return $organization;
    }
}
