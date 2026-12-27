<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Account\Invitation\Application\InvitationService;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Infrastructure\Outbox\EmailTransport;
use ControlPlane\Infrastructure\Outbox\InvitationEmailProcessor;
use ControlPlane\Infrastructure\Outbox\SecurityEmailProcessor;
use ControlPlane\Infrastructure\Outbox\VerificationEmailProcessor;

final class OutboxEmailTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Other integration tests may commit registration fixtures for race
        // checks. Defer their mail inside this test transaction only.
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET available_at = now() + interval '1 day' WHERE starts_with(event_type, 'control_user.') AND status IN ('pending','failed')");
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET locked_at = now() WHERE starts_with(event_type, 'control_user.') AND status = 'processing'");
    }

    public function testRegistrationAttemptNoticesUseSecurityPurposeWithoutAccessLinksOrTokens(): void
    {
        $email = 'Owner@example.test';
        $user = $this->user($email);
        $tokens = new TokenCodec('test-only-control-token-secret-at-least-32-chars');
        $transport = new RecordingEmailTransport();
        $processor = new SecurityEmailProcessor($this->connection, $tokens, $transport, 'https://platform.test/reset', 'platform.test');
        $queue = fn (string $locale) => $this->connection->executeStatement(
            "INSERT INTO commercial.outbox_events (event_type,aggregate_type,aggregate_id,payload)
             VALUES ('control_user.registration_attempted','control_user',?,?::jsonb)",
            [$user, json_encode(['user_id' => $user, 'locale' => $locale], JSON_THROW_ON_ERROR)],
        );
        foreach (['ru' => 'Попытка регистрации', 'en' => 'Registration attempt'] as $locale => $subject) {
            $queue($locale);
            self::assertTrue($processor->processOne());
            self::assertFalse($processor->processOne());
            $message = array_pop($transport->messages);
            self::assertIsArray($message);
            self::assertSame($email, $message['recipient']);
            self::assertSame('control_security_notification', $message['purpose']);
            self::assertSame(['contact_email', 'security_notification'], $message['categories']);
            self::assertStringContainsString($subject, $message['subject']);
            self::assertStringContainsString('lang="' . $locale . '"', $message['html']);
            self::assertStringContainsString($message['text'], $message['html']);
            foreach ([$message['text'], $message['html']] as $body) {
                self::assertStringNotContainsString($user, $body);
                self::assertStringNotContainsString($email, $body);
                self::assertDoesNotMatchRegularExpression('/https?:|href=|token=|\b[vr]1\./i', $body);
            }
        }
        $queue('en');
        $this->connection->executeStatement('UPDATE commercial.control_users SET archived_at = now() WHERE id = ?', [$user]);
        self::assertTrue($processor->processOne());
        self::assertSame([], $transport->messages);
    }

    public function testRetriedResetLinkAndPasswordChangeUseDistinctPurposesAndOnlyOneLink(): void
    {
        $email = 'security-outbox@example.test';
        $user = $this->user($email);
        $security = $this->authSecurityService();
        $security->requestPasswordReset($email, '192.0.2.1', $this->uuid());
        $tokens = new TokenCodec('test-only-control-token-secret-at-least-32-chars');
        $transport = new RecordingEmailTransport();
        $processor = new SecurityEmailProcessor($this->connection, $tokens, $transport, 'https://platform.test/reset', 'platform.test');
        $processOne = static function () use ($processor, $transport): array {
            self::assertTrue($processor->processOne());
            self::assertFalse($processor->processOne());
            return $transport->messages;
        };
        $event = function (string $type) use ($user): array {
            $row = $this->connection->fetchAssociative(
                'SELECT event_id,status,attempts,last_error,payload::text FROM commercial.outbox_events WHERE aggregate_id=? AND event_type=?',
                [$user, 'control_user.' . $type],
            );
            self::assertIsArray($row);
            return $row;
        };

        $transport->fail = true;
        self::assertSame([], $processOne());
        $failed = $event('password_reset_requested');
        self::assertSame('failed', $failed['status']);
        self::assertSame('security_email_failure', $failed['last_error']);
        self::assertStringNotContainsString($email, $failed['payload']);
        self::assertStringNotContainsString('r1.', $failed['payload']);

        $this->connection->executeStatement('UPDATE commercial.outbox_events SET available_at=now() WHERE event_id=?', [$failed['event_id']]);
        $transport->fail = false;
        $afterRetry = $processOne();
        self::assertCount(1, $afterRetry);
        $reset = $afterRetry[0];
        self::assertSame($email, $reset['recipient']);
        self::assertSame($failed['event_id'] . '@platform.test', $reset['message_id']);
        self::assertSame('control_password_reset', $reset['purpose']);
        self::assertSame(['contact_email', 'reset_link'], $reset['categories']);
        $delivered = $event('password_reset_requested');
        self::assertSame('published', $delivered['status']);
        self::assertSame(2, (int) $delivered['attempts']);
        self::assertNull($delivered['last_error']);
        self::assertSame('{}', $delivered['payload']);

        if (preg_match('~https://platform\.test/reset\?token=(\S+)~', $reset['text'], $matches) !== 1) {
            self::fail('The reset message must contain a usable reset link.');
        }
        $token = rawurldecode($matches[1]);
        self::assertTrue(str_contains($reset['html'], $matches[0]));
        $security->confirmPasswordReset($token, 'another correct horse battery staple', $this->uuid());
        $afterChange = $processOne();
        self::assertCount(2, $afterChange);
        $notification = $afterChange[1];
        $changed = $event('password_changed');
        self::assertSame('published', $changed['status']);
        self::assertSame('{}', $changed['payload']);
        self::assertSame($email, $notification['recipient']);
        self::assertSame($changed['event_id'] . '@platform.test', $notification['message_id']);
        self::assertSame('control_security_notification', $notification['purpose']);
        self::assertSame(['contact_email', 'security_notification'], $notification['categories']);
        self::assertFalse(str_contains($notification['text'] . $notification['html'], $token));
    }

    public function testInvitationHasItsOwnPurposeAndStableMessageIdAcrossRetries(): void
    {
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET available_at = now() + interval '1 day' WHERE event_type='commercial_account.invitation_requested' AND status IN ('pending','failed')");
        $account = $this->account('invitation-outbox');
        $owner = $this->connection->fetchOne('SELECT control_user_id FROM commercial.commercial_account_memberships WHERE commercial_account_id=?', [$account]);
        self::assertIsString($owner);
        $tokens = new TokenCodec('test-only-control-token-secret-at-least-32-chars');
        $service = new InvitationService($this->connection, new AccountAuthorization($this->connection), $tokens, new DatabaseRateLimiter($this->connection, $tokens), 604800);
        $invitation = $service->create($owner, $account, 'invitee@example.test', 'technical', 'invite-outbox', $this->uuid());
        $event = $this->connection->fetchOne("SELECT event_id FROM commercial.outbox_events WHERE event_type='commercial_account.invitation_requested' AND aggregate_id=?", [$invitation['id']]);
        self::assertIsString($event);
        $transport = new RecordingEmailTransport();
        $processor = new InvitationEmailProcessor($this->connection, $tokens, $transport, 'https://platform.test/invite', 'platform.test');
        $transport->fail = true;
        self::assertTrue($processor->processOne());
        self::assertSame('transport_failure', $this->connection->fetchOne('SELECT last_error FROM commercial.outbox_events WHERE event_id=?', [$event]));
        self::assertFalse($processor->processOne());
        $this->connection->executeStatement('UPDATE commercial.outbox_events SET available_at=now() WHERE event_id=?', [$event]);
        $transport->fail = false;
        self::assertTrue($processor->processOne());
        self::assertFalse($processor->processOne());
        self::assertCount(1, $transport->messages);
        $message = $transport->messages[0];
        self::assertSame($event . '@platform.test', $message['message_id']);
        self::assertSame('invitee@example.test', $message['recipient']);
        self::assertSame('control_account_invitation', $message['purpose']);
        self::assertSame(['contact_email', 'invitation_link', 'organization_name'], $message['categories']);
        self::assertStringContainsString($tokens->invitationToken($invitation['id'], 1), $message['text']);
        self::assertSame('{}', $this->connection->fetchOne('SELECT payload::text FROM commercial.outbox_events WHERE event_id=?', [$event]));
    }

    public function testVerificationEmailPublishesWithStableMessageId(): void
    {
        $registered = $this->authService()->register('mail@example.test', 'correct horse battery staple', '192.0.2.1', $this->uuid());
        $queuedPayload = (string) $this->connection->fetchOne('SELECT payload::text FROM commercial.outbox_events WHERE aggregate_id = ?', [$registered['user_id']]);
        self::assertStringNotContainsString('mail@example.test', $queuedPayload);
        self::assertStringNotContainsString('recipient', $queuedPayload);
        $transport = new RecordingEmailTransport();
        $processor = $this->processor($transport);

        self::assertTrue($processor->processOne());
        self::assertFalse($processor->processOne());
        self::assertCount(1, $transport->messages);
        $row = $this->connection->fetchAssociative("SELECT event_id, status, attempts, published_at, lock_token, payload FROM commercial.outbox_events WHERE aggregate_id = ?", [$registered['user_id']]);
        self::assertIsArray($row);
        self::assertSame('published', $row['status']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertNotNull($row['published_at']);
        self::assertNull($row['lock_token']);
        self::assertSame('{}', $row['payload']);
        self::assertSame($row['event_id'] . '@platform.test', $transport->messages[0]['message_id']);
        self::assertStringContainsString('v1.', $transport->messages[0]['text']);
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement("UPDATE commercial.outbox_events SET status = 'failed' WHERE aggregate_id = ?", [$registered['user_id']]));
    }

    public function testTransportFailureRetriesThenDeadAndCanBeRequeued(): void
    {
        $registered = $this->authService()->register('retry@example.test', 'correct horse battery staple', '192.0.2.1', $this->uuid());
        $transport = new RecordingEmailTransport();
        $transport->fail = true;
        $processor = $this->processor($transport);
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::assertTrue($processor->processOne());
            $row = $this->connection->fetchAssociative('SELECT id, status, attempts, last_error FROM commercial.outbox_events WHERE aggregate_id = ?', [$registered['user_id']]);
            self::assertIsArray($row);
            self::assertSame($attempt === 5 ? 'dead' : 'failed', $row['status']);
            self::assertSame($attempt, (int) $row['attempts']);
            self::assertSame('transport_failure', $row['last_error']);
            if ($attempt < 5) {
                $this->connection->executeStatement("UPDATE commercial.outbox_events SET available_at = now() - interval '1 second' WHERE id = ?", [$row['id']]);
            }
        }
        self::assertFalse($processor->processOne());
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET status = 'pending', attempts = 0, available_at = now() WHERE id = ? AND status = 'dead'", [$row['id']]);
        $transport->fail = false;
        self::assertTrue($processor->processOne());
        self::assertSame('published', $this->connection->fetchOne('SELECT status FROM commercial.outbox_events WHERE id = ?', [$row['id']]));
    }

    public function testInvalidOrExpiredVerificationIsDeadLettered(): void
    {
        $registered = $this->authService()->register('invalid@example.test', 'correct horse battery staple', '192.0.2.1', $this->uuid());
        $this->connection->executeStatement("UPDATE commercial.control_user_email_verifications SET created_at = now() - interval '2 hours', expires_at = now() - interval '1 hour' WHERE control_user_id = ?", [$registered['user_id']]);
        $transport = new RecordingEmailTransport();
        self::assertTrue($this->processor($transport)->processOne());
        self::assertSame([], $transport->messages);
        self::assertSame('dead', $this->connection->fetchOne('SELECT status FROM commercial.outbox_events WHERE aggregate_id = ?', [$registered['user_id']]));
    }

    public function testExpiredLeaseIsReclaimed(): void
    {
        $registered = $this->authService()->register('lease@example.test', 'correct horse battery staple', '192.0.2.1', $this->uuid());
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET status = 'processing', attempts = 1, locked_at = now() - interval '2 minutes', lock_token = ? WHERE aggregate_id = ?", [$this->uuid(), $registered['user_id']]);
        $transport = new RecordingEmailTransport();
        self::assertTrue($this->processor($transport)->processOne());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT attempts FROM commercial.outbox_events WHERE aggregate_id = ?', [$registered['user_id']]));
    }

    private function processor(EmailTransport $transport): VerificationEmailProcessor
    {
        return new VerificationEmailProcessor($this->connection, new TokenCodec('test-only-control-token-secret-at-least-32-chars'), $transport, 'https://platform.test/verify', 'platform.test');
    }
}

final class RecordingEmailTransport implements EmailTransport
{
    public bool $fail = false;

    /** @var list<array{recipient: string, subject: string, text: string, html: string, message_id: string, purpose: string, categories: list<string>}> */
    public array $messages = [];

    public function send(
        string $recipient,
        string $subject,
        string $text,
        string $html,
        string $messageId,
        string $purpose = 'control_email_verification',
        array $categories = ['contact_email', 'verification_link'],
    ): void {
        if ($this->fail) {
            throw new \RuntimeException('secret transport error must not be logged');
        }
        $this->messages[] = compact('recipient', 'subject', 'text', 'html', 'purpose', 'categories') + ['message_id' => $messageId];
    }
}
