<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Environment;
use App\PlatformRuntime\EffectiveRuntimeEntitlements;
use App\PlatformRuntime\EntitlementApplier;
use App\PlatformRuntime\InstallationRepository;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

abstract class ManagedInstallationFixture extends TestCase
{
    private const KEY_ID = 'fixture.entitlements';
    protected ConnectionInterface $db;
    protected ContainerInterface $container;
    protected InstallationRepository $installations;
    private ?TransactionInterface $transaction = null;
    private ?string $signingKey = null;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/bootstrap.php';
        Environment::prepare();
        if (!Environment::isTest()) {
            throw new \LogicException('Managed installation fixtures require the test environment.');
        }

        $pair = sodium_crypto_sign_keypair();
        $this->signingKey = sodium_crypto_sign_secretkey($pair);
        $keys = json_encode([self::KEY_ID => [
            'publicKeyBase64' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'status' => 'trusted',
        ]], JSON_THROW_ON_ERROR);
        $previous = getenv('RUNTIME_ENTITLEMENT_TRUSTED_KEYS');
        try {
            putenv('RUNTIME_ENTITLEMENT_TRUSTED_KEYS=' . $keys);
            $this->container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
                ->getContainer();
        } finally {
            putenv($previous === false ? 'RUNTIME_ENTITLEMENT_TRUSTED_KEYS' : 'RUNTIME_ENTITLEMENT_TRUSTED_KEYS=' . $previous);
        }

        $this->db = $this->container->get(ConnectionInterface::class);
        $this->installations = $this->container->get(InstallationRepository::class);
        $this->transaction = $this->db->beginTransaction();
        $this->db->createCommand(
            "INSERT INTO platform_runtime.installations
                (singleton_key, deployment_mode, environment, application_version, release_id, release_channel, status)
             VALUES (1, 'dedicated', 'test', '27.0.0-test', 'test-release', 'stable', 'provisioned')",
        )->execute();
    }

    /**
     * The Control Plane signs an empty document without an end date when the account has no subscription.
     *
     * @param array<string, bool|int> $features
     */
    protected function applyEntitlements(array $features, bool $subscribed = true): void
    {
        $id = $this->installations->localId();
        $issued = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
        ksort($features, SORT_STRING);
        $document = json_encode([
            'documentVersion' => 1, 'sequence' => ++$this->sequence, 'installationId' => $id,
            'issuedAt' => $issued, 'validFrom' => $issued,
            'validUntil' => $subscribed ? gmdate('Y-m-d\TH:i:s\Z', time() + 3600) : null,
            'deploymentStatus' => 'active', 'features' => (object) $features,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $signature = sodium_crypto_sign_detached($document, $this->signingKey ?? throw new \LogicException());
        $this->container->get(EntitlementApplier::class)->apply($id, $document, $signature, self::KEY_ID);
        self::assertSame(
            $subscribed ? $features : null,
            $this->container->get(EffectiveRuntimeEntitlements::class)->forInstallation($id),
        );
    }

    /** @return array{string, string, string} Existing organization, person and admin account. */
    protected function admin(): array
    {
        $orgId = (string) $this->db->createCommand(
            "INSERT INTO core.organizations (code, name) VALUES ('billing-notifications-" . bin2hex(random_bytes(4)) . "', 'Billing Notifications') RETURNING id::text",
        )->queryScalar();
        $adminPersonId = (string) $this->db->createCommand(
            "INSERT INTO core.persons (given_name, family_name, display_name) VALUES ('Billing', 'Admin', 'Billing Admin') RETURNING id::text",
        )->queryScalar();
        $adminAccountId = (string) $this->db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status, label) VALUES (CAST(:person AS uuid), 'human', 'active', 'billing admin') RETURNING id::text",
            [':person' => $adminPersonId],
        )->queryScalar();
        $this->db->createCommand(
            "INSERT INTO core.account_roles (account_id, role_id) SELECT CAST(:account AS uuid), id FROM core.roles WHERE code = 'core.admin'",
            [':account' => $adminAccountId],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id) VALUES (CAST(:org AS uuid), CAST(:person AS uuid))',
            [':org' => $orgId, ':person' => $adminPersonId],
        )->execute();
        return [$orgId, $adminPersonId, $adminAccountId];
    }

    protected function tearDown(): void
    {
        try {
            $this->transaction?->rollBack();
        } finally {
            if ($this->signingKey !== null) {
                sodium_memzero($this->signingKey);
            }
            parent::tearDown();
        }
    }
}
