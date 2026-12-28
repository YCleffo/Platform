<?php

declare(strict_types=1);

namespace ControlPlane\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228000800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow row locks on independent operator grants without permitting reassignment';
    }

    public function up(Schema $schema): void
    {
        // The runtime needs UPDATE on one column for SELECT FOR SHARE. Even
        // a no-op update of that column must be rejected, as for audit IDs.
        foreach (['financial_operators', 'privacy_operators'] as $table) {
            $this->addSql("CREATE TRIGGER operator_identity_immutable BEFORE UPDATE OF control_user_id
                ON commercial.$table FOR EACH ROW EXECUTE FUNCTION commercial.reject_mutation()");
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne(<<<'SQL'
SELECT EXISTS (
    SELECT FROM pg_attribute a CROSS JOIN LATERAL aclexplode(a.attacl) access
    WHERE a.attrelid IN ('commercial.financial_operators'::regclass, 'commercial.privacy_operators'::regclass)
      AND a.attname='control_user_id' AND access.privilege_type='UPDATE'
)
SQL), 'Revoke column-level UPDATE on operator identities before dropping their guards.');
        foreach (['financial_operators', 'privacy_operators'] as $table) {
            $this->addSql("DROP TRIGGER operator_identity_immutable ON commercial.$table");
        }
    }
}
