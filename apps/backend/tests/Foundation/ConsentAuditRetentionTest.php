<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Application\LegalHoldService;
use App\Core\Privacy\Application\PrivacyCleanupPolicy;
use App\Core\Privacy\Application\PrivacyCleanupService;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Core\Time\Application\ClockInterface;
use App\Environment;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class ConsentAuditRetentionTest extends TestCase
{
    public function testAuditCleanupUsesOnlyTheExplicitDeploymentDuration(): void
    {
        $name = 'SECURITY_AUDIT_RETENTION_DAYS';
        $original = getenv($name);
        $local = $_ENV[$name] ?? null;
        try {
            unset($_ENV[$name]);
            foreach (['' => null, '47' => 47] as $value => $expected) {
                putenv($name . '=' . $value);
                $params = require dirname(__DIR__, 2) . '/config/common/params.php';
                self::assertIsArray($params);
                self::assertIsArray($params['privacyCleanup']);
                self::assertSame($expected, (new PrivacyCleanupPolicy($params['privacyCleanup']))->days('audit'));
            }
        } finally {
            putenv($original === false ? $name : $name . '=' . $original);
            if ($local !== null) {
                $_ENV[$name] = $local;
            }
        }
    }

    public function testMissingOrUnapprovedPolicyNeverEnablesConsentAuditCleanup(): void
    {
        foreach ([[], ['auditDays' => 1], ['auditDays' => 1, 'consentAuditDays' => 2],
            ['consentAuditDays' => 2, 'consentAuditApproved' => true],
            ['auditDays' => 1, 'consentAuditDays' => 2, 'consentAuditApproved' => 'true']] as $configuration) {
            self::assertNull((new PrivacyCleanupPolicy($configuration))->days('consent_audit'));
        }
        self::assertNull((new PrivacyCleanupPolicy())->days('audit'));
        self::assertContains('consent_audit', PrivacyCleanupService::categories());
    }

    public function testConsentAuditHasSeparateWithdrawalAndEventWindowsAndRespectsProtectedEvidence(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        $clock = $container->get(ClockInterface::class);
        $holds = $container->get(LegalHoldService::class);
        self::assertInstanceOf(ConnectionInterface::class, $db);
        self::assertInstanceOf(ClockInterface::class, $clock);
        self::assertInstanceOf(LegalHoldService::class, $holds);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $transaction = $db->beginTransaction();
        try {
            $subject = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name, birth_date)
                VALUES ('Consent', 'Fixture', '1990-01-01') RETURNING id::text")->queryScalar();
            $account = (string) $db->createCommand("INSERT INTO core.accounts (person_id, account_type, status)
                VALUES (CAST(:s AS uuid), 'human', 'active') RETURNING id::text", [':s' => $subject])->queryScalar();
            $actor = new AuthenticatedIdentity($account, $subject, '', [], [], null, null);
            $events = [];
            $ids = [];
            foreach (['active', 'expired', 'recent', 'retained', 'recent_event'] as $code) {
                $ids[$code] = (string) $db->createCommand(<<<'SQL'
                    INSERT INTO core.privacy_consents (granted_by_account_id, subject_person_id, granted_by_person_id,
                        purpose_code, consent_code, document_version, document_sha256, locale, source,
                        granted_at, withdrawn_at, retention_until)
                    VALUES (CAST(:account AS uuid), CAST(:subject AS uuid), CAST(:subject AS uuid),
                        'consent.audit', :code, 'original', decode(repeat('ab',32),'hex'), 'ru', 'test',
                        '2000-01-01', CAST(:withdrawn AS timestamptz), CAST(:retain AS timestamptz)) RETURNING id::text
                    SQL, [':account' => $account, ':subject' => $subject, ':code' => $code,
                    ':withdrawn' => match ($code) {
                        'active' => null,
                        'recent' => $clock->now()->modify('-2 days')->format(DATE_ATOM),
                        default => '2000-01-02',
                    }, ':retain' => $code === 'retained' ? $clock->now()->modify('+1 day')->format(DATE_ATOM) : null])->queryScalar();
                $events[$code] = (int) $db->createCommand(<<<'SQL'
                    INSERT INTO core.audit_events (occurred_at, actor_type, actor_account_id, action, resource_type, resource_id)
                    VALUES (CAST(:created AS timestamptz), 'account', CAST(:account AS uuid),
                        'privacy.consent.granted', 'core.privacy_consent', :resource) RETURNING id
                    SQL, [':account' => $account, ':resource' => $ids[$code],
                    ':created' => $code === 'recent_event' ? $clock->now()->format(DATE_ATOM) : '2000-01-01'])->queryScalar();
            }
            $exists = static fn(int $id): bool => (bool) $db->createCommand(
                'SELECT 1 FROM core.audit_events WHERE id=:id',
                [':id' => $id],
            )->queryScalar();
            $general = new PrivacyCleanupService($db, $clock, new PrivacyCleanupPolicy(['auditDays' => 1]));
            $general->execute('audit', 10, false);
            foreach ($events as $id) {
                self::assertTrue($exists($id), 'General audit cleanup removed a consent event.');
            }
            $service = new PrivacyCleanupService($db, $clock, new PrivacyCleanupPolicy([
                'auditDays' => 1, 'consentAuditDays' => 3, 'consentAuditApproved' => true,
            ]));
            $hold = $holds->create($actor, $subject, 'subject', null, null, null, 'review');
            self::assertSame(0, $service->execute('consent_audit', 10, false)['deleted']);
            $holds->release($actor, $hold, 'review_complete');
            self::assertSame(1, $service->execute('consent_audit', 10)['selected']);
            self::assertTrue($exists($events['expired']));
            self::assertSame(1, $service->execute('consent_audit', 10, false)['deleted']);
            self::assertSame(0, $service->execute('consent_audit', 10, false)['deleted']);
            foreach ($events as $code => $id) {
                self::assertSame($code !== 'expired', $exists($id));
                self::assertSame('original', $db->createCommand(
                    'SELECT document_version FROM core.privacy_consents WHERE id=CAST(:id AS uuid)',
                    [':id' => $ids[$code]],
                )->queryScalar());
            }
        } finally {
            $transaction->rollBack();
        }
    }
}
