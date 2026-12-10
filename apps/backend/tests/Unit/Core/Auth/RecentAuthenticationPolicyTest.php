<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Auth;

use App\Core\Account\Application\AccountSecurityRepository;
use App\Core\Account\Application\AccountSecurityState;
use App\Core\Audit\Application\AuditEventDefinitionRegistry;
use App\Core\Audit\Application\AuditEventReceipt;
use App\Core\Audit\Application\AuditPayloadPolicy;
use App\Core\Audit\Application\AuditService;
use App\Core\Audit\Application\AuditWriter;
use App\Core\Audit\Application\WriteAuditEventCommand;
use App\Core\Auth\Application\AuthChallenge;
use App\Core\Auth\Application\AuthChallengeRepository;
use App\Core\Auth\Application\AuthRateLimitPolicy;
use App\Core\Auth\Application\AuthRuntimePolicy;
use App\Core\Auth\Application\AuthSession;
use App\Core\Auth\Application\ConfirmSecurityPassword;
use App\Core\Auth\Application\OpaqueTokenService;
use App\Core\Auth\Application\PasswordChangeRejectedException;
use App\Core\Auth\Application\PasswordCredential;
use App\Core\Auth\Application\PasswordCredentialRepository;
use App\Core\Auth\Application\PasswordHasherInterface;
use App\Core\Auth\Application\RecentAuthenticationPolicy;
use App\Core\Auth\Application\RecentAuthenticationRequiredException;
use App\Core\Auth\Application\SessionRepository;
use App\Core\Client\Domain\ClientContext;
use App\Core\Client\Domain\ClientHints;
use App\Core\Client\Domain\DeviceInfo;
use App\Core\Geo\Domain\GeoLocation;
use App\Core\Internationalization\Application\LocaleContext;
use App\Core\Internationalization\Domain\Locale;
use App\Core\Security\Application\IdentifierDigestService;
use App\Core\Security\Application\RateLimiterInterface;
use App\Core\Security\Application\SecurityAction;
use App\Core\Security\Application\SecurityAuditService;
use App\Core\Time\Application\ClockInterface;
use App\Core\Time\Application\ResolvedTimeZone;
use App\Core\Time\Domain\TimeZone;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;

final class RecentAuthenticationPolicyTest extends TestCase
{
    public function testPasswordProofIsScopedAndDoesNotSatisfyStandaloneRecentMfa(): void
    {
        $session = $this->session();
        $sessions = $this->createMock(SessionRepository::class);
        $sessions->method('findForAccount')->with($session->id, $session->accountId)->willReturn($session);
        $challenges = $this->createMock(AuthChallengeRepository::class);
        $challenges->expects(self::exactly(2))->method('findActiveForTarget')->with(
            RecentAuthenticationPolicy::PASSWORD_CONFIRMATION,
            $session->accountId,
            'session:stamp',
        )->willReturn($this->proof('2026-12-10T12:09:00Z'));
        $policy = $this->policy($sessions, $challenges);
        self::assertSame($session, $policy->require($session->accountId, $session->id));
        self::assertSame($session, $policy->requireForTotpMutation($session->accountId, $session->id));

        $this->expectException(RecentAuthenticationRequiredException::class);
        $policy->require($session->accountId, $session->id, true);
    }

    public function testExpiredPasswordProofCannotUnlockAnAgedSession(): void
    {
        $session = $this->session();
        $sessions = $this->createMock(SessionRepository::class);
        $sessions->method('findForAccount')->willReturn($session);
        $challenges = $this->createMock(AuthChallengeRepository::class);
        $challenges->method('findActiveForTarget')->willReturn($this->proof('2026-12-10T12:00:00Z'));
        $policy = $this->policy($sessions, $challenges);
        self::assertSame(null, $policy->passwordConfirmationExpiresAt($session));

        $this->expectException(RecentAuthenticationRequiredException::class);
        $policy->require($session->accountId, $session->id);
    }

