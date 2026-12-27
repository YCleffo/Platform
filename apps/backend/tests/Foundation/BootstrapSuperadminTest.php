<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Console\BootstrapSuperadminCommand;
use App\Core\Auth\Application\PasswordHasherInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__ . '/ManagedInstallationFixture.php';

final class BootstrapSuperadminTest extends ManagedInstallationFixture
{
    public function testFirstAdministratorCountsAsAHumanAccountAndIsCreatedExactlyOnce(): void
    {
        $before = $this->humanCount();
        $this->applyEntitlements(['limit.users' => $before + 1]);
        $password = bin2hex(random_bytes(24));
        $this->bootstrap('owner@example.test', $password, Command::SUCCESS);
        $row = $this->db->createCommand(<<<'SQL'
            SELECT a.id::text, a.status, a.locale, a.timezone, a.approved_at, a.label, c.password_hash, c.must_change_password,
                   p.given_name, p.family_name, i.verified_at, r.code
            FROM core.accounts a
            JOIN core.persons p ON p.id=a.person_id
            JOIN core.auth_identifiers i ON i.account_id=a.id AND i.is_primary AND i.can_login AND i.can_recover
            JOIN core.auth_password_credentials c ON c.account_id=a.id
            JOIN core.account_roles ar ON ar.account_id=a.id
            JOIN core.roles r ON r.id=ar.role_id
            WHERE i.identifier_type='email' AND i.normalized_value='owner@example.test'
            SQL)->queryOne();
        self::assertIsArray($row);
        self::assertSame('active', $row['status']);
        self::assertSame('core.superadmin', $row['code']);
        self::assertSame('Bootstrap', $row['given_name']);
        self::assertSame('Owner', $row['family_name']);
        self::assertSame('Bootstrap Owner', $row['label']);
        self::assertSame('en-US', $row['locale']);
        self::assertSame('Asia/Yekaterinburg', $row['timezone']);
        self::assertNotNull($row['approved_at']);
        self::assertNotNull($row['verified_at']);
        self::assertFalse($row['must_change_password']);
        self::assertTrue($this->container->get(PasswordHasherInterface::class)->verify($password, $row['password_hash']));
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM core.audit_events WHERE action='core.bootstrap.superadmin_created' AND resource_id=:id",
            [':id' => $row['id']],
        )->queryScalar());
        self::assertStringContainsString('already exists', $this->bootstrap('other@example.test', $password, Command::FAILURE));
        self::assertSame($before + 1, $this->humanCount());
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function invalidInput(): iterable
    {
        yield 'incomplete name' => ['owner@example.test', ['--given-name' => ' '], 'required'];
        yield 'invalid email' => ['invalid', [], 'invalid'];
        yield 'unknown locale' => ['owner@example.test', ['--locale' => 'zz-ZZ'], 'invalid'];
        yield 'unknown timezone' => ['owner@example.test', ['--timezone' => 'Example/Unknown'], 'invalid'];
    }

    /** @param array<string, string> $options */
    #[DataProvider('invalidInput')]
    public function testInvalidIdentityReturnsUsageErrorBeforeCreatingAnything(string $email, array $options, string $message): void
    {
        $before = $this->humanCount();
        $this->applyEntitlements(['limit.users' => $before + 1]);
        self::assertStringContainsString($message, $this->bootstrap($email, bin2hex(random_bytes(24)), Command::INVALID, $options));
        self::assertSame($before, $this->humanCount());
    }

    public function testWeakPasswordIsRejectedWithoutDisclosure(): void
    {
        $before = $this->humanCount();
        $this->applyEntitlements(['limit.users' => $before + 1]);
        self::assertStringContainsString('Password must', $this->bootstrap('owner@example.test', bin2hex(random_bytes(4)), Command::INVALID));
        self::assertSame($before, $this->humanCount());
    }

    public function testBootstrapRefusesGrowthAtLimitWithoutLeavingPersonOrCredentials(): void
    {
        $this->applyEntitlements(['limit.users' => $this->humanCount()]);
        $this->assertRefused('Plan limit reached.');
    }

    public function testManagedBootstrapRefusesGrowthWithoutEntitlement(): void
    {
        $this->assertRefused('No active entitlement.');
    }

    private function assertRefused(string $reason): void
    {
        $before = $this->humanCount();
        $people = (int) $this->db->createCommand('SELECT count(*) FROM core.persons')->queryScalar();
        self::assertStringContainsString($reason, $this->bootstrap('denied@example.test', bin2hex(random_bytes(24)), Command::FAILURE));
        self::assertSame($before, $this->humanCount());
        self::assertSame($people, (int) $this->db->createCommand('SELECT count(*) FROM core.persons')->queryScalar());
        self::assertSame(0, (int) $this->db->createCommand(
            "SELECT count(*) FROM core.auth_identifiers WHERE normalized_value='denied@example.test'",
        )->queryScalar());
    }

    private function humanCount(): int
    {
        return (int) $this->db->createCommand(
            "SELECT count(*) FROM core.accounts WHERE account_type='human' AND archived_at IS NULL",
        )->queryScalar();
    }

    /** @param array<string, string> $options */
    private function bootstrap(string $email, string $password, int $expected, array $options = []): string
    {
        $command = new CommandTester($this->container->get(BootstrapSuperadminCommand::class));
        $previous = getenv('CORE_BOOTSTRAP_PASSWORD');
        try {
            putenv('CORE_BOOTSTRAP_PASSWORD=' . $password);
            $status = $command->execute($options + [
                '--email' => $email, '--given-name' => 'Bootstrap', '--family-name' => 'Owner',
                '--locale' => 'en-US', '--timezone' => 'Asia/Yekaterinburg',
            ], ['interactive' => false]);
        } finally {
            putenv($previous === false ? 'CORE_BOOTSTRAP_PASSWORD' : 'CORE_BOOTSTRAP_PASSWORD=' . $previous);
        }
        self::assertStringNotContainsString($password, $command->getDisplay());
        self::assertSame($expected, $status);
        return $command->getDisplay();
    }
}
