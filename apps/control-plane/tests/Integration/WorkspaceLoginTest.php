<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Catalog\Authorization\CatalogOperator;
use ControlPlane\Identity\Application\AuthFailure;
use ControlPlane\Identity\Application\OperatorAccess;
use ControlPlane\Identity\Application\WorkspaceLogin;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Privacy\ControlPrivacyOperator;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final class WorkspaceLoginTest extends DatabaseTestCase
{
    private WorkspaceLogin $workspace;
    private ControlUserPrincipal $principal;
    private string $access;
    private string $tab;

    protected function setUp(): void
    {
        parent::setUp();
        $tokens = new TokenCodec('test-only-control-token-secret-at-least-32-chars');
        $this->workspace = new WorkspaceLogin($this->connection, $tokens, new DatabaseRateLimiter($this->connection, $tokens));
        $this->tab = Uuid::v4()->toRfc4122();
        $auth = $this->authService();
        $email = 'workspace-' . $this->uuid() . '@example.test';
        $password = 'correct horse battery staple';
        $registered = $auth->register($email, $password, '127.0.0.1', $this->uuid());
        $auth->verifyEmail($registered['verification_token'], $password, $this->uuid());
        $session = $this->authSecurityService()->login($email, $password, '127.0.0.1', 'Workspace test', $this->uuid(), true);
        $this->access = $session['access_token'];
        $this->principal = $auth->authenticateAccessToken($this->access, true);
    }

    public function testProofIsBoundToOneTabAndCannotOutliveSignOut(): void
    {
        $code = $this->workspace->issue($this->principal, $this->tab);
        self::assertNull($this->workspace->redeem(Uuid::v4()->toRfc4122(), $code));
        self::assertNull($this->workspace->redeem($this->tab, $this->access));
        $proof = $this->workspace->redeem($this->tab, $code);
        self::assertNotNull($proof);
        self::assertSame($this->principal->id(), $proof['subject']);
        self::assertNull($this->workspace->redeem($this->tab, $code));
        self::assertNull($this->workspace->activeSubject($this->principal->sessionId()));
        self::assertNull($this->workspace->activeSubject($proof['reference'] . 'x'));
        self::assertSame($proof['subject'], $this->workspace->activeSubject($proof['reference']));
        $pending = $this->workspace->issue($this->principal, $this->tab);
        $this->authService()->logout($this->access, $this->uuid(), true);
        self::assertNull($this->workspace->redeem($this->tab, $pending));
        self::assertNull($this->workspace->activeSubject($proof['reference']));
        $this->expectException(AuthFailure::class);
        $this->workspace->issue($this->principal, $this->tab);
    }

    public function testNativeProofIsBoundToOneUserRequestAndTransport(): void
    {
        $subject = $this->principal->id();
        $proof = $this->workspace->issue($this->principal, $this->tab, native: true);
        $cookie = $this->workspace->issue($this->principal, $this->tab);
        self::assertNull($this->workspace->redeem($this->tab, $proof));
        self::assertNull($this->workspace->redeem($this->tab, $cookie, $subject));
        self::assertNull($this->workspace->redeem(Uuid::v4()->toRfc4122(), $proof, $subject));
        self::assertNull($this->workspace->redeem($this->tab, $proof, $this->uuid()));
        $native = $this->workspace->redeem($this->tab, $proof, $subject);
        $browser = $this->workspace->redeem($this->tab, $cookie);
        self::assertNotNull($native);
        self::assertNotNull($browser);
        self::assertSame($subject, $native['subject']);
        self::assertSame($subject, $this->workspace->activeSubject($native['reference']));
        self::assertNotSame($browser['reference'], $native['reference']);
        self::assertNull($this->workspace->activeSubject('w2.' . substr($browser['reference'], 3)));
        self::assertNull($this->workspace->redeem($this->tab, $proof, $subject));
        $this->authService()->logout($this->access, $this->uuid(), true);
        self::assertNull($this->workspace->activeSubject($native['reference']));
        self::assertNull($this->workspace->activeSubject($browser['reference']));
    }

    public function testAccessRotationDoesNotDisconnectNativeClientsAndRefreshReuseRevokesTheirWorkspace(): void
    {
        $email = 'native-' . $this->uuid() . '@example.test';
        $auth = $this->authService();
        $password = 'correct horse battery staple';
        $registration = $auth->register($email, $password, '192.0.2.77', $this->uuid());
        $auth->verifyEmail($registration['verification_token'], $password, $this->uuid());
        $session = $this->authSecurityService()->login($email, $password, '192.0.2.77', 'Test', $this->uuid());
        self::assertArrayHasKey('access_token', $session);
        self::assertArrayHasKey('refresh_token', $session);
        $user = $auth->authenticateAccessToken($session['access_token']);
        $proof = $this->workspace->issue($user, $this->tab, native: true);
        $binding = $this->workspace->redeem($this->tab, $proof, $user->id());
        self::assertNotNull($binding);
        $pending = $this->workspace->issue($user, $this->tab, native: true);
        $this->connection->executeStatement(
            "UPDATE commercial.control_sessions SET issued_at = now() - interval '1 minute', access_expires_at = now() - interval '1 second' WHERE id = ?",
            [$user->sessionId()],
        );
        self::assertNull($this->workspace->redeem($this->tab, $pending, $user->id()));
        self::assertSame($user->id(), $this->workspace->activeSubject($binding['reference']));
        $rotated = $auth->refresh($session['refresh_token'], '192.0.2.77', 'Test', $this->uuid());
        $renewed = $auth->authenticateAccessToken($rotated['access_token']);
        self::assertSame($user->sessionId(), $renewed->sessionId());
        self::assertSame($renewed->id(), $this->workspace->activeSubject($binding['reference']));
        try {
            $auth->refresh($session['refresh_token'], '192.0.2.77', 'Test', $this->uuid());
            self::fail('Refresh reuse must revoke the parent session.');
        } catch (AuthFailure) {
            self::assertNull($this->workspace->activeSubject($binding['reference']));
        }
    }

    public function testNativeLoginDoesNotExtendAbsoluteSessionLifetime(): void
    {
        $code = $this->workspace->issue($this->principal, $this->tab, native: true);
        $binding = $this->workspace->redeem($this->tab, $code, $this->principal->id());
        self::assertNotNull($binding);
        $this->connection->executeStatement(
            "UPDATE commercial.control_sessions SET issued_at = now() - interval '3 minutes', access_expires_at = now() - interval '2 minutes', expires_at = now() - interval '1 minute' WHERE id = ?",
            [$this->principal->sessionId()],
        );
        self::assertNull($this->workspace->activeSubject($binding['reference']));
    }

    public function testOperatorAccessIsScopedAndSharesTheOriginalSessionAndAuthenticationTime(): void
    {
        $auth = $this->authService();
        $access = new OperatorAccess($this->connection, new ControlPrivacyOperator($this->connection), new CatalogOperator($this->connection));
        try {
            $auth->issueOperatorAccess($this->principal, $access);
            self::fail('Customer sign-in alone must not grant operator access.');
        } catch (AccessDeniedException) {
            self::assertNotContains(true, $access->permissions($this->principal->id()));
        }
        $this->connection->executeStatement(
            'INSERT INTO commercial.catalog_operators (control_user_id, authorization_reference) VALUES (?, ?)',
            [$this->principal->id(), 'urn:test:verified-operator'],
        );
        $token = $auth->issueOperatorAccess($this->principal, $access);
        $actor = $auth->authenticateAccessToken($token, operatorEndpoint: true);
        self::assertSame($this->principal->id(), $actor->id());
        self::assertSame($this->principal->sessionId(), $actor->sessionId());
        self::assertEquals($this->principal->primaryAuthenticatedAt(), $actor->primaryAuthenticatedAt());
        self::assertEquals($this->principal->mfaAuthenticatedAt(), $actor->mfaAuthenticatedAt());
        foreach ([[$token, false, false], [$token, true, true], [$token . '0', false, true], [$this->access, false, true]] as [$credential, $browser, $operator]) {
            try {
                $auth->authenticateAccessToken($credential, $browser, $operator);
                self::fail('Invalid operator credential or scope.');
            } catch (AuthFailure) {
                self::assertNull($this->workspace->activeSubject($credential));
            }
        }
        $this->connection->executeStatement('UPDATE commercial.catalog_operators SET revoked_at = now() WHERE control_user_id = ?', [$actor->id()]);
        self::assertNotContains(true, $access->permissions($actor->id()));
        try {
            $auth->issueOperatorAccess($this->principal, $access);
            self::fail('Operator access must follow current permissions.');
        } catch (AccessDeniedException) {
            $auth->logout($this->access, $this->uuid(), true);
        }
        $this->expectException(AuthFailure::class);
        $auth->authenticateAccessToken($token, operatorEndpoint: true);
    }

    public function testArchivalDisablesTheWorkspaceAndAllOperatorAssignmentsTogether(): void
    {
        $id = $this->principal->id();
        foreach (['catalog_operators', 'financial_operators', 'privacy_operators'] as $table) {
            $this->connection->executeStatement(
                "INSERT INTO commercial.{$table} (control_user_id, authorization_reference) VALUES (?, ?)",
                [$id, 'urn:test:verified-operator'],
            );
        }
        $access = new OperatorAccess($this->connection, new ControlPrivacyOperator($this->connection), new CatalogOperator($this->connection));
        self::assertNotContains(false, $access->permissions($id));
        $code = $this->workspace->issue($this->principal, $this->tab);
        $workspace = $this->workspace->redeem($this->tab, $code);
        self::assertNotNull($workspace);
        $auth = $this->authService();
        $token = $auth->issueOperatorAccess($this->principal, $access);
        $this->connection->executeStatement('UPDATE commercial.control_users SET archived_at = now() WHERE id = ?', [$id]);
        self::assertNotContains(true, $access->permissions($id));
        self::assertNull($this->workspace->activeSubject($workspace['reference']));
        $this->expectException(AuthFailure::class);
        $auth->authenticateAccessToken($token, operatorEndpoint: true);
    }

    public function testExpiryAndSessionBindingAreEnforced(): void
    {
        $code = $this->workspace->issue($this->principal, $this->tab);
        $session = $this->principal->sessionId();
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement(
            'UPDATE commercial.control_auth_challenges SET control_session_id = NULL WHERE control_session_id = ?',
            [$session],
        ));
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement(
            'UPDATE commercial.control_auth_challenges SET control_session_id = ? WHERE control_session_id = ?',
            [$this->uuid(), $session],
        ));
        self::assertSame(1, $this->connection->executeStatement(
            "UPDATE commercial.control_auth_challenges SET created_at = now() - interval '65 seconds', expires_at = now() - interval '5 seconds' WHERE control_session_id = ?",
            [$session],
        ));
        self::assertNull($this->workspace->redeem($this->tab, $code));
    }
}
