<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Account\Invitation\Application\InvitationService;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Infrastructure\Outbox\EmailTransport;
use ControlPlane\Infrastructure\Outbox\InvitationEmailProcessor;
use ControlPlane\Infrastructure\Outbox\RefundReviewEmailProcessor;
use ControlPlane\Infrastructure\Outbox\SecurityEmailProcessor;
use ControlPlane\Infrastructure\Outbox\SmtpEmailTransport;
use ControlPlane\Infrastructure\Outbox\VerificationEmailProcessor;
use ControlPlane\Privacy\ControlProviderEgressPolicy;
use ControlPlane\Refund\Application\ReviewRefund;
use PHPUnit\Framework\Attributes\TestWith;

final class OutboxEmailTest extends RefundTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Other integration tests may commit registration fixtures for race
        // checks. Defer their mail inside this test transaction only.
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET available_at = now() + interval '1 day' WHERE starts_with(event_type, 'control_user.') AND status IN ('pending','failed')");
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET locked_at = now() WHERE starts_with(event_type, 'control_user.') AND status = 'processing'");
    }

    public function testRefundRequestNotifiesOnlyIndependentOperatorsAndRechecksAccessOnDelivery(): void
    {
        $this->isolateRefundNotifications();
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('review-mail');
        $this->connection->executeStatement("INSERT INTO commercial.financial_operators (control_user_id,authorization_reference) VALUES (?, 'urn:test:owner')", [$owner]);
        $revoked = $this->integrationOperator('payment')->id();
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$revoked]);
        $this->integrationOperator('analytics');
        $first = $this->integrationOperator('payment')->id();
        $second = $this->integrationOperator('payment')->id();
        $revokedLater = $this->integrationOperator('payment')->id();
        $disabledLater = $this->integrationOperator('payment')->id();
        $request = fn () => $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'review-mail', $this->uuid());
        $id = $request()['id'];
        self::assertSame($id, $request()['id']);
        $rows = $this->connection->fetchAllAssociative("SELECT event_id, payload FROM commercial.outbox_events
            WHERE event_type='refund.review_notification_requested' AND aggregate_id=?", [$id]);
        self::assertCount(4, $rows);
        $expected = [];
        foreach ($rows as $row) {
            $payload = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(2, $payload);
            self::assertSame($id, $payload['refund_id']);
            self::assertContains($payload['operator_id'], [$first, $second, $revokedLater, $disabledLater]);
            if (in_array($payload['operator_id'], [$first, $second], true)) {
                $expected[$row['event_id'] . '@platform.test'] = $this->connection->fetchOne('SELECT email FROM commercial.control_users WHERE id=?', [$payload['operator_id']]);
            }
        }
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$revokedLater]);
        $this->connection->executeStatement("UPDATE commercial.control_users SET status='suspended' WHERE id=?", [$disabledLater]);
        $mail = new RecordingEmailTransport();
        $processor = new RefundReviewEmailProcessor($this->connection, $mail, 'platform.test');
        foreach ($rows as $_) {
            self::assertTrue($processor->processOne());
        }
        self::assertFalse($processor->processOne());
        self::assertCount(2, $mail->messages);
        self::assertEqualsCanonicalizing(array_values($expected), array_column($mail->messages, 'recipient'));
        foreach ($mail->messages as $message) {
            self::assertSame($expected[$message['message_id']], $message['recipient']);
            self::assertSame('control_refund_review_notification', $message['purpose']);
            self::assertSame(['contact_email', 'refund_review_notification'], $message['categories']);
            foreach (['html', 'text'] as $field) {
                self::assertStringContainsString('заявка на возврат', $message[$field]);
                self::assertStringContainsString('refund request', $message[$field]);
                self::assertStringContainsString('«Запросы на возврат»', $message[$field]);
            }
            $content = $message['subject'] . $message['text'] . $message['html'];
            foreach ([$id, $owner, $account, $payment, $first, $second, 'Refund Contact', '1000 RUB'] as $private) {
                self::assertStringNotContainsString($private, $content);
            }
        }
        self::assertSame(4, $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events
            WHERE aggregate_id=? AND status='published' AND payload='{}'::jsonb", [$id]));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testRefundNotificationHonorsTransferPolicyAndStopsRetryingAfterReview(bool $approve): void
    {
        $this->isolateRefundNotifications();
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('review-retry');
        $operator = $this->integrationOperator('payment')->id();
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'review-retry', $this->uuid())['id'];
        $blocked = new SmtpEmailTransport('smtp://127.0.0.1:1', 'test@example.test', new ControlProviderEgressPolicy([
            'smtp' => ['status' => 'allowed', 'country' => 'RU', 'evidence_reference' => 'urn:test:smtp',
                'purposes' => ['control_security_notification'], 'data_categories' => ['contact_email', 'security_notification']],
        ]));
        self::assertTrue((new RefundReviewEmailProcessor($this->connection, $blocked, 'platform.test'))->processOne());
        self::assertSame(['status' => 'failed', 'last_error' => 'transport_failure', 'attempts' => 1],
            $this->connection->fetchAssociative("SELECT status,last_error,attempts FROM commercial.outbox_events
                WHERE aggregate_id=? AND event_type='refund.review_notification_requested'", [$id]));
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET available_at=now() WHERE aggregate_id=?", [$id]);
        (new ReviewRefund($this->connection))->decide($operator, $id, $approve, $this->uuid(), $approve ? null : 'Customer explanation');
        $mail = new RecordingEmailTransport();
        $processor = new RefundReviewEmailProcessor($this->connection, $mail, 'platform.test');
        self::assertTrue($processor->processOne());
        self::assertFalse($processor->processOne());
        self::assertSame([], $mail->messages);
    }

    private function isolateRefundNotifications(): void
    {
        // Keep prior committed race fixtures outside this transaction's list of eligible recipients and messages.
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE revoked_at IS NULL');
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET available_at=now()+interval '1 day'
            WHERE event_type='refund.review_notification_requested' AND status IN ('pending','failed')");
    }

    public function testQueueAndReservationAreAtomicAndAReclaimedLeaseKeepsTheSameMessageId(): void
    {
        $this->isolateRefundNotifications();
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('review-atomic');
        $this->integrationOperator('payment');
        $request = fn () => $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'review-atomic', $this->uuid());
        $this->connection->executeStatement("ALTER TABLE commercial.outbox_events ADD CONSTRAINT reject_mail
            CHECK (event_type <> 'refund.review_notification_requested') NOT VALID");
        $this->expectDatabaseRejection($request);
        self::assertSame([], $this->refundReader()->forPayment($owner, $account, $payment));
        $this->connection->executeStatement('ALTER TABLE commercial.outbox_events DROP CONSTRAINT reject_mail');
        $id = $request()['id'];
        $event = $this->connection->fetchOne("UPDATE commercial.outbox_events SET status='processing', attempts=1,
            locked_at=now(), lock_token=uuidv7() WHERE aggregate_id=? AND event_type='refund.review_notification_requested' RETURNING event_id", [$id]);
        self::assertIsString($event);
        $mail = new RecordingEmailTransport();
        $processor = new RefundReviewEmailProcessor($this->connection, $mail, 'platform.test');
        self::assertFalse($processor->processOne());
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET locked_at=now()-interval '2 minutes' WHERE event_id=?", [$event]);
        self::assertTrue($processor->processOne());
        self::assertFalse($processor->processOne());
        self::assertSame([$event . '@platform.test'], array_column($mail->messages, 'message_id'));
    }

    public function testUnsupportedSecurityEnvelopeCannotIssueLinksOrSendMessages(): void
    {
        $user = $this->user('new-envelope@example.test');
        $transport = new RecordingEmailTransport();
        $processor = new SecurityEmailProcessor($this->connection, new TokenCodec(str_repeat('a', 64)), $transport, 'https://platform.test/reset', 'platform.test');
        $id = $this->connection->fetchOne(
            "INSERT INTO commercial.outbox_events (event_type,aggregate_type,aggregate_id,schema_version,payload)
             VALUES ('control_user.password_reset_requested','control_user',?,2,?::jsonb) RETURNING event_id",
            [$user, json_encode(['user_id' => $user, 'reset_id' => $this->uuid()], JSON_THROW_ON_ERROR)],
        );

        self::assertTrue($processor->processOne());
        self::assertFalse($processor->processOne());
        self::assertSame([], $transport->messages);
        $row = $this->connection->fetchAssociative('SELECT status, last_error FROM commercial.outbox_events WHERE event_id=?', [$id]);
        self::assertSame(['status' => 'dead', 'last_error' => 'invalid_event'], $row);
    }

    public function testExpiredLastSecurityEmailLeaseIsReleasedWithoutSendingAgain(): void
    {
        $user = $this->user('lost-security-lease@example.test');
        $transport = new RecordingEmailTransport();
        $processor = new SecurityEmailProcessor($this->connection, new TokenCodec(str_repeat('a', 64)), $transport, 'https://platform.test/reset', 'platform.test');
        $insert = fn (string $event, int $attempts) => $this->connection->fetchOne(
            "INSERT INTO commercial.outbox_events (event_type,aggregate_type,aggregate_id,payload,status,attempts,locked_at,lock_token)
             VALUES (?,'control_user',?,?::jsonb,'processing',?,now(),?) RETURNING event_id",
            [$event, $user, json_encode(['user_id' => $user], JSON_THROW_ON_ERROR), $attempts, $this->uuid()],
        );
        $notice = $insert('control_user.registration_attempted', 5);
        $password = $insert('control_user.password_changed', 4);
        $unrelated = $insert('control_user.email_verification_requested', 5);
        $status = fn (string $id) => $this->connection->fetchOne('SELECT status FROM commercial.outbox_events WHERE event_id=?', [$id]);

        self::assertFalse($processor->processOne());
        self::assertSame('processing', $status($notice));
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET locked_at=now()-interval '2 minutes' WHERE event_id IN (?,?,?)", [$notice, $password, $unrelated]);
        self::assertTrue($processor->processOne());
        self::assertFalse($processor->processOne());
        self::assertSame([$password . '@platform.test'], array_column($transport->messages, 'message_id'));
        self::assertSame('published', $status($password));
        self::assertSame('processing', $status($unrelated));
        self::assertSame('dead', $status($notice));
        $dead = $this->connection->fetchAssociative('SELECT attempts, locked_at, lock_token, last_error FROM commercial.outbox_events WHERE event_id=?', [$notice]);
        self::assertIsArray($dead);
        self::assertSame(5, (int) $dead['attempts']);
        self::assertNull($dead['locked_at']);
        self::assertNull($dead['lock_token']);
        self::assertSame('attempts_exhausted', $dead['last_error']);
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
        $security->requestPasswordReset($email, '192.0.2.1', $this->uuid(), 'RU_ru');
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
        self::assertSame(30, (int) $this->connection->fetchOne(
            'SELECT extract(epoch FROM (available_at - now())) FROM commercial.outbox_events WHERE event_id = ?',
            [$failed['event_id']],
        ));
        self::assertStringNotContainsString($email, $failed['payload']);
        self::assertStringNotContainsString('r1.', $failed['payload']);

        $this->connection->executeStatement('UPDATE commercial.outbox_events SET available_at=now() WHERE event_id=?', [$failed['event_id']]);
        $transport->fail = false;
        $afterRetry = $processOne();
        self::assertCount(1, $afterRetry);
        $reset = $afterRetry[0];
        self::assertSame('ru', json_decode($failed['payload'], true, flags: JSON_THROW_ON_ERROR)['locale']);
        self::assertStringContainsString('lang="ru"', $reset['html']);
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
        $security->confirmPasswordReset($token, 'another correct horse battery staple', $this->uuid(), 'ru-RU');
        $afterChange = $processOne();
        self::assertCount(2, $afterChange);
        $notification = $afterChange[1];
        $changed = $event('password_changed');
        self::assertSame('published', $changed['status']);
        self::assertSame('{}', $changed['payload']);
        self::assertStringContainsString('lang="ru"', $notification['html']);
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
        $invitation = $service->create($owner, $account, 'invitee@example.test', 'technical', 'invite-outbox', $this->uuid(), 'RU-kz');
        $event = $this->connection->fetchOne("SELECT event_id FROM commercial.outbox_events WHERE event_type='commercial_account.invitation_requested' AND aggregate_id=?", [$invitation['id']]);
        self::assertIsString($event);
        $transport = new RecordingEmailTransport();
        $payload = json_decode((string) $this->connection->fetchOne(
            'SELECT payload::text FROM commercial.outbox_events WHERE event_id = ?', [$event],
        ), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        ksort($payload);
        self::assertSame(['account_id' => $account, 'invitation_id' => $invitation['id'], 'locale' => 'ru'], $payload);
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
        self::assertStringContainsString('lang="ru"', $message['html']);
        self::assertStringContainsString('Технический специалист', $message['text']);
        self::assertMatchesRegularExpression('/[0-9]{2}\.[0-9]{2}\.[0-9]{4} [0-9]{2}:[0-9]{2} UTC/', $message['text']);
        self::assertSame('invitee@example.test', $message['recipient']);
        self::assertSame('control_account_invitation', $message['purpose']);
        self::assertSame(['contact_email', 'invitation_link', 'organization_name'], $message['categories']);
        self::assertStringContainsString($tokens->invitationToken($invitation['id'], 1), $message['text']);
        self::assertSame('{}', $this->connection->fetchOne('SELECT payload::text FROM commercial.outbox_events WHERE event_id=?', [$event]));
    }

    public function testVerificationResendUsesOnlyCurrentLinkAndRequestedLanguage(): void
    {
        $service = $this->authService();
        $email = 'verification-language@example.test';
        $user = $service->register($email, '192.0.2.1', $this->uuid(), 'en-US')['user_id'];
        $token = $service->resendVerification($email, '192.0.2.1', $this->uuid(), 'ru-RU');
        self::assertIsString($token);
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
SELECT e.schema_version, e.payload, v.id AS verification_id
FROM commercial.outbox_events e
JOIN commercial.control_user_email_verifications v
  ON v.id::text = e.payload->>'verification_id' AND v.control_user_id = e.aggregate_id
WHERE e.aggregate_id = ? AND e.event_type = 'control_user.email_verification_requested'
ORDER BY e.id
SQL, [$user]);
        self::assertCount(2, $rows);
        self::assertNotSame($rows[0]['verification_id'], $rows[1]['verification_id']);
        foreach (['en', 'ru'] as $index => $locale) {
            self::assertSame(1, (int) $rows[$index]['schema_version']);
            $payload = json_decode($rows[$index]['payload'], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            ksort($payload);
            self::assertSame(['locale' => $locale, 'user_id' => $user, 'verification_id' => $rows[$index]['verification_id']], $payload);
        }

        $transport = new RecordingEmailTransport();
        $processor = $this->processor($transport);
        self::assertTrue($processor->processOne());
        self::assertTrue($processor->processOne());
        self::assertFalse($processor->processOne());
        self::assertCount(1, $transport->messages);
        self::assertSame($email, $transport->messages[0]['recipient']);
        self::assertStringContainsString('lang="ru"', $transport->messages[0]['html']);
        self::assertStringContainsString(rawurlencode($token), $transport->messages[0]['text']);
    }

    public function testVerificationEmailPublishesWithStableMessageId(): void
    {
        $registered = $this->authService()->register('mail@example.test', '192.0.2.1', $this->uuid());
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
        $registered = $this->authService()->register('retry@example.test', '192.0.2.1', $this->uuid());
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
        $registered = $this->authService()->register('invalid@example.test', '192.0.2.1', $this->uuid());
        $this->connection->executeStatement("UPDATE commercial.control_user_email_verifications SET created_at = now() - interval '2 hours', expires_at = now() - interval '1 hour' WHERE control_user_id = ?", [$registered['user_id']]);
        $transport = new RecordingEmailTransport();
        self::assertTrue($this->processor($transport)->processOne());
        self::assertSame([], $transport->messages);
        self::assertSame('dead', $this->connection->fetchOne('SELECT status FROM commercial.outbox_events WHERE aggregate_id = ?', [$registered['user_id']]));
    }

    public function testExpiredLeaseIsReclaimed(): void
    {
        $registered = $this->authService()->register('lease@example.test', '192.0.2.1', $this->uuid());
        $this->connection->executeStatement("UPDATE commercial.outbox_events SET status = 'processing', attempts = 1, locked_at = now() - interval '2 minutes', lock_token = ? WHERE aggregate_id = ?", [$this->uuid(), $registered['user_id']]);
        $transport = new RecordingEmailTransport();
        self::assertTrue($this->processor($transport)->processOne());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT attempts FROM commercial.outbox_events WHERE aggregate_id = ?', [$registered['user_id']]));
    }

    public function testAWorkerThatOutlivesItsLeaseCannotChangeTheNewOwnersClaim(): void
    {
        $user = $this->user('late-worker@example.test');
        $transport = new RecordingEmailTransport();
        $processor = new SecurityEmailProcessor($this->connection, new TokenCodec(str_repeat('a', 64)), $transport, 'https://platform.test/reset', 'platform.test');
        foreach ([false, true] as $failure) {
            $event = $this->connection->fetchOne(
                "INSERT INTO commercial.outbox_events (event_type,aggregate_type,aggregate_id,payload,status,attempts,locked_at,lock_token)
                 VALUES ('control_user.password_changed','control_user',?,?::jsonb,'processing',1,now()-interval '59 seconds',uuidv7()) RETURNING event_id",
                [$user, json_encode(['user_id' => $user], JSON_THROW_ON_ERROR)],
            );
            self::assertFalse($processor->processOne());
            $this->connection->executeStatement("UPDATE commercial.outbox_events SET locked_at=now()-interval '61 seconds' WHERE event_id=?", [$event]);
            $newOwner = $this->uuid();
            $transport->fail = $failure;
            $transport->beforeSend = fn () => $this->connection->executeStatement(
                'UPDATE commercial.outbox_events SET attempts=3, locked_at=now(), lock_token=? WHERE event_id=?', [$newOwner, $event],
            );
            self::assertTrue($processor->processOne());
            $transport->beforeSend = null;
            self::assertSame(['status' => 'processing', 'attempts' => 3, 'lock_token' => $newOwner, 'last_error' => null], $this->connection->fetchAssociative(
                'SELECT status, attempts, lock_token, last_error FROM commercial.outbox_events WHERE event_id=?', [$event],
            ));
        }
    }

    private function processor(EmailTransport $transport): VerificationEmailProcessor
    {
        return new VerificationEmailProcessor($this->connection, new TokenCodec('test-only-control-token-secret-at-least-32-chars'), $transport, 'https://platform.test/verify', 'platform.test');
    }
}

final class RecordingEmailTransport implements EmailTransport
{
    public bool $fail = false;
    public ?\Closure $beforeSend = null;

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
        if ($this->beforeSend !== null) {
            ($this->beforeSend)();
        }
        if ($this->fail) {
            throw new \RuntimeException('secret transport error must not be logged');
        }
        $this->messages[] = compact('recipient', 'subject', 'text', 'html', 'purpose', 'categories') + ['message_id' => $messageId];
    }
}
