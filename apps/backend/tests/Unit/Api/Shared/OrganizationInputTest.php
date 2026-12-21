<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Shared;

use App\Api\Shared\OrganizationInput;
use App\Shared\Application\HttpError;
use HttpSoft\Message\ServerRequest;
use PHPUnit\Framework\TestCase;

final class OrganizationInputTest extends TestCase
{
    private const ORG = 'aa111111-1111-4111-8111-111111111111';
    private const OTHER = 'bb222222-2222-4222-8222-222222222222';

    public function testTheSameOrganizationCanBeRepeatedAcrossTransports(): void
    {
        $request = (new ServerRequest(queryParams: ['organizationId' => self::ORG]))
            ->withParsedBody(['organizationId' => strtoupper(self::ORG)])
            ->withHeader('X-Education-Organization', self::ORG)
            ->withHeader('X-Platform-Organization', [self::ORG, self::ORG]);
        foreach (OrganizationInput::cases() as $input) {
            self::assertSame(self::ORG, $input->resolve($request));
        }
        self::assertSame(self::ORG, OrganizationInput::Request->resolve($request, org: self::ORG, ticket: self::ORG));
    }

    public function testMissingHeaderDoesNotExpandAccessOrChangeGlobalPreferences(): void
    {
        $empty = new ServerRequest();
        self::assertSame('', OrganizationInput::Request->resolve($empty, required: false));
        $body = $empty->withParsedBody(['organizationId' => self::ORG]);
        $query = $empty->withQueryParams(['organizationId' => self::ORG]);
        $legacy = $empty->withHeader('X-Education-Organization', self::ORG);
        foreach ([$body, $query, $legacy] as $request) {
            self::assertSame(self::ORG, OrganizationInput::Request->resolve($request));
            $this->assertError(OrganizationInput::PlatformHeader, $request, 'missing_organization_header');
        }
        self::assertSame('', OrganizationInput::Header->resolve($body, required: false));
        self::assertSame(self::ORG, OrganizationInput::Header->resolve($legacy));
        self::assertSame(self::ORG, OrganizationInput::Header->resolve($empty->withHeader('X-Platform-Organization', self::ORG)));
        self::assertSame(self::ORG, OrganizationInput::Request->resolve($empty, ticket: self::ORG));
        self::assertSame(self::ORG, OrganizationInput::Request->resolve($empty, org: self::ORG));
    }

    public function testConflictingOrNonScalarOrganizationsAreRejected(): void
    {
        $request = (new ServerRequest())->withHeader('X-Platform-Organization', self::ORG);
        foreach (OrganizationInput::cases() as $input) {
            foreach ([
                $request->withAddedHeader('X-Platform-Organization', self::OTHER),
                $request->withHeader('X-Education-Organization', self::OTHER),
                $request->withParsedBody(['organizationId' => self::OTHER]),
                $request->withQueryParams(['organizationId' => self::OTHER]),
            ] as $conflict) {
                $this->assertError($input, $conflict, 'conflicting_organization_context');
            }
            $this->assertError($input, $request->withQueryParams(['organizationId' => [self::ORG]]), 'invalid_organization_context');
        }
        $this->assertError(
            OrganizationInput::Request,
            (new ServerRequest(queryParams: ['organizationId' => self::ORG]))->withParsedBody(['organizationId' => self::OTHER]),
            'conflicting_organization_context',
        );
        $this->expectException(HttpError::class);
        $this->expectExceptionMessage('conflicting_organization_context');
        OrganizationInput::Request->resolve($request, ticket: self::OTHER);
    }

    private function assertError(OrganizationInput $input, ServerRequest $request, string $reason): void
    {
        try {
            $input->resolve($request);
            self::fail('The requested organization must be rejected.');
        } catch (HttpError $error) {
            self::assertSame(400, $error->status);
            self::assertSame($reason, $error->reason);
        }
    }
}