    public function testIncorrectPasswordNeverStoresProof(): void
    {
        $session = $this->session();
        $sessions = $this->createMock(SessionRepository::class);
        $sessions->method('findForAccount')->with($session->id, $session->accountId)->willReturn($session);
        $challenges = $this->createMock(AuthChallengeRepository::class);
        $challenges->expects(self::never())->method('storeChallenge');
        $accounts = $this->createMock(AccountSecurityRepository::class);
        $accounts->method('findSecurityState')->willReturn(new AccountSecurityState(
            'account',
            'person',
            'human',
            'active',
            'stamp',
            null,
            null,
            null,
            null,
            null,
            'active',
            null,
        ));
        $credentials = $this->createMock(PasswordCredentialRepository::class);
        $credentials->method('findByAccountId')->willReturn(new PasswordCredential(
            'credential',
            'account',
            'fixture-hash',
            'argon2id',
            false,
            $session->createdAt,
            $session->createdAt,
            $session->createdAt,
        ));
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects(self::once())->method('verify')->with('incorrect-fixture', 'fixture-hash')->willReturn(false);
        $limits = $this->createMock(RateLimiterInterface::class);
        $limits->expects(self::exactly(2))->method('consume')->willReturn(true);
        $writer = $this->createMock(AuditWriter::class);
        $writer->expects(self::once())->method('write')->with(self::callback(
            static fn(WriteAuditEventCommand $event): bool => !$event->success
                && $event->action === SecurityAction::PASSWORD_CONFIRMATION_FAILED
                && $event->metadata === [],
        ))->willReturn(new AuditEventReceipt(1, 'event', $session->createdAt));
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::never())->method('transaction');
        $confirmation = new ConfirmSecurityPassword(
            $this->policy($sessions, $challenges),
            new AuthRuntimePolicy(300, 1800, 3600, 300, 300, 300, 300, 600),
            new AuthRateLimitPolicy(...array_fill(0, 22, 10)),
            $challenges,
            $credentials,
            $hasher,
            $accounts,
            $limits,
            new IdentifierDigestService(null),
            new OpaqueTokenService(),
            $this->clock(),
            new SecurityAuditService(new AuditService($writer, new AuditPayloadPolicy(new AuditEventDefinitionRegistry()))),
            $db,
        );
        $context = new ClientContext(
            '192.0.2.1',
            null,
            null,
            new LocaleContext(new Locale('en-US'), 'test'),
            null,
            new ResolvedTimeZone(new TimeZone('UTC'), ResolvedTimeZone::DEFAULT),
            new ClientHints(null, null, false),
            new DeviceInfo(null, null, null, null, 'desktop', null, 'web', null),
            null,
            null,
            new GeoLocation(null, null, null, null, null),
            'test-request',
        );

        $this->expectException(PasswordChangeRejectedException::class);
        $confirmation->confirm($session->accountId, $session->id, 'incorrect-fixture', $context);
    }

    private function policy(SessionRepository $sessions, AuthChallengeRepository $challenges): RecentAuthenticationPolicy
    {
        return new RecentAuthenticationPolicy(
            $sessions,
            new AuthRuntimePolicy(300, 1800, 3600, 300, 300, 300, 300, 600),
            $this->clock(),
            $challenges,
        );
    }

    private function clock(): ClockInterface
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-12-10T12:00:00Z'));
        return $clock;
    }

    private function proof(string $expiresAt): AuthChallenge
    {
        return new AuthChallenge(
            'test-challenge',
            'account',
            RecentAuthenticationPolicy::PASSWORD_CONFIRMATION,
            'test-digest',
            'session:stamp',
            [],
            0,
            1,
            '2026-12-10T11:55:00Z',
            $expiresAt,
            null,
            null,
        );
    }

    private function session(): AuthSession
    {
        return new AuthSession(
            id: 'session',
            accountId: 'account',
            sessionTokenHashHex: 'test-digest',
            refreshTokenHashHex: null,
            securityStamp: 'stamp',
            authenticationMethod: 'password+totp',
            mfaVerifiedAt: '2026-12-10T11:00:00Z',
            clientType: 'web',
            deviceName: null,
            ipAddress: null,
            userAgent: null,
            browserName: null,
            browserVersion: null,
            osName: null,
            osVersion: null,
            deviceType: null,
            deviceModel: null,
            clientLocale: null,
            clientTimezone: null,
            clientInstanceId: null,
            deviceFingerprintHashHex: null,
            geoCountryCode: null,
            geoRegion: null,
            geoCity: null,
            geoTimezone: null,
            createdAt: '2026-12-10T11:00:00Z',
            lastSeenAt: '2026-12-10T11:59:00Z',
            accessExpiresAt: '2026-12-10T12:05:00Z',
            expiresAt: '2026-12-10T12:30:00Z',
            revokedAt: null,
            revokeReason: null,
        );
    }
}
