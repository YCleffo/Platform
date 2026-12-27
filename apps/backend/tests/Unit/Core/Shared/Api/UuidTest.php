<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Shared\Api;

use App\Api\Shared\Uuid;
use App\Chat\Application\DefaultChatContextPolicy;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Infrastructure\PostgresAuthRepository;
use App\Core\Client\Application\RequestIdFactory;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationAccessPolicy;
use App\Core\Organization\Application\OrganizationContext;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Privacy\Api\PrivacyRequestInput;
use App\Core\Rbac\Application\PermissionRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Rbac\Application\RoleRepository;
use App\DeviceManagement\Application\DeviceStore;
use App\Notifications\Application\BillingNotificationBinding;
use App\Notifications\Application\BillingNotificationEvent;
use App\PlatformRuntime\EntitlementDocumentV1;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Storage\Application\Mutation;
use App\Storage\Application\StorageError;
use App\Storage\Application\StorageFileAdapter;
use App\Storage\Application\StorageScope;
use App\Storage\Application\StorageService;
use App\Storage\Application\StorageStore;
use App\Workspace\Domain\WorkspaceAccess;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final class UuidTest extends TestCase
{
    private const string SHAPE = 'ABCDEF01-1111-0000-CCCC-1234567890AB';

    public function testBillingNormalizesEventIdsButRequiresCanonicalLowercaseBindings(): void
    {
        $feed = static fn(mixed $id) => BillingNotificationEvent::tryFromFeed([
            'cursor' => '3', 'event_type' => 'invoice.created', 'event_id' => $id,
            'occurred_at' => '2026-01-01T00:00:00Z', 'data' => [],
        ]);
        self::assertSame(strtolower(self::SHAPE), $feed(self::SHAPE)?->eventId);
        self::assertSame(strtolower(self::SHAPE), $feed(strtolower(self::SHAPE))?->eventId);
        self::assertTrue(BillingNotificationBinding::isUuid(strtolower(self::SHAPE)));
        self::assertFalse(BillingNotificationBinding::isUuid(self::SHAPE));
        foreach ([null, 0, '', 'invalid', self::SHAPE . "\n", strtolower(self::SHAPE) . "\n"] as $bad) {
            self::assertNull($feed($bad));
            self::assertFalse(BillingNotificationBinding::isUuid($bad));
        }
    }

    public function testWorkspaceSubjectsRequireLowercaseButNotAnRfcVersion(): void
    {
        self::assertTrue(Uuid::isAnyLowercase(strtolower(self::SHAPE)));
        self::assertFalse(Uuid::isAnyLowercase(self::SHAPE));
        self::assertFalse(Uuid::isAnyLowercase(strtolower(self::SHAPE) . "\n"));
    }

    public function testRequestIdsRequireRfcVersionAndVariantAndOtherwiseGenerateV4(): void
    {
        $factory = new RequestIdFactory();
        foreach ([null, '', self::SHAPE, "abcdef01-1111-4444-8888-1234567890ab\n"] as $invalid) {
            self::assertTrue(Uuid::isCanonicalV4($factory->create($invalid)));
        }
        foreach (range(1, 8) as $version) {
            $id = "ABCDEF01-1111-{$version}000-ABCD-1234567890AB";
            self::assertSame(strtolower($id), $factory->create($id));
        }
    }

    public function testStorageAndAuthAcceptOneLineTerminatorButRejectMalformedIdentifiers(): void
    {
        $id = self::SHAPE . "\n";
        $scope = new StorageScope('org', 'account', 'person', 'en', 'UTC', 'student');
        $store = $this->createMock(StorageStore::class);
        $store->expects(self::once())->method('fileById')->with($scope, $id)->willReturn(['id' => $id]);
        $service = new StorageService(
            $store,
            $this->createStub(StorageFileAdapter::class),
            $this->createStub(Mutation::class),
            $this->createStub(DeviceStore::class),
        );
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::once())->method('createCommand')->willThrowException(new \LogicException('query'));
        $auth = new PostgresAuthRepository($db);
        foreach ([$id . "\n", self::SHAPE . 'x', 'invalid'] as $invalid) {
            self::assertNull($auth->findById($invalid));
            try {
                $service->read('file_details', $scope, [], $invalid);
                self::fail('Malformed file ID accepted.');
            } catch (StorageError $e) {
                self::assertSame('invalid_input', $e->reason);
            }
        }
        self::assertSame(['id' => $id], $service->read('file_details', $scope, [], $id));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('query');
        $auth->findById($id);
    }

    public function testChatAndRuntimeAcceptUnversionedShapeButRejectLineTerminators(): void
    {
        $identity = new AuthenticatedIdentity('actor', 'person', 'session', [], [], null, null);
        $orgs = $this->createStub(OrganizationRepository::class);
        $orgs->method('grantedMembers')->willReturn(['person' => ['accountIds' => ['actor']]]);
        $chat = new DefaultChatContextPolicy($orgs);
        self::assertTrue($chat->canCreateRoomWith($identity, 'org', 'direct', [self::SHAPE]));
        self::assertFalse($chat->canCreateRoomWith($identity, 'org', 'direct', [self::SHAPE . "\n"]));
        $document = static fn(string $id): string => json_encode([
            'documentVersion' => 1, 'sequence' => 1, 'installationId' => $id,
            'issuedAt' => '2026-01-01T00:00:00Z', 'validFrom' => '2026-01-01T00:00:00Z',
            'validUntil' => null, 'deploymentStatus' => 'active', 'features' => new \stdClass(),
        ], JSON_THROW_ON_ERROR);
        self::assertSame(self::SHAPE, EntitlementDocumentV1::parse($document(self::SHAPE))->installationId);
        $this->expectException(\DomainException::class);
        EntitlementDocumentV1::parse($document(self::SHAPE . "\n"));
    }

    public function testRealtimeAndWorkspaceNormalizeBeforeAuthorizationAndRejectInvalidFields(): void
    {
        $id = strtolower(self::SHAPE);
        $identity = new AuthenticatedIdentity('actor', 'person', 'session', [], [], null, null);
        $db = $this->createStub(ConnectionInterface::class);
        $channels = $this->createMock(RealtimeChannelAuthorizerInterface::class);
        $channels->expects(self::once())->method('canSubscribe')->with('actor', 'person', $id, 'org:' . $id)->willReturn(true);
        $realtime = new RealtimeService($db, $this->createStub(ClientInterface::class), $channels);
        $organizations = $this->createMock(OrganizationRepository::class);
        $organizations->expects(self::once())->method('activeMember')->with('person', $id)->willReturn(true);
        $grants = $this->createStub(PermissionRepository::class);
        $grants->method('accountHasPermission')->willReturn(true);
        $permissions = new PermissionService($this->createStub(RoleRepository::class), $grants);
        $workspace = new WorkspaceAccess(
            $db,
            $organizations,
            new OrganizationAccessPolicy(new OrganizationContext($organizations), $organizations, $permissions),
            $permissions,
            $this->createStub(ModuleRepository::class),
        );

        self::assertSame($id, $realtime->assertOrganizationAccess($identity, self::SHAPE));
        self::assertSame('person', $workspace->assertAccess($identity, self::SHAPE));
        $this->assertInvalidUuid('organizationId', static fn() => $workspace->assertAccess($identity, self::SHAPE . "\n"));
        $this->assertInvalidUuid('roomId', static fn() => $realtime->setTyping('actor', 'person', self::SHAPE, ' ' . self::SHAPE, true));
        $this->assertInvalidUuid('personId', static fn() => $realtime->setPresence(self::SHAPE, self::SHAPE . ' ', true));
    }

    public function testUuidAssertionRejectsWhitespaceWithoutChangingFieldNames(): void
    {
        foreach (['', ' ' . self::SHAPE, self::SHAPE . "\n", self::SHAPE . "\r\n", self::SHAPE . "\0"] as $invalid) {
            $this->assertInvalidUuid('id', static fn() => Uuid::assertAny($invalid));
            $this->assertInvalidUuid('memberPersonId', static fn() => Uuid::assertAny($invalid, 'memberPersonId'));
        }
    }

    public function testRealtimeUuidEntryPointPreservesThePublicContract(): void
    {
        self::assertSame(strtolower(self::SHAPE), RealtimeService::assertUuid(self::SHAPE));
        $this->assertInvalidUuid('id', static fn() => RealtimeService::assertUuid(''));
        $this->assertInvalidUuid('roomId', static fn() => RealtimeService::assertUuid(self::SHAPE . "\n", 'roomId'));
    }

    private function assertInvalidUuid(string $field, callable $check): void
    {
        try {
            $check();
            self::fail('Malformed UUID accepted.');
        } catch (HttpError $error) {
            self::assertSame(422, $error->status);
            self::assertSame('invalid_uuid', $error->reason);
            self::assertSame('Invalid ' . $field, $error->getMessage());
            self::assertNull($error->meta);
        }
    }

    public function testUnversionedShapeIsDistinctFromRfcValidation(): void
    {
        foreach ([
            '00000000-0000-0000-0000-000000000000' => true,
            'ABCDEF01-1111-FFFF-CCCC-1234567890AB' => true,
            "abcdef01-1111-4444-8888-1234567890ab\n" => false,
            'abcdef01-1111-4444-8888-1234567890ag' => false,
            'abcdef011111444488881234567890ab' => false,
        ] as $value => $valid) {
            self::assertSame($valid, Uuid::isAny($value));
            self::assertSame($valid, PrivacyRequestInput::uuid($value));
            try {
                self::assertSame(strtolower($value), Uuid::assertAny($value));
                self::assertTrue($valid);
            } catch (HttpError $error) {
                self::assertFalse($valid);
                self::assertSame(422, $error->status);
                self::assertSame('invalid_uuid', $error->reason);
            }
            self::assertFalse(Uuid::isValid($value));
        }
        self::assertTrue(Uuid::isCanonicalV4('abcdef01-1111-4444-8888-1234567890ab'));
    }
}
