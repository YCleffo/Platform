<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Account\Invitation\Application\InvitationService;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Infrastructure\Outbox\EmailTransport;
use ControlPlane\Infrastructure\Outbox\InvitationEmailProcessor;
use ControlPlane\Infrastructure\Outbox\VerificationEmailProcessor;

final class OutboxEmailTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Other integration tests may commit registration fixtures for race
        // checks. Defer their mail inside this test transaction only.
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET available_at = now() + interval '1 day' WHERE event_type = 'control_user.email_verification_requested' AND status IN ('pending','failed')");
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET locked_at = now() WHERE event_type = 'control_user.email_verification_requested' AND status = 'processing'");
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
